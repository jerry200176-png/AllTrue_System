<?php

namespace Tests\Concerns;

use App\Models\LearningRecordFeedback;
use App\Models\Student;
use Illuminate\Support\Facades\DB;

trait BuildsApprovedFeedback
{
    private function approvedFeedback(Student $student): LearningRecordFeedback
    {
        $course = DB::table('StudentClass')->insertGetId([
            'StudentID' => $student->id, 'TeacherID' => 1, 'GradeID' => 1, 'SubjectID' => 1,
            'by1' => 1, 'StartDate' => now()->subMonth(), 'TotalHours' => 20,
        ]);
        $slot = ['SessionDate' => now()->subDay()->toDateString(), 'StartTime' => '14:00', 'EndTime' => '15:00'];
        $lesson = DB::table('ClassSession')->insertGetId($slot + ['StudentClassID' => $course, 'Status' => 'attended']);
        $record = DB::table('LearningRecord')->insertGetId($slot + [
            'StudentID' => $student->id, 'StudentClassID' => $course, 'ClassSessionID' => $lesson, 'TeacherID' => 1,
            'Subject' => 'English', 'Content' => '合成評量', 'Status' => 'approved', 'ApprovedBy' => 1, 'ApprovedAt' => now(),
        ]);

        return LearningRecordFeedback::create([
            'learning_record_id' => $record, 'student_id' => $student->id, 'student_class_id' => $course,
            'class_session_id' => $lesson, 'teacher_id' => 1, 'campus_id' => $student->CampusID, 'content' => '合成回饋',
        ]);
    }
}
