<?php

namespace App\Console\Commands;

use App\Services\SeatFill\SeatFillPlanner;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * ABOUTME: Prints who could take the open shared seats of the switched-on campuses (always read-only, ids only).
 * ABOUTME: Does nothing while config seat_fill is off or no campus is listed.
 */
class PlanSeatFillCommand extends Command
{
    protected $signature = 'seat-fill:plan
                            {--campus= : Only this campus (it must be switched on)}
                            {--date= : Plan as if on this day, YYYY-MM-DD, today or later}
                            {--days= : How many coming lesson days to list, 1 to 14 (default: config seat_fill.lesson_days)}
                            {--json : Machine-readable output}';

    protected $description = 'Seat-fill proposals for open one-on-two / one-on-three seats (no writes, no messages).';

    public function handle(SeatFillPlanner $planner): int
    {
        $campuses = SeatFillPlanner::campuses();
        if ($this->option('campus') !== null) {
            $campuses = array_values(array_intersect($campuses, [(int) $this->option('campus')]));
        }
        if ($campuses === []) {
            $this->line($this->option('json') ? '[]' : '補位引擎沒有開啟，或這間分校沒有開啟。沒有查詢任何資料。');

            return self::SUCCESS;
        }
        $today = Carbon::today()->toDateString();
        $date = (string) ($this->option('date') ?? $today);
        // The schedule guard judges from today on, so a past day would get an answer that was never checked.
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $d) !== 1 || !checkdate((int) $d[2], (int) $d[3], (int) $d[1]) || $date < $today) {
            $this->error('--date 要是今天或以後的日期，格式 YYYY-MM-DD。');

            return self::INVALID;
        }

        $days = $this->option('days') === null ? null : (int) $this->option('days');
        if ($days !== null && ($days < 1 || $days > 14)) {
            $this->error('--days 要是 1 到 14。');

            return self::INVALID;
        }

        $reports = $planner->planCampuses($campuses, $date, $days);
        $exit = in_array(true, array_column($reports, 'failed'), true) ? self::FAILURE : self::SUCCESS;
        if ($this->option('json')) {
            $this->line((string) json_encode($reports, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return $exit;
        }
        foreach ($reports as $report) {
            if ($report['failed']) {
                $this->error("分校 {$report['campus_id']}：這次沒有排出名單（系統錯誤，已記錄），其他分校不受影響。");

                continue;
            }
            $this->info("分校 {$report['campus_id']}：空位 {$report['open_seats']} 個，建議 ".count($report['suggestions'])." 筆，被衝堂檢查擋下 {$report['refused']} 筆");
            foreach ($report['suggestions'] as $s) {
                $first = $s['ask_first_student_id'] !== null ? "先問學生 #{$s['ask_first_student_id']} 續課，不續再問 " : '';
                $who = $first.($s['student_id'] !== null ? "學生 #{$s['student_id']}" : "詢問單 #{$s['source_id']}");
                $this->line("  {$s['date']} {$s['start_time']}-{$s['end_time']} 老師 #{$s['teacher_id']} ← {$who}（".['owed' => '還課', 'trial' => '試聽，可能免費', 'paid_new' => '新收入', 'unpaid' => '還沒入帳'][$s['income']].'）'.implode('；', $s['reasons']));
            }
        }

        return $exit;
    }
}
