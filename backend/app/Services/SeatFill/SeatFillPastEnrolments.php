<?php

namespace App\Services\SeatFill;

use App\Support\SessionStatus;

/**
 * ABOUTME: Finds past enrolments in the lessons on record: who signed up, for what, and which weekly times they took.
 * ABOUTME: Also rebuilds the timetable as it stood just before each one. Pure PHP; moments are wall-clock seconds.
 *
 * @phpstan-import-type Lesson from SeatFillRankerSnapshot
 * @phpstan-type PastLesson array{contract_id:int,registered:int,student_id:int,teacher_id:int,campus_id:int,subject_id:int,grade:int|null,class_type:string,date:string,first_date:string,start_min:int,end_min:int,status:string,created:int,updated:int}
 * @phpstan-type Enrolment array{at:int,campus_id:int,student_id:int,grade:int|null,subject_id:int,class_type:string,duration_min:int,slots:list<array{0:int,1:int}>}
 */
final class SeatFillPastEnrolments
{
    public const SAME_SUBJECT_DAYS = 120; // the same subject this recently makes a contract a renewal
    private const PAST_DAYS = 56; // the same days around today that SeatFillSnapshotLoader reads
    private const FUTURE_DAYS = 28;
    private const COPIED_DAYS = 30; // typed this long after its first lesson, a contract is an old record copied in
    private const REBUILT_DAYS = 7; // typed this long after the contract, its lessons were rebuilt
    private const DAY = 86400;

    /** @var array<int, list<PastLesson>> campus => lessons, first typed first */
    private array $byCampus = [];

    /** @var list<Enrolment> first one first */
    public readonly array $all;

    /**
     * @param list<PastLesson> $lessons
     * @param int $hidden seconds before an enrolment whose typing is left out: a nightly list never sees what is typed that same day
     */
    public function __construct(array $lessons, private readonly int $hidden = self::DAY)
    {
        usort($lessons, fn (array $a, array $b): int => $a['created'] <=> $b['created']);
        $contracts = $earlier = $found = [];
        foreach ($lessons as $lesson) {
            $this->byCampus[$lesson['campus_id']][] = $lesson;
            $contracts[$lesson['contract_id']][] = $lesson;
        }
        foreach ($contracts as $contract) { // in typing order, so the student's earlier contracts have been seen
            $student = $contract[0]['student_id'];
            $found[] = self::read($contract, $earlier[$student] ?? []);
            $earlier[$student][] = $contract;
        }
        $this->all = array_values(array_filter($found));
    }

    /** @return list<Enrolment> of the last days before a moment, minus what was typed too shortly before it to be known */
    public function recent(int $moment, int $days): array
    {
        return array_values(array_filter($this->all, fn (array $e): bool => $e['at'] >= $moment - $days * self::DAY && $e['at'] < $moment - $this->hidden - 3600));
    }

    /**
     * The campus's lessons as they stood just before this enrolment; its own were typed later.
     *
     * @param Enrolment $enrolment
     * @return array{as_of:string, lessons:list<Lesson>}
     */
    public function timetableBefore(array $enrolment): array
    {
        $known = $enrolment['at'] - $this->hidden;
        [$from, $until] = [self::date($enrolment['at'], -self::PAST_DAYS), self::date($enrolment['at'], self::FUTURE_DAYS)];
        $gone = array_fill_keys(SessionStatus::futureReservationExclusionStatuses(), true);
        $lessons = [];
        foreach ($this->byCampus[$enrolment['campus_id']] ?? [] as $lesson) {
            if ($lesson['created'] >= $known) {
                break;
            }
            // Cancelled, moved or on leave only later: at that moment it still stood on the day first planned.
            $changedLater = $lesson['updated'] >= $known;
            $date = $changedLater ? $lesson['first_date'] : $lesson['date'];
            if ($date >= $from && $date < $until && ($changedLater || !isset($gone[$lesson['status']]))) {
                $lessons[] = ['date' => $date] + $lesson;
            }
        }

        return ['as_of' => self::date($enrolment['at']), 'lessons' => $lessons];
    }

    /**
     * @param non-empty-list<PastLesson> $contract its lessons, first typed first
     * @param list<non-empty-list<PastLesson>> $earlier the student's contracts typed before it
     * @return Enrolment|null null when this was not a family choosing a new weekly time
     */
    private static function read(array $contract, array $earlier): ?array
    {
        $first = $contract[0];
        $at = $first['created'];
        $typed = array_filter($contract, fn (array $lesson): bool => $lesson['created'] < $at + 3600); // one sitting at the desk
        $dates = array_column($typed, 'first_date');
        if (max($dates) < self::date($at) || min($dates) < self::date($at, -self::COPIED_DAYS) || $at - $first['registered'] > self::REBUILT_DAYS * self::DAY
            || self::isRenewal($first, $earlier)) {
            return null;
        }
        $times = array_count_values(array_map(fn (array $lesson): int => SeatFillRankerSnapshot::weekday(SeatFillRankerSnapshot::dayNumber($lesson['first_date'])) * 1440 + $lesson['start_min'], $typed));
        $minutes = array_count_values(array_map(fn (array $lesson): int => $lesson['end_min'] - $lesson['start_min'], $typed));
        arsort($minutes);

        return [
            'at' => $at, 'campus_id' => $first['campus_id'], 'student_id' => $first['student_id'],
            'grade' => $first['grade'], 'subject_id' => $first['subject_id'], 'class_type' => $first['class_type'], 'duration_min' => (int) array_key_first($minutes),
            // Times that come back are the weekly ones; without any, every time counts.
            'slots' => array_map(fn (int $time): array => [intdiv($time, 1440), $time % 1440], array_keys(array_filter($times, fn (int $n): bool => $n >= 2) ?: $times)),
        ];
    }

    /**
     * Did the student lately have this subject? A trial before the first real contract does not count.
     *
     * @param PastLesson $first
     * @param list<non-empty-list<PastLesson>> $earlier
     */
    private static function isRenewal(array $first, array $earlier): bool
    {
        $since = self::date($first['created'], -self::SAME_SUBJECT_DAYS);
        foreach ($earlier as $contract) {
            foreach ($contract as $i => $lesson) {
                $stood = !in_array($lesson['status'], [SessionStatus::CANCELLED, SessionStatus::VOIDED], true) || $lesson['updated'] >= $first['created'];
                $lately = ($stood && $lesson['date'] >= $since) || ($i === 0 && self::date($lesson['created']) >= $since);
                if ($lately && $lesson['subject_id'] === $first['subject_id'] && ($first['class_type'] === 'trial' || $lesson['class_type'] !== 'trial')) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function date(int $moment, int $days = 0): string
    {
        return gmdate('Y-m-d', $moment + $days * self::DAY);
    }
}
