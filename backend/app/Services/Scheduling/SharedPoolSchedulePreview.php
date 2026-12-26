<?php

namespace App\Services\Scheduling;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\Subject;
use Carbon\Carbon;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** A pool can still have the same subject counts after today's lesson ends, but different dates. */
final class SharedPoolSchedulePreview
{
    /** Lock all linked courses before filtering. A stopped or date-based foreign link still makes ownership ambiguous.
     * @return Collection<int, StudentClass>
     */
    public static function members(CoursePackage $plan): Collection
    {
        $student = Student::query()->whereKey($plan->student_id)->sharedLock()->first();
        $all = StudentClass::where('PackageID', $plan->id)->orderBy('ID')->lockForUpdate()->get();
        abort_unless($student && $plan->isOwnedBy((int) $student->getKey(), $student->CampusID)
            && $all->every(fn (StudentClass $course) => (int) $course->StudentID === (int) $plan->student_id), 403);

        return $all->filter(fn (StudentClass $c) => empty($c->Stop) && ($c->ScheduleMode ?? 'count') === 'count')->values();
    }

    /** Lock current references as well as lessons. Compare against the original state before initiating any delete.
     * @param Collection<int, StudentClass> $members
     * @param Collection<int, ClassSession> $before
     * @param list<int> $moved
     * @return array{input: string, expected: ?string}
     */
    public static function prepare(CoursePackage $plan, Collection $members, Collection $before, array $moved,
        string $today, int $actor, ?string $token): array
    {
        $candidates = $before->whereIn('id', $moved);
        if ($actor <= 0 || $candidates->count() !== count($moved) || ClassSessionDeleteGuard::referencedSessionIds($moved, true)
            || ClassSessionDeleteGuard::datedScheduleSessionIds($candidates, true)) {
            self::changed();
        }
        $ledger = DB::table('package_session_ledger')->where('package_id', $plan->id)->orderBy('id')
            ->sharedLock()->get(['id', 'student_class_id', 'class_session_id', 'delta']);
        $input = self::digest(['rebalance-v1', $actor, $today, $plan->getAttributes(), $ledger,
            $members->map(fn ($row) => $row->getAttributes()), $before->map(fn ($row) => $row->getAttributes()), $moved]);
        if ($token === null) {
            return ['input' => $input, 'expected' => null];
        }
        try {
            $pair = explode('.', Crypt::decryptString($token));
        } catch (DecryptException) {
            self::changed();
        }
        if (count($pair) !== 2 || !hash_equals($input, $pair[0])) {
            self::changed();
        }

        return ['input' => $input, 'expected' => $pair[1]];
    }

    /** @param array<mixed> $values */
    private static function digest(array $values): string
    {
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    /** @param Collection<int, StudentClass> $members */
    public static function calendar(Collection $members, string $today): Collection
    {
        return ClassSession::query()->whereIn('StudentClassID', $members->pluck('ID'))
            ->whereDate('SessionDate', '>=', $today)
            ->whereIn('Status', ['scheduled', 'rescheduled', 'leave_requested'])
            ->orderBy('StudentClassID')->orderBy('SessionDate')->orderBy('StartTime')->orderBy('id')
            ->lockForUpdate()->get(['id', 'StudentClassID', 'SessionDate', 'StartTime', 'EndTime', 'Status', 'IsContractException']);
    }

    /**
     * Ignore auto-increment ids created by the rolled-back preview. Include the original ids so a retry
     * cannot silently replace the just-created lessons again. Never use any client dates as write input.
     *
     * @param Collection<int,StudentClass> $members
     * @param Collection<int,ClassSession> $before
     * @param array{input: string, expected: ?string} $proof
     * @param array<string,mixed> $outcome
     * @return array<string,mixed>
     */
    public static function verify(Collection $members, Collection $before, array $proof, string $today, array $outcome): array
    {
        $after = self::calendar($members, $today);
        $names = Subject::whereIn('id', $members->pluck('SubjectID')->filter()->all())->pluck('Subject_Name', 'id');
        $show = static fn (ClassSession $row): string => substr((string) $row->SessionDate, 0, 10) . ' '
            . substr((string) $row->StartTime, 0, 5) . '–' . substr((string) $row->EndTime, 0, 5);
        $old = $before->groupBy('StudentClassID');
        $new = $after->groupBy('StudentClassID');
        $subjects = [];
        foreach ($members as $course) {
            $id = (int) $course->ID;
            $was = ($old[$id] ?? collect())->map($show)->values()->all();
            $will = ($new[$id] ?? collect())->map($show)->values()->all();
            $subjects[] = [
                'student_class_id' => $id, 'subject' => (string) ($names[$course->SubjectID] ?? '科目'),
                'before' => count($was), 'after' => count($will),
                'added' => self::difference($will, $was), 'removed' => self::difference($was, $will),
            ];
        }
        $payload = ['today' => $today, 'subjects' => $subjects] + $outcome;
        $version = self::digest($payload);
        $now = Carbon::now();
        if ($today !== $now->toDateString()) {
            self::changed();
        }
        // A long plan can cross a lesson's end even within a single request.
        $existing = $before->keyBy('id');
        foreach ($after as $row) {
            if (!$existing->has($row->id) && ContractSessionSchedule::sessionEndedByEndTime(
                substr((string) $row->SessionDate, 0, 10), (string) $row->EndTime, $now)) {
                self::changed();
            }
        }
        if ($proof['expected'] === null) {
            return $payload + ['preview_token' => Crypt::encryptString($proof['input'] . '.' . $version)];
        }
        if (!hash_equals($version, $proof['expected'])) {
            self::changed();
        }

        return $payload;
    }

    private static function changed(): never
    {
        abort(response()->json(['code' => 'rebalance_changed',
            'message' => '課表或可排時段已變動，這次沒有重排。請重新預覽，核對新增和移除的上課日期。'], 409));
    }

    /** @param list<string> $a
     *  @param list<string> $b
     *  @return list<string> */
    private static function difference(array $a, array $b): array
    {
        $counts = array_count_values($b);
        $out = [];
        foreach ($a as $time) {
            if (($counts[$time] ?? 0) > 0) {
                --$counts[$time];
            } else {
                $out[] = $time;
            }
        }
        return $out;
    }
}
