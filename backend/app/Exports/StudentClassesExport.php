<?php

namespace App\Exports;

use App\Models\Student;
use App\Models\StudentClass;
use App\Services\LessonBalance;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;

class StudentClassesExport implements FromCollection, WithHeadings
{
    /**
     * @param int[]|null $planCampusIds campuses whose shared-plan figures the caller may read; null = every campus
     * (super_admin). The rows themselves are not limited by this.
     */
    public function __construct(private ?array $planCampusIds = [])
    {
    }

    public function collection()
    {
        // #6612: the lesson balance is not a column to copy; a shared-plan member shows its plan's. package_id tells which
        // rows share one plan, so the same balance is not added up once per subject.
        $rows = StudentClass::query()->get([
            'ID',
            'StudentID',
            'GradeID',
            'SubjectID',
            'ClassType',
            'TeacherID',
            'by1',
            'Period',
            'StartDate',
            'EndDate',
            'week',
            'time',
            'week1',
            'time1',
            'week2',
            'time2',
            'week3',
            'time3',
            'week4',
            'time4',
            'week5',
            'time5',
            'week6',
            'time6',
            'TotalHours',
            'Charge',
            'Pay',
            'PayDate',
            'Paid',
            'Disconunt',
            'Rate',
            'LearnTimeID',
            'room_id',
            'ScheduleMode',
            'SessionCount',
            DB::raw('NULL as remaining_sessions'),
            'MDate',
            'Stop',
            'PackageID',
        ]);
        // Outside those campuses a course shows only its own stored counter, as before, never a plan's figure or id.
        $students = $this->planCampusIds === null ? null
            : Student::query()->whereIn('CampusID', $this->planCampusIds)->pluck('id')->flip();
        [$inScope, $outside] = $rows->partition(static fn (StudentClass $row): bool => $students === null || $students->has((int) $row->StudentID));
        $balances = app(LessonBalance::class)->forCourses($inScope->modelKeys())
            + app(LessonBalance::class)->forContracts($outside->modelKeys());

        return $rows->each(static function (StudentClass $row) use ($balances): void {
            $balance = $balances[(int) $row->ID] ?? null;
            $row->setAttribute('remaining_sessions', $balance['remaining'] ?? null);
            $row->setAttribute('PackageID', $balance['package_id'] ?? null);
        });
    }

    public function headings(): array
    {
        return [
            'id',
            'student_id',
            'grade_id',
            'subject_id',
            'class_type',
            'teacher_id',
            'by1',
            'period',
            'start_date',
            'end_date',
            'week',
            'time',
            'week1',
            'time1',
            'week2',
            'time2',
            'week3',
            'time3',
            'week4',
            'time4',
            'week5',
            'time5',
            'week6',
            'time6',
            'total_hours',
            'charge',
            'pay',
            'pay_date',
            'paid',
            'discount',
            'rate',
            'learn_time_id',
            'room_id',
            'schedule_mode',
            'session_count',
            'remaining_sessions',
            'mdate',
            'stop',
            'package_id',
        ];
    }
}
