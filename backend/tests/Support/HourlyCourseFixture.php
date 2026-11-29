<?php

namespace Tests\Support;

use App\Models\AuthToken;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;

trait HourlyCourseFixture
{
    private function makeDirectorAndCourse(array $overrides = []): array
    {
        $director = User::create([
            'LoginName' => 'rate-unit-director-' . uniqid() . '@test.com',
            'Name' => '主任',
            'PSW' => 'secret',
            'type' => 'A',
            'phone' => '09' . random_int(100000000, 999999999),
            'MustChangePassword' => false,
        ]);
        UserCampus::create([
            'CampusID' => 1,
            'UserID' => $director->id,
            'Admin' => 1,
            'Approved' => 1,
        ]);

        $token = bin2hex(random_bytes(16));
        AuthToken::create([
            'user_id' => $director->id,
            'token' => $token,
            'expires_at' => now()->addDay(),
        ]);

        $student = Student::create([
            'name' => '計價測試學生',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $course = StudentClass::create(array_merge([
            'StudentID' => $student->id,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 99,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-08-01',
            'TotalHours' => 16,
            'Rate' => 750,
            'rate_unit' => 'session',
            'Charge' => 6000,
            'Pay' => 0,
            'Paid' => 0,
            'SessionCount' => 8,
            'RemainingSessions' => 8,
            'SessionDuration' => 120,
            'UsedSessions' => 0,
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'MDate' => now(),
        ], $overrides));

        return [$token, $course];
    }
}
