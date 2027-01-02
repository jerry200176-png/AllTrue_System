<?php

namespace App\Services\SeasonPlan;

use App\Models\SeasonPlanDecision;
use App\Support\AccountingCourseClarity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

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
        $rows = $enabled ? $this->rows($branch, null, $counts) : [];

        return ['enabled' => $enabled, 'season' => SeasonPlanSettings::season(), 'counts' => $counts, 'items' => array_map($this->item(...), $rows)];
    }

    /**
     * Only the counts of the page's filters, for a badge. Kept ten minutes or until the next decision of this campus; the cache holds no names.
     *
     * @return array{enabled:bool,season:array<string,mixed>,counts:array<string,int>}
     */
    public function summary(int $branch): array
    {
        $filters = ['open' => 0, 'closure_only' => 0, 'approved' => 0, 'skipped' => 0];
        $enabled = SeasonPlanSettings::enabledFor($branch);
        $counts = $enabled ? Cache::remember(self::summaryKey($branch), 600, fn () => array_intersect_key($this->plan($branch)['counts'], $filters)) : $filters;

        return ['enabled' => $enabled, 'season' => SeasonPlanSettings::season(), 'counts' => $counts];
    }

    private static function summaryKey(int $branch): string
    {
        return 'season-plan:summary:' . SeasonPlanSettings::season()['key'] . ":$branch";
    }

    /**
     * Saves the director's answer. It books and sends nothing. An approval keeps exactly the dates the director saw, or, when one
     * of them no longer fits, saves nothing and returns the item as it is now. 404: not on the list (held back or not).
     *
     * @param  array{student_id:int,course_id:int,decision:?string,parent_answer:?string,slots:list<array{date:string,start_time:string,end_time:string,shared:bool}>}  $change
     * @return array{int,array<string,mixed>} HTTP status and body
     */
    public function decide(int $branch, array $change, int $userId): array
    {
        // One at a time for all campuses, because they share teachers: two directors must not both approve the last seat.
        return Cache::lock('season-plan:' . SeasonPlanSettings::season()['key'], 30)->block(10, function () use ($branch, $change, $userId): array {
            $row = collect($this->rows($branch, $change))->first($this->isChanged($change));
            if ($row === null) {
                return [404, ['message' => '這位學生的這一科不在目前的建議名單，請重新整理。']];
            }
            $approved = $change['decision'] === SeasonPlanDecision::APPROVED;
            if ($approved && $change['slots'] === [] && $row['saved']->getOriginal('decision') !== SeasonPlanDecision::APPROVED) {
                throw ValidationException::withMessages(['slots' => '沒有日期，不能核准。']);
            }
            if ($approved && count($row['slots']) < count($change['slots'])) {
                $now = collect($this->rows($branch))->first($this->isChanged($change));

                return [409, ['message' => '有時段剛被排走，沒有儲存。請看新的日期再決定。', 'item' => $now ? $this->item($now) : null]];
            }
            // The dates as the director saw them, with today's `booked` mark. Without dates in the request, the saved ones that still
            // fit: what someone else got in the meantime does not come back.
            $slots = $approved && $change['slots'] !== [] ? array_map(fn (array $seen, array $now) => $seen + $now, $change['slots'], $row['slots']) : $row['slots'];
            $stored = array_map(fn (array $s) => array_diff_key($s, ['booked' => true]), $slots);
            $row['saved']->fill(['decided_by' => $userId, 'slots' => $approved ? $stored : null])->save();
            Cache::forget(self::summaryKey($branch));

            return [200, ['decision' => $change['decision'], 'parent_answer' => $change['parent_answer'], 'slots' => $slots, 'message' => $this->message($row, $slots)]];
        });
    }

    private function isChanged(array $change): \Closure
    {
        return fn (array $c) => $c['student_id'] === $change['student_id'] && (int) $c['course']->ID === $change['course_id'];
    }

    /**
     * Lessons held inside the season: suggested against held back. The groups are all students who were active before it
     * started, with or without a reason, so nothing done during the season moves a student in or out.
     *
     * A contract that is fully planned uses its farthest planned lesson when one is added in the break (加課, or the swap of a
     * shared package), so a season lesson can be one pulled forward. The long window (some weeks more, up to yesterday) shows whether
     * lessons were really added.
     * Known and accepted: a transferred student, a back-filled lesson or an old move without OriginalSessionDate can still shift the groups.
     *
     * @return array<string,mixed>
     */
    public function result(int $branch): array
    {
        $season = SeasonPlanSettings::season();
        [$held, $suggested] = $this->candidates->activeStudents($branch, min($season['starts_on'], $this->tomorrow()))->partition(SeasonPlanSettings::heldBack(...))->all();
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
     * no_reason + no_slot (each student once). $change = a decision to try out: applied to the row in memory, not saved.
     */
    private function rows(int $branch, ?array $change = null, array &$counts = []): array
    {
        $key = ['campus_id' => $branch, 'season_key' => SeasonPlanSettings::season()['key']];
        $decisions = SeasonPlanDecision::query()->where($key)->orderBy('updated_at')->orderBy('id')->get()->toBase()->keyBy('student_class_id');
        $pinned = $decisions->map(fn (SeasonPlanDecision $d) => collect($d->slots)->pluck('date')->filter(fn ($on) => $on > SeasonPlanSettings::today())->values()->all())->all();
        $rows = $this->candidates->at($branch, $this->tomorrow(), $pinned, $decisions->whereNotNull('decision')->keys()->all());
        $all = collect($rows)->map(function (array $c) use ($decisions, $change, $key) {
            // The contract's own decision; a contract that took its place (renewed, or bought since) takes it over.
            $saved = $decisions->get($c['decided_id']) ?? $decisions->only($c['course_ids'])->last();
            $keep = $known = $saved->slots ?? [];
            if ($changed = $change && $this->isChanged($change)($c)) {
                $keep = $change['slots'] ?: $known;
                $saved ??= new SeasonPlanDecision($key + ['student_id' => $c['student_id']]);
                $saved->fill(['student_class_id' => $c['course']->ID, 'decision' => $change['decision'], 'parent_answer' => $change['parent_answer']]);
            }
            $approved = $saved?->decision === SeasonPlanDecision::APPROVED;

            return $c + ['saved' => $saved, 'changed' => $changed, 'keep' => $approved ? $keep : null, 'known' => $known];
        });
        // A decided student stays listed when the reason is solved.
        $listed = $all->filter(fn (array $c) => $c['reasons'] !== [] || $c['saved']?->getOriginal('decision') !== null);
        [$held, $open] = $listed->partition(fn (array $c) => SeasonPlanSettings::heldBack($c['student_id']));
        $open = $open->sortBy($this->order(...))->values();
        // Seats go to approved suggestions first (a new approval after the ones before it), and last to the ones the director or
        // the parent turned down.
        $slots = $this->slots->allocate($open->sortBy(fn (array $c) => match (true) {
            $c['changed'] && $c['keep'] !== null => 1,
            $this->isTurnedDown($c) => 3,
            default => $c['saved']?->decision === null ? 2 : 0,
        })->all(), $branch);
        $rows = $open->map(fn (array $c, int $i) => $c + ['slots' => $slots[$i]])
            ->filter(fn (array $c) => $c['slots'] !== [] || $c['saved']?->decision !== null || $c['changed'])->values();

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

        return $this->sharePulls($rows)->all();
    }

    /**
     * Each planned lesson is promised once, in row order (a row turned down comes last), and never more than the dates still
     * to book: not on the calendar yet and not past.
     */
    private function sharePulls(Collection $rows): Collection
    {
        $promised = $pulls = [];
        foreach ($rows->sortBy(fn (array $c) => $this->isTurnedDown($c) ? 1 : 0) as $i => $c) {
            $toBook = count(array_filter($c['slots'], fn (array $s) => !$s['booked'] && $s['date'] > SeasonPlanSettings::today()));
            $mine = array_slice(array_diff_key($c['room']['pulls'], $promised), 0, $toBook, true);
            $promised += $mine;
            $pulls[$i] = array_values($mine);
        }

        return $rows->map(fn (array $c, int $i) => $c + ['pulls' => $pulls[$i]]);
    }

    private function isTurnedDown(array $c): bool
    {
        return $c['saved']?->decision === SeasonPlanDecision::SKIPPED || $c['saved']?->parent_answer === 'no';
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
            'reasons' => $c['reasons'], 'only_closure' => $this->onlyClosure($c),
            'open_lessons' => $c['room']['open_lessons'], 'book' => $c['room']['book'], 'book_via' => $c['room']['via'], 'pulls' => $c['pulls'],
            'slots' => $c['slots'], 'message' => $this->message($c, $c['slots']),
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

        return implode("\n", ["{$name}的家長您好：", $why, '堂數怎麼算，我們再跟您說明。課表上目前可以安排的時間是：', ...$dates,
            '如果有合適的時間，請回覆我們，我們再和老師確認。不方便也沒關係，平常的課照常上。']);
    }
}
