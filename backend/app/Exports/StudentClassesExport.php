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
     * @param int[]|null $campusIds campuses whose students' courses are exported; null = every campus (super_admin),
     * empty = none.
     */
    public function __construct(private ?array $campusIds = [])
    {
    }

    public function collection()
    {
        // #6612: the lesson balance is not a column to copy; a shared-plan member shows its plan's. package_id tells which
        // rows share one plan, so the same balance is not added up once per subject.
        $rows = StudentClass::query()
            ->when($this->campusIds !== null, fn ($q) => $q->whereIn('StudentID', Student::query()->whereIn('CampusID', $this->campusIds)->select('id')))
            ->get([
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
        $balances = app(LessonBalance::class)->forCourses($rows->modelKeys());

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
