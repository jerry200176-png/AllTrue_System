<?php

namespace Tests\Feature;

use App\Models\{ClassSession, Schedule, Student, UserCampus};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SubjectCreditFixtures;
use Tests\TestCase;

/** #3974 item 1: POST /schedules may not book a new lesson over another lesson of the same student, also on a past date. */
class ScheduleStoreStudentOverlapTest extends TestCase
{
    use RefreshDatabase, SubjectCreditFixtures;

    protected function setUp(): void { parent::setUp(); Carbon::setTestNow('2026-09-30 10:00:00'); }
    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    public function test_a_booking_over_the_students_held_lesson_on_a_past_date_is_refused_and_a_free_slot_is_booked(): void
    {
        [$token, $source, $target] = $this->fixture();
        $campus = (int) Student::findOrFail($source->StudentID)->CampusID;
        UserCampus::firstOrCreate(['UserID' => $source->TeacherID, 'CampusID' => $campus], ['Admin' => 0, 'Approved' => 1]);
        ClassSession::create(['StudentClassID' => $target->ID, 'SessionDate' => '2026-09-28', 'StartTime' => '18:30', 'EndTime' => '20:30', 'Status' => 'attended']);
        $input = ['student_id' => $source->StudentID, 'student_course_id' => $source->ID,
            'teacher_id' => $source->TeacherID, 'branch_id' => $campus, 'day_of_week' => 1,
            'schedule_date' => '2026-09-28', 'start_time' => '18:00', 'end_time' => '20:00',
            'duration_hours' => 2, 'status' => 'scheduled', 'type' => 'normal'];

        $this->withToken($token)->postJson('/api/v1/schedules', $input)
            ->assertStatus(422)->assertJsonPath('code', 'student_slot_conflict');
        $this->assertSame(0, Schedule::where('student_course_id', $source->ID)->count());
        $this->assertSame(0, ClassSession::where('StudentClassID', $source->ID)->whereDate('SessionDate', '2026-09-28')->count());

        $this->withToken($token)->postJson('/api/v1/schedules', array_replace($input, ['start_time' => '21:00', 'end_time' => '23:00']))
            ->assertCreated();
    }
}
