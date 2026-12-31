<?php

namespace Tests\Support;

use App\Models\AdmissionInquiry;
use App\Models\Campus;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Services\SeatFill\SeatFillTurns;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ABOUTME: Builds small invented timetables for the seat-fill tests, on a fixed Monday morning.
 * ABOUTME: Every campus, teacher, student and lesson is made up here; `$lessons` remembers the weekly ones for overlap checks.
 */
trait InventedTimetable
{
    private const TODAY = '2026-06-08'; // Monday; the engine looks at 06-09 .. 06-22
    private const MATH = 1;
    private const ENGLISH = 2;

    private int $campus;
    private int $serial = 0;
    /** @var list<array{course:int,student:int|null,teacher:int,campus:int,type:string,date:string,start:string,end:string}> every weekly lesson the test created */
    private array $lessons = [];

    protected function setUpInventedTimetable(): void
    {
        Carbon::setTestNow(Carbon::parse(self::TODAY.' 05:00:00', 'Asia/Taipei'));
        $this->campus = $this->campus();
        $this->turnOn($this->campus);
    }

    protected function tearDownInventedTimetable(): void
    {
        Carbon::setTestNow();
    }

    /**
     * One student in a one-on-two maths lesson on Wednesday 18:00, and a classmate who only takes English.
     *
     * @return array{0:int,1:int,2:int} teacher, student in the lesson, classmate
     */
    private function openMathSeat(?int $room = null): array
    {
        $teacher = $this->teacher();
        $regular = $this->student();
        $this->weekly($regular, $teacher, 3, '18:00', self::MATH, 'one_on_two', null, $room);
        $newcomer = $this->student();
        $this->weekly($newcomer, $this->teacher(), 5, '18:00', self::ENGLISH);

        return [$teacher, $regular, $newcomer];
    }

    private function turnOn(int $campus): void
    {
        // Without turns, so that a test about seats need not know whose turn it is; the tests about turns switch them on.
        config(['seat_fill.enabled' => true, 'seat_fill.campus_ids' => [$campus], 'seat_fill.repeat_days' => 0]);
    }

    private function campus(): int
    {
        return (int) Campus::factory()->create(['name' => '測試分校'.(++$this->serial), 'code' => 'sf'.$this->serial])->id;
    }

    private function teacher(?int $campus = null): int
    {
        $n = ++$this->serial;
        $id = (int) User::create(['LoginName' => "seat-fill-$n@example.com", 'Name' => "測試老師$n", 'PSW' => 'secret', 'type' => 'T',
            'phone' => sprintf('09%08d', $n), 'MustChangePassword' => false])->id;
        DB::table('UserCampus')->insert(['CampusID' => $campus ?? $this->campus, 'UserID' => $id, 'Admin' => 0, 'Approved' => 1]);

        return $id;
    }

    private function student(?int $campus = null, int $grade = 8): int
    {
        return (int) Student::factory()->create(['name' => '測試學生'.(++$this->serial), 'CampusID' => $campus ?? $this->campus, 'ClassID' => $grade])->id;
    }

    /** @param array<string, mixed> $extra */
    private function course(int $student, int $teacher, int $subject, string $type = 'one_on_two', array $extra = []): int
    {
        return (int) StudentClass::query()->insertGetId($extra + [
            'StudentID' => $student, 'TeacherID' => $teacher, 'SubjectID' => $subject, 'ClassType' => $type, 'GradeID' => 8, 'by1' => 1, 'Period' => 4,
            'StartDate' => '2026-05-01', 'TotalHours' => 40, 'SessionCount' => 20, 'SessionDuration' => 120, 'RemainingSessions' => 20, 'UsedSessions' => 0,
            'Charge' => 0, 'Pay' => 0, 'Paid' => 0, 'Rate' => 0, 'Stop' => 0, 'MDate' => now(), 'ScheduleMode' => 'count',
        ]);
    }

    /** A weekly course with its lessons from four weeks ago to some weeks ahead. */
    private function weekly(int $student, int $teacher, int $weekday, string $start, int $subject, string $type = 'one_on_two', ?int $campus = null, ?int $room = null, int $minutes = 120, int $weeksAhead = 4): int
    {
        $course = $this->course($student, $teacher, $subject, $type, ['week' => $weekday, 'time' => $start, 'SessionDuration' => $minutes, 'room_id' => $room]);
        $end = Carbon::parse($start)->addMinutes($minutes)->format('H:i');
        $first = Carbon::parse(self::TODAY)->startOfWeek()->addDays($weekday - 1)->subWeeks(4);
        foreach (range(0, 4 + $weeksAhead) as $week) {
            $date = $first->copy()->addWeeks($week)->toDateString();
            $this->lesson($course, $date, $start, $end, $date < self::TODAY ? 'attended' : 'scheduled');
            $this->lessons[] = ['course' => $course, 'student' => $student, 'teacher' => $teacher, 'campus' => $campus ?? $this->campus,
                'type' => $type, 'date' => $date, 'start' => $start, 'end' => $end];
        }

        return $course;
    }

    /** Nothing planned from this day on, and no lessons left on the stopped contract. */
    private function runOut(int $course, string $from = self::TODAY): void
    {
        DB::table('ClassSession')->where('StudentClassID', $course)->where('SessionDate', '>=', $from)->delete();
        DB::table('StudentClass')->where('ID', $course)->update(['Stop' => 1, 'RemainingSessions' => 0]);
    }

    private function lesson(int $course, string $date, string $start, string $end, string $status): int
    {
        return (int) DB::table('ClassSession')->insertGetId(['StudentClassID' => $course, 'SessionDate' => $date, 'StartTime' => $start, 'EndTime' => $end, 'Status' => $status]);
    }

    /** Gives a student another id, one whose first turn comes this many days after TODAY; returns that id. */
    private function withTurnAfter(int $student, int $days): int
    {
        $turns = new SeatFillTurns(Carbon::parse(self::TODAY)->addDays($days)->toDateString(), []);
        for ($id = 1000 + 100 * ++$this->serial; !$turns->studentDue($id); $id++);
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('Student')->where('id', $student)->update(['id' => $id]);
        DB::table('StudentClass')->where('StudentID', $student)->update(['StudentID' => $id]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        return $id;
    }

    /** A family asked through the public form about maths for a 國二 student. @param array<string, mixed> $extra */
    private function inquiry(array $extra = []): AdmissionInquiry
    {
        DB::table('Subject')->updateOrInsert(['id' => self::MATH], ['School_id' => 0, 'Grade_no' => 0, 'Subject_Name' => 'Math']);
        $inquiry = new AdmissionInquiry();
        $inquiry->forceFill($extra + ['campus_id' => $this->campus, 'status' => 'new', 'parent_name' => '測試家長', 'parent_phone' => '0900000000',
            'parent_phone_hash' => str_repeat('a', 64), 'student_name' => '測試新生', 'student_name_hash' => str_repeat('b', 64),
            'grade' => 'J2', 'subject' => 'Math', 'preferred_slots' => ['平日晚上']])->save();

        return $inquiry;
    }
}
