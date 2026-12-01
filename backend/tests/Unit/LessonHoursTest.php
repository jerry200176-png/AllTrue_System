<?php

namespace Tests\Unit;

use App\Support\LessonHours;
use PHPUnit\Framework\TestCase;

class LessonHoursTest extends TestCase
{
    public function test_only_a_readable_one_off_lesson_gives_its_own_length(): void
    {
        $this->assertSame(90, LessonHours::oneOffMinutes(1, '16:00:00', '17:30:00'));
        $this->assertSame(150, LessonHours::oneOffMinutes(true, '19:30', '22:00'));
        $this->assertNull(LessonHours::oneOffMinutes(0, '16:00:00', '17:30:00'), 'weekly lesson keeps the contract length');
        $this->assertNull(LessonHours::oneOffMinutes(null, '16:00:00', '17:30:00'));
        $this->assertNull(LessonHours::oneOffMinutes(1, '16:00:00', null));
        $this->assertNull(LessonHours::oneOffMinutes(1, '16:00:00', '16:10:00'), 'under 30 minutes is not a lesson length');
        $this->assertNull(LessonHours::oneOffMinutes(1, '18:00:00', '16:00:00'));
    }
}
