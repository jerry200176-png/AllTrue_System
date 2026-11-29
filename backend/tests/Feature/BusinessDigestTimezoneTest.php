<?php

namespace Tests\Feature;

use App\Services\BusinessDigestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\HourlyCourseFixture;
use Tests\TestCase;

final class BusinessDigestTimezoneTest extends TestCase
{
    use RefreshDatabase;
    use HourlyCourseFixture;

    public function test_last_nights_lesson_does_not_hide_a_stranded_course_after_taipei_midnight(): void
    {
        $instant = Carbon::parse('2030-01-08 01:00:00', 'Asia/Taipei');
        $previousZone = DB::selectOne('SELECT @@session.time_zone AS zone')->zone;
        $this->travelTo($instant);
        try {
            DB::statement("SET SESSION time_zone = '+00:00'");
            DB::statement('SET SESSION timestamp = ' . $instant->timestamp);
            [, $course] = $this->makeDirectorAndCourse();
            DB::table('ClassSession')->insert([
                'StudentClassID' => $course->ID, 'SessionDate' => '2030-01-07',
                'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'scheduled',
            ]);
            $digest = app(BusinessDigestService::class);
            $list = $digest->strandedPeople(1);
            $this->assertContains((int) $course->ID, array_column($list, 'student_class_id'));
            $metrics = $digest->metrics(1);
            $this->assertSame(0, $metrics['coverage']['sessions_next_7d']);
            $this->assertSame(1, $metrics['retention']['dormant_prepaid_students']);

            // The inclusive seventh day counts. The eighth day does not.
            foreach (['2030-01-15', '2030-01-16'] as $date) {
                DB::table('ClassSession')->insert([
                    'StudentClassID' => $course->ID, 'SessionDate' => $date,
                    'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'scheduled',
                ]);
            }
            $metrics = app(BusinessDigestService::class)->metrics(1);
            $this->assertSame(1, $metrics['coverage']['sessions_next_7d']);
            $this->assertSame(0, $metrics['retention']['dormant_prepaid_students']);
        } finally {
            DB::statement('SET SESSION timestamp = DEFAULT');
            DB::statement('SET SESSION time_zone = ?', [$previousZone]);
            $this->travelBack();
        }
    }
}
