<?php

namespace App\Support;

use App\Models\GradePromotionResult;
use App\Models\Student;
use App\Services\GradePromotionService;

/**
 * #6225: the grade (Student.ClassID 1..12 = P1..H3) a student was in on a past date. Student only stores today's grade, so
 * the yearly promotions that came after the date are undone: the earliest later one says what the grade was before it.
 * Null when the result is not one of the grades the exam was for. A grade edited by hand leaves no promotion record, so for an
 * exam set for several grades the answer can then still be the later grade.
 */
final class StudentGradeOn
{
    private const CODES = ['P1', 'P2', 'P3', 'P4', 'P5', 'P6', 'J1', 'J2', 'J3', 'H1', 'H2', 'H3'];

    /** @var array<int, string> season year => grade before that year's promotion (effective on GradePromotionService's date) */
    private array $before;

    public function __construct(private readonly Student $student)
    {
        $this->before = GradePromotionResult::query()->where('student_id', $student->id)
            ->orderBy('season_year')->pluck('from_grade', 'season_year')->all();
    }

    /** @param array<int, int|string>|null $gradeIds the grades the exam was for */
    public function at(?string $date, ?array $gradeIds): ?int
    {
        $grade = (int) $this->student->getAttribute('ClassID');
        foreach ($date ? $this->before : [] as $year => $from) {
            if ($date < app(GradePromotionService::class)->adminDateForYear((int) $year)->toDateString()) {
                $i = array_search((string) $from, self::CODES, true);
                $grade = $i === false ? 0 : $i + 1;
                break;
            }
        }

        return in_array($grade, array_map('intval', $gradeIds ?? []), true) ? $grade : null;
    }
}
