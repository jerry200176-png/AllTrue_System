<?php

namespace App\Services\SeatFill;

/**
 * Finds the teacher for a weekly time. The system knows when a teacher is busy, not when a
 * teacher is willing, so hours the teacher was seen working stand in for willingness.
 *
 * @phpstan-import-type Need from SeatFillRankerDemand
 * @phpstan-type TeacherPick array{teacher:int,fit:float,seats:int,open:bool,knows_grade:bool,knows_student:bool,on_site:bool}
 * @phpstan-type Profile array{subjects:array<int, array<int, int>>, hours:array<int, array{0:int,1:int}>}
 */
final class SeatFillRankerTeachers
{
    /** @var array<int, array<int, Profile>> campus => teacher => profile */
    private array $profiles = [];

    public function __construct(
        private readonly SeatFillRankerSnapshot $snapshot,
        private readonly SeatFillRankerConflicts $conflicts,
    ) {
    }

    /**
     * @param Need $need
     * @return TeacherPick|null null when nobody can take this time
     */
    public function best(array $need, int $weekday, int $start): ?array
    {
        $best = null;
        foreach ($this->candidates($need) as $teacher) {
            $pick = $this->judge($need, $teacher, $weekday, $start);
            if ($pick !== null && ($best === null || [$pick['fit'], -$pick['teacher']] > [$best['fit'], -$best['teacher']])) {
                $best = $pick;
            }
        }

        return $best;
    }

    /**
     * @param Need $need
     * @return TeacherPick|null
     */
    public function judge(array $need, int $teacher, int $weekday, int $start): ?array
    {
        $end = $start + $need['duration_min'];
        $student = $need['student_id'] ?? null;
        $campus = $need['campus_id'];
        if ($teacher <= 0 || $end > 1440 || ! $this->conflicts->studentFree($student, $need['unavailable'] ?? [], $weekday, $start, $end)) {
            return null;
        }
        $room = $this->conflicts->teacherSeats($teacher, $campus, $weekday, $start, $end, $need['class_type'], $student);
        if ($room['seats'] === 0) {
            return null;
        }
        $profile = $this->profiles($campus)[$teacher] ?? ['subjects' => [], 'hours' => []];
        $taught = $profile['subjects'][$need['subject_id']] ?? [];
        $band = SeatFillRankerDemand::band($need['grade'] ?? null);
        $knows = $band !== null && isset($taught[$band]);
        $hours = $profile['hours'][$weekday] ?? null;
        $onSite = $hours !== null && $hours[0] <= $start && $hours[1] >= $end;
        $open = $room['sharing'] !== [];
        // Families stay with the teacher who gave the trial, or who taught this subject before.
        $knowsStudent = array_filter($this->snapshot->ofStudent($student), fn (array $h): bool => $h['teacher'] === $teacher
            && $h['subject'] === $need['subject_id'] && $h['first'] <= $this->snapshot->today) !== [];
        $fit = ($taught !== [] ? 1.0 : 0.25)
            * ($knows ? 2.0 : 1.0)
            * ($onSite ? 1.0 : ($hours !== null ? 0.5 : 0.25))
            * ($open ? 1.5 : 1.0)
            * ($knowsStudent ? 4.0 : 1.0);

        return [
            'teacher' => $teacher,
            'fit' => $fit,
            'seats' => $room['seats'],
            'open' => $open,
            'knows_grade' => $knows,
            'knows_student' => $knowsStudent,
            'on_site' => $onSite,
        ];
    }

    /**
     * Teachers seen teaching this subject here; if there are none, everyone seen here.
     *
     * @param Need $need
     * @return list<int>
     */
    private function candidates(array $need): array
    {
        $profiles = $this->profiles($need['campus_id']);
        $able = array_filter($profiles, static fn (array $p): bool => isset($p['subjects'][$need['subject_id']]));

        return array_keys($able === [] ? $profiles : $able);
    }

    /** @return array<int, Profile> */
    private function profiles(int $campus): array
    {
        if (isset($this->profiles[$campus])) {
            return $this->profiles[$campus];
        }
        $profiles = [];
        foreach ($this->snapshot->ofCampus($campus) as $habit) {
            if ($habit['teacher'] <= 0) {
                continue;
            }
            $profile = $profiles[$habit['teacher']] ?? ['subjects' => [], 'hours' => []];
            $band = SeatFillRankerDemand::band($habit['grade']) ?? 0;
            $profile['subjects'][$habit['subject']][$band] = ($profile['subjects'][$habit['subject']][$band] ?? 0) + 1;
            $hours = $profile['hours'][$habit['weekday']] ?? [$habit['start'], $habit['end']];
            $profile['hours'][$habit['weekday']] = [min($hours[0], $habit['start']), max($hours[1], $habit['end'])];
            $profiles[$habit['teacher']] = $profile;
        }
        ksort($profiles);

        return $this->profiles[$campus] = $profiles;
    }
}
