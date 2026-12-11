<?php

namespace App\Console\Commands;

use App\Models\Campus;
use App\Models\SchoolExamPeriod;
use App\Services\SchoolExamPeriodReference;
use App\Services\SchoolNameGrouper;
use App\Services\StudentExamPeriodResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * #6165: fill each campus's blank 段考 dates for the current term from the reference table, by the rule the panel's
 * 帶入 button uses: one reference school, one date for that slot, a date for the whole school, nothing saved yet.
 * The school must be in the city typed in its name or in the campus's usual city (fillRows()); a same-named school
 * in another city is never filled. Inserts only; never edits or deletes a saved row.
 */
class FillSchoolExamPeriodsFromReference extends Command
{
    protected $signature = 'exam-periods:fill-reference {--dry-run : Count what would be filled, write nothing}';

    protected $description = 'Fill blank whole-school exam dates of the current term from the reference table (#6165)';

    // The labels SchoolExamPeriodsPanel.vue saves for each slot.
    private const LABELS = [1 => '第一次段考', 2 => '第二次段考', 3 => '期末考'];

    public function handle(SchoolExamPeriodReference $ref, SchoolNameGrouper $grouper, StudentExamPeriodResolver $resolver): int
    {
        [$year, $semester] = $resolver->currentTerm();
        $dry = (bool) $this->option('dry-run');
        $filled = [];
        if ($ref->year === $year && $ref->semester === $semester) {
            foreach (Campus::query()->where('active', true)->orderBy('id')->pluck('id') as $campusId) {
                $filled[(int) $campusId] = $this->fillCampus((int) $campusId, $ref, $grouper, $dry);
            }
        }
        $byCampus = implode(',', array_map(fn ($id, $n) => "$id:$n", array_keys($filled), $filled));
        $line = 'filled=' . array_sum($filled) . " term={$year}-{$semester}" . ($dry ? ' dry_run=1' : '') . " by_campus={$byCampus}";
        $this->info($line);
        Log::info("exam-periods:fill-reference {$line}");

        return self::SUCCESS;
    }

    private function fillCampus(int $campusId, SchoolExamPeriodReference $ref, SchoolNameGrouper $grouper, bool $dry): int
    {
        $groups = $grouper->campusGroups($campusId);
        // The campus's usual city: the city of more than half of its schools whose name is found once in the table,
        // with at least 3 such schools; otherwise none, and only schools with a typed city are filled.
        $unique = array_filter(array_map(fn ($g) => $ref->schoolRows([$g['school_name'], ...$g['variants']]), $groups));
        $cities = array_count_values(array_map(fn ($rows) => $rows[0][0], $unique));
        $top = $cities ? max($cities) : 0;
        $usual = count($unique) >= 3 && $top * 2 > count($unique) ? (string) array_search($top, $cities, true) : '';
        $saved = [];
        $existing = SchoolExamPeriod::query()->where('campus_id', $campusId)
            ->where('academic_year', $ref->year)->where('semester', $ref->semester)->get(['school_name', 'seq']);
        foreach ($existing as $p) {
            $saved[$grouper->key($p->school_name) . '|' . $p->seq] = true; // any grade scope blocks the slot
        }
        $now = now();
        $inserts = [];
        foreach ($groups as $g) {
            $rows = $ref->fillRows([$g['school_name'], ...$g['variants']], $usual);
            foreach (self::LABELS as $seq => $label) {
                $slot = array_values(array_filter($rows, fn ($r) => $r[4] === $seq));
                if (count($slot) !== 1 || !SchoolExamPeriodReference::whole($slot[0]) || isset($saved["{$g['key']}|$seq"])) {
                    continue;
                }
                // ponytail: a director who deletes an auto-filled row gets it back the next night; editing the date is
                // the way to correct it. Add a "do not fill" mark per slot if deleting turns out to be how people correct.
                $inserts[] = [
                    'campus_id' => $campusId, 'school_name' => $grouper->display($g['school_name']),
                    'academic_year' => $ref->year, 'semester' => $ref->semester, 'seq' => $seq, 'label' => $label,
                    'start_date' => $slot[0][5], 'end_date' => $slot[0][6], 'grade_ids' => null, 'grade_key' => 'all',
                    'created_by' => null, 'created_at' => $now, 'updated_at' => $now,
                ];
            }
        }
        if ($dry || $inserts === []) {
            return count($inserts);
        }

        // The unique scope key turns a row a director saved a moment ago into a skipped insert, never a second row.
        return DB::table('school_exam_periods')->insertOrIgnore($inserts);
    }
}
