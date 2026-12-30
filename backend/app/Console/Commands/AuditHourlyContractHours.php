<?php

// ABOUTME: #6879 read-only list of hourly count contracts whose fee does not stand on the summed hours of their lessons.
// ABOUTME: Prints ids and numbers only (no names). There is deliberately no option that changes anything.

namespace App\Console\Commands;

use App\Models\StudentClass;
use App\Services\Billing\HourlyContractHours;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AuditHourlyContractHours extends Command
{
    protected $signature = 'billing:hourly-hours-audit
                            {--campus= : Limit to one campus (Student.CampusID)}
                            {--json : Emit JSON (default is one line per contract)}';

    protected $description = 'Read-only: hourly count contracts whose lessons add up to other hours than the fee stands on. Never writes.';

    public function handle(HourlyContractHours $hours): int
    {
        $campus = $this->option('campus');
        $campusId = $campus !== null && $campus !== '' ? (int) $campus : null;
        $rows = [];
        StudentClass::query()->where('rate_unit', 'hour')->where('Rate', '>', 0)
            ->when($campusId !== null, fn ($q) => $q->whereIn('StudentID', DB::table('Student')->where('CampusID', $campusId)->select('id')))
            ->chunkById(200, function ($courses) use ($hours, &$rows): void {
                $campuses = DB::table('Student')->whereIn('id', $courses->pluck('StudentID')->all())->pluck('CampusID', 'id');
                foreach ($hours->forCourses($courses) as $id => $state) {
                    if ($state['adjustment'] === $state['stored_adjustment']) {
                        continue;
                    }
                    $rows[] = [
                        'student_class_id' => $id,
                        'campus_id' => (int) ($campuses[$courses->firstWhere('ID', $id)->StudentID] ?? 0),
                        'stored_hours' => $state['stored_hours'],
                        'actual_hours' => round($state['actual_minutes'] / 60, 2),
                        'amount_difference' => $state['adjustment'] - $state['stored_adjustment'],
                        'money_on_it' => $state['locked'],
                        'review' => $state['review'],
                    ];
                }
            }, 'ID');

        if ($this->option('json')) {
            $this->line(json_encode(['read_only' => true, 'campus_id' => $campusId, 'rows' => $rows]));

            return self::SUCCESS;
        }
        $this->info('Hourly count contracts whose fee does not stand on their lessons\' hours (READ_ONLY=true): ' . count($rows));
        foreach ($rows as $row) {
            $this->line(sprintf('contract=%d campus=%d stored_hours=%d actual_hours=%s amount_difference=%d money_on_it=%s review=%s',
                $row['student_class_id'], $row['campus_id'], $row['stored_hours'], $row['actual_hours'], $row['amount_difference'],
                $row['money_on_it'] ? 'yes' : 'no', $row['review'] ? 'yes' : 'no'));
        }

        return self::SUCCESS;
    }
}
