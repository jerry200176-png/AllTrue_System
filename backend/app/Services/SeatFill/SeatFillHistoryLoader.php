<?php

namespace App\Services\SeatFill;

use App\Models\StudentClass;
use App\Support\TeachingCampus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ABOUTME: Reads the lessons of the last months once per run and learns from them which weekly times families choose.
 * ABOUTME: Read-only; ids and times only, no names. Returns nothing when there is too little to learn from or learning fails.
 *
 * This is the one seat-fill query over all campuses on purpose: one campus alone enrols too few families to learn from.
 * Only the learnt weights and counts of chosen times cross from one campus to another, never a student or a lesson.
 *
 * @phpstan-import-type PastLesson from SeatFillPastEnrolments
 */
final class SeatFillHistoryLoader
{
    /** @var array<string, SeatFillTimeModel|null> by day */
    private array $learnt = [];

    /** Null = rank from the timetable alone, as before. */
    public function modelFor(string $asOf): ?SeatFillTimeModel
    {
        if (!array_key_exists($asOf, $this->learnt)) {
            try {
                $this->learnt[$asOf] = SeatFillTimeModel::learn(new SeatFillPastEnrolments($this->lessons($asOf)), self::seconds($asOf));
            } catch (\Throwable $e) {
                report($e); // the nightly list still comes out, without the learnt part
                $this->learnt[$asOf] = null;
            }
        }

        return $this->learnt[$asOf];
    }

    /** @return list<PastLesson> campus_id is the first campus of the site: partner campuses on one site are one place */
    private function lessons(string $asOf): array
    {
        $rows = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->join('Campus as c', 'c.id', '=', DB::raw(StudentClass::teachingCampusSql()))
            ->where(fn ($q) => $q->whereNull('c.is_test')->orWhere('c.is_test', 0))
            ->where('cs.SessionDate', '>=', Carbon::parse($asOf)->subDays(SeatFillTimeModel::LEARN_DAYS + SeatFillPastEnrolments::SAME_SUBJECT_DAYS)->toDateString())
            ->where('cs.created_at', '<', $asOf)
            ->orderBy('cs.id')
            ->select(['sc.ID as contract', 'sc.MDate', 'sc.StudentID', 'sc.TeacherID', 'sc.SubjectID', 'sc.ClassType', 'st.ClassID as grade', 'c.id as campus',
                'cs.SessionDate', 'cs.OriginalSessionDate', 'cs.StartTime', 'cs.EndTime', 'cs.Status', 'cs.created_at', 'cs.updated_at']);
        $lessons = $sites = [];
        foreach ($rows->cursor() as $row) {
            $lessons[] = [
                'contract_id' => (int) $row->contract, 'registered' => self::seconds($row->MDate ?? $row->created_at), 'student_id' => (int) $row->StudentID, 'teacher_id' => (int) $row->TeacherID,
                'campus_id' => $sites[$row->campus] ??= TeachingCampus::sameSiteIds((int) $row->campus)[0], 'subject_id' => (int) $row->SubjectID, 'grade' => SeatFillSnapshotLoader::grade($row->grade),
                'class_type' => (string) ($row->ClassType ?: 'one_on_one'), 'date' => substr((string) $row->SessionDate, 0, 10), 'first_date' => substr((string) ($row->OriginalSessionDate ?? $row->SessionDate), 0, 10),
                'start_min' => SeatFillTime::minutes($row->StartTime) ?? 0, 'end_min' => SeatFillTime::end($row->EndTime),
                'status' => (string) $row->Status, 'created' => self::seconds($row->created_at), 'updated' => self::seconds($row->updated_at ?? $row->created_at),
            ];
        }

        return $lessons;
    }

    /** The stored wall-clock time as a number; the time zone does not matter, because only differences and days are used. */
    private static function seconds(string $stamp): int
    {
        return (int) strtotime($stamp.' UTC');
    }
}
