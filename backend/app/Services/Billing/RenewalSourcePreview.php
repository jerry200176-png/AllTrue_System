<?php

namespace App\Services\Billing;

use App\Models\Student;
use App\Models\StudentClass;
use App\Services\Scheduling\ContractSessionSchedule;

final class RenewalSourcePreview
{
    /** @return array<string, mixed> */
    public static function make(StudentClass $studentClass, ?Student $student, bool $includeBillingCampus): array
    {
        return [
            'id' => (int) $studentClass->ID,
            'student_id' => (int) $studentClass->StudentID,
            'student_name' => data_get($student, 'name'),
            ...($includeBillingCampus ? ['billing_campus_id' => (int) $student?->CampusID] : []),
            'subject_id' => (int) ($studentClass->SubjectID ?? 0),
            'teacher_id' => (int) ($studentClass->TeacherID ?? 0),
            'schedule_mode' => (string) ($studentClass->ScheduleMode ?? ''),
            'start_date' => ContractSessionSchedule::normalizeDateString($studentClass->StartDate ?? null),
            'end_date' => ContractSessionSchedule::normalizeDateString($studentClass->EndDate ?? null),
            'paid' => (int) ($studentClass->Paid ?? 0),
            'remaining_sessions' => (int) ($studentClass->RemainingSessions ?? 0),
        ];
    }
}
