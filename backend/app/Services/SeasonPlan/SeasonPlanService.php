<?php

namespace App\Services\SeasonPlan;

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
        $counts = ['students' => 0, 'suggested' => 0, 'held_back' => 0, 'no_reason' => 0, 'no_slot' => 0, 'approved' => 0, 'skipped' => 0];
        $enabled = SeasonPlanSettings::enabledFor($branch);
        $items = $enabled ? $this->items($branch, $counts) : [];

        return ['enabled' => $enabled, 'season' => SeasonPlanSettings::season(), 'counts' => $counts, 'items' => $items];
    }

    /** students = suggested + held_back + no_reason + no_slot (each student once). */
    private function items(int $branch, array &$counts): array
    {
        $all = collect($this->candidates->at($branch, Carbon::parse(SeasonPlanSettings::today())->addDay()->toDateString()));
        $withReason = $all->where('reasons', '<>', []);
        [$held, $open] = $withReason->partition(fn (array $c) => SeasonPlanSettings::heldBack($c['student_id']));
        // Most different kinds of records first; an exam date alone comes last.
        $open = $open->sortBy(fn (array $c) => [
            -collect($c['reasons'])->pluck('kind')->unique()->sum(fn ($kind) => $kind === 'exam' ? 1 : 2), $c['student_id'], $c['course']->ID,
        ])->values()->all();

        $items = [];
        foreach ($this->slots->allocate($open, $branch) as $i => $slots) {
            if ($slots !== []) {
                $items[] = $this->item($open[$i], $slots);
            }
        }
        $students = fn ($rows) => collect($rows)->pluck('student_id')->unique()->count();
        $counts['students'] = $students($all);
        $counts['held_back'] = $students($held);
        $counts['no_reason'] = $counts['students'] - $students($withReason);
        $counts['suggested'] = $students($items);
        $counts['no_slot'] = $students($open) - $counts['suggested'];

        return $items;
    }

    private function item(array $c, array $slots): array
    {
        return [
            'student_id' => $c['student_id'], 'student_name' => $c['student_name'], 'grade_label' => self::GRADES[$c['grade']] ?? '',
            'course_id' => (int) $c['course']->ID, 'subject' => $c['subject'], 'teacher_name' => $c['teacher_name'],
            'class_type_label' => AccountingCourseClarity::classTypeLabel($c['course']->ClassType),
            'reasons' => $c['reasons'], 'slots' => $slots, 'message' => $this->message($c, $slots),
            'decision' => null, 'parent_answer' => null,
        ];
    }

    /**
     * For the parent. Only the subject, the unit titles of the plan and the dates: stuck points and the other loop fields are
     * teacher-internal (LearningRecord::LOOP_FIELDS), and scores and notes stay out too.
     */
    private function message(array $c, array $slots): string
    {
        $season = SeasonPlanSettings::season()['name'];
        [$name, $subject] = [$c['student_name'], $c['subject']];
        $why = match (true) {
            $c['units'] !== [] => "{$name}的{$subject}學習計畫裡，" . implode('、', array_map(fn ($t) => "「{$t}」", $c['units'])) . "還沒有上完，想利用{$season}補上。",
            array_diff(array_column($c['reasons'], 'kind'), ['exam']) !== [] => "從最近的學習紀錄看，{$name}的{$subject}還有可以再練熟的地方，想利用{$season}多練習。",
            default => "想利用{$season}，幫{$name}多複習{$subject}。",
        };
        $dates = array_map(function (array $s) {
            $day = Carbon::parse($s['date']);

            return "・{$day->month}/{$day->day}（" . ['日', '一', '二', '三', '四', '五', '六'][$day->dayOfWeek] . "）{$s['start_time']}–{$s['end_time']}";
        }, $slots);

        return implode("\n", ["{$name}的家長您好：", $why, '這是平常課程以外的加課，課表上目前可以安排的時間是：', ...$dates,
            '如果有合適的時間，請回覆我們，我們再和老師確認。不方便也沒關係，平常的課照常上。']);
    }
}
