<?php

namespace App\Services\SeasonPlan;

use App\Models\SeasonPlanDecision;
use App\Support\AccountingCourseClarity;
use Illuminate\Support\Carbon;

/**
 * 寒假加課 for one campus: candidates with a reason, dates that pass the booking rules, and a message the director may copy.
 * Reading it saves nothing, sends nothing and books nothing. Held-back students are counted, never listed.
 */
final class SeasonPlanService
{
    public const GRADES = [1 => '小一', '小二', '小三', '小四', '小五', '小六', '國一', '國二', '國三', '高一', '高二', '高三'];

    public function __construct(private readonly SeasonPlanCandidates $candidates, private readonly SeasonPlanSlots $slots) {}

    /** @return array{enabled:bool,season:array<string,mixed>,counts:array<string,int>,items:list<array<string,mixed>>} */
    public function plan(int $branch): array
    {
        $counts = ['students' => 0, 'suggested' => 0, 'held_back' => 0, 'no_reason' => 0, 'no_slot' => 0, 'open' => 0, 'closure_only' => 0, 'approved' => 0, 'skipped' => 0];
        $enabled = SeasonPlanSettings::enabledFor($branch);
        $rows = $enabled ? $this->rows($branch, $counts) : [];

        return ['enabled' => $enabled, 'season' => SeasonPlanSettings::season(), 'counts' => $counts, 'items' => array_map($this->item(...), $rows)];
    }

    /**
     * Saves the director's answer; null when the suggestion is not on the list (held back or not). It books and sends nothing.
     *
     * @return array{decision:?string,parent_answer:?string}|null
     */
    public function decide(int $branch, int $studentId, int $courseId, ?string $decision, ?string $answer, int $userId): ?array
    {
        $row = collect($this->rows($branch))->first(fn (array $c) => $c['student_id'] === $studentId && (int) $c['course']->ID === $courseId);
        if ($row === null) {
            return null;
        }
        $key = ['campus_id' => $branch, 'season_key' => SeasonPlanSettings::season()['key'], 'student_id' => $studentId, 'student_class_id' => $courseId];
        $saved = $row['saved'] ?? SeasonPlanDecision::query()->firstOrNew($key);
        $values = ['decision' => $decision, 'parent_answer' => $answer, 'decided_by' => $userId,
            'slots' => $decision === SeasonPlanDecision::APPROVED ? $row['slots'] : null];
        SeasonPlanDecision::query()->updateOrCreate($saved->exists ? ['id' => $saved->id] : $key, $values);

        return ['decision' => $decision, 'parent_answer' => $answer];
    }

    /**
     * Lessons held inside the season, for the students who had a reason before it started: suggested against held back. The
     * groups are rebuilt from the records of that time, so nothing that happens during the season moves a student.
     *
     * A prepaid course that is fully planned gives up its farthest lesson when one is booked in the break, so a season lesson
     * can be one pulled forward. The long window (some weeks more, up to yesterday) shows whether lessons were really added.
     *
     * @return array<string,mixed>
     */
    public function result(int $branch): array
    {
        $season = SeasonPlanSettings::season();
        $rows = collect($this->candidates->at($branch, min($season['starts_on'], $this->tomorrow()), false));
        [$held, $suggested] = $rows->where('reasons', '<>', [])->pluck('student_id')->unique()->partition(SeasonPlanSettings::heldBack(...))->all();
        $compare = function (string $to) use ($season, $held, $suggested): array {
            $lessons = $this->candidates->lessonsHeld($held->merge($suggested)->all(), $season['starts_on'], $to);
            [$s, $h] = array_map(fn ($ids) => ['students' => $ids->count(), 'lessons' => (int) $lessons->only($ids->all())->sum()], [$suggested, $held]);

            return ['suggested' => $s, 'held_back' => $h, 'extra_lessons_per_100' => $s['students'] && $h['students']
                ? round(($s['lessons'] / $s['students'] - $h['lessons'] / $h['students']) * 100, 1) : null];
        };
        $long = min(Carbon::parse($season['ends_on'])->addWeeks((int) config('season_plan.result_weeks'))->toDateString(),
            Carbon::parse(SeasonPlanSettings::today())->subDay()->toDateString());

        return ['season_key' => $season['key']] + $compare($season['ends_on'])
            + ['long_window' => ['from' => $season['starts_on'], 'to' => $long] + $compare($long)];
    }

    /**
     * The listed candidates with their `slots` and `saved` decision. In the counts, students = suggested + held_back +
     * no_reason + no_slot (each student once).
     */
    private function rows(int $branch, array &$counts = []): array
    {
        $decisions = SeasonPlanDecision::query()->where('campus_id', $branch)->where('season_key', SeasonPlanSettings::season()['key'])
            ->orderBy('updated_at')->orderBy('id')->get()->toBase()->keyBy('student_class_id');
        // Matched on any contract of the same student and subject, so a renewal keeps the decision.
        $all = collect($this->candidates->at($branch, $this->tomorrow()))->map(function (array $c) use ($decisions) {
            $saved = $decisions->only($c['course_ids'])->last();

            return $c + ['saved' => $saved, 'keep' => $saved->slots ?? []];
        });
        // A decided student stays listed when the reason is solved.
        $listed = $all->filter(fn (array $c) => $c['reasons'] !== [] || $c['saved']?->decision !== null);
        [$held, $open] = $listed->partition(fn (array $c) => SeasonPlanSettings::heldBack($c['student_id']));
        $open = $open->sortBy($this->order(...))->values();
        // Seats go to approved suggestions first, and last to the ones the director or the parent turned down.
        $slots = $this->slots->allocate($open->sortBy(fn (array $c) => match (true) {
            $c['saved']?->decision === SeasonPlanDecision::SKIPPED, $c['saved']?->parent_answer === 'no' => 2,
            default => $c['saved']?->decision === null ? 1 : 0,
        })->all(), $branch);
        $rows = $open->map(fn (array $c, int $i) => $c + ['slots' => $slots[$i]])
            ->filter(fn (array $c) => $c['slots'] !== [] || $c['saved']?->decision !== null)->values();

        $students = fn ($some) => $some->pluck('student_id')->unique()->count();
        $counts['students'] = $students($all);
        $counts['held_back'] = $students($held);
        $counts['no_reason'] = $counts['students'] - $students($listed);
        $counts['suggested'] = $students($rows);
        $counts['no_slot'] = $students($open) - $counts['suggested'];
        [$closureOnly, $undecided] = $rows->filter(fn (array $c) => $c['saved']?->decision === null)->partition($this->onlyClosure(...));
        $counts['open'] = $undecided->count();
        $counts['closure_only'] = $closureOnly->count();
        $counts['approved'] = $rows->where('saved.decision', SeasonPlanDecision::APPROVED)->count();
        $counts['skipped'] = $rows->where('saved.decision', SeasonPlanDecision::SKIPPED)->count();

        return $rows->all();
    }

    /** 高三, 國三, a stuck point, overdue unit or lower score, the rest, and a closed day alone last; then fewer lessons lately. */
    private function order(array $c): array
    {
        $kinds = array_unique(array_column($c['reasons'], 'kind'));
        $group = match (true) {
            $this->onlyClosure($c) => 4,
            $c['grade'] === 12 => 0,
            $c['grade'] === 9 => 1,
            array_intersect($kinds, ['stuck', 'overdue', 'score']) !== [] => 2,
            default => 3,
        };

        return [$group, $c['recent_lessons'], -count($kinds), $c['student_id'], $c['course']->ID];
    }

    private function onlyClosure(array $c): bool
    {
        return array_unique(array_column($c['reasons'], 'kind')) === ['closure'];
    }

    private function tomorrow(): string
    {
        return Carbon::parse(SeasonPlanSettings::today())->addDay()->toDateString();
    }

    private function item(array $c): array
    {
        return [
            'student_id' => $c['student_id'], 'student_name' => $c['student_name'], 'grade_label' => self::GRADES[$c['grade']] ?? '',
            'course_id' => (int) $c['course']->ID, 'subject' => $c['subject'], 'teacher_name' => $c['teacher_name'],
            'class_type_label' => AccountingCourseClarity::classTypeLabel($c['course']->ClassType),
            'reasons' => $c['reasons'], 'only_closure' => $this->onlyClosure($c), 'slots' => $c['slots'], 'message' => $this->message($c, $c['slots']),
            'decision' => $c['saved']?->decision, 'parent_answer' => $c['saved']?->parent_answer,
        ];
    }

    /**
     * For the parent; empty when there is no date to offer. Only the subject, the unit titles of the plan and the dates: stuck points and the other loop fields are
     * teacher-internal (LearningRecord::LOOP_FIELDS), and scores and notes stay out too.
     */
    private function message(array $c, array $slots): string
    {
        if ($slots === []) {
            return '';
        }
        ['name' => $season, 'closure' => $closure] = SeasonPlanSettings::season();
        [$name, $subject] = [$c['student_name'], $c['subject']];
        $why = match (true) {
            $c['units'] !== [] => "{$name}的{$subject}學習計畫裡，" . implode('、', array_map(fn ($t) => "「{$t}」", $c['units'])) . "還沒有上完，想利用{$season}補上。",
            $c['next_exam'] !== null => "{$c['next_exam']['name']} " . Carbon::parse($c['next_exam']['ends_on'])->format('n/j') . " 結束後，如果{$name}接著準備{$c['next_exam']['next']}，可以利用{$season}多複習{$subject}。",
            $c['closed'] !== [] => implode('、', array_map(SeasonPlanSettings::dayLabel(...), $c['closed'])) . "遇到{$closure}停課，{$name}當天固定的{$subject}課不上，想在{$season}另外找時間上課。",
            array_diff(array_column($c['reasons'], 'kind'), ['exam']) !== [] => "從最近的學習紀錄看，{$name}的{$subject}還有可以再練熟的地方，想利用{$season}多練習。",
            default => "想利用{$season}，幫{$name}多複習{$subject}。",
        };
        $dates = array_map(fn (array $s) => '・' . SeasonPlanSettings::dayLabel($s['date']) . "{$s['start_time']}–{$s['end_time']}", $slots);
        $extra = $c['closed'] !== [] && $c['units'] === [] ? '' : '這是平常課程以外的加課，';

        return implode("\n", ["{$name}的家長您好：", $why, "{$extra}課表上目前可以安排的時間是：", ...$dates,
            '如果有合適的時間，請回覆我們，我們再和老師確認。不方便也沒關係，平常的課照常上。']);
    }
}
