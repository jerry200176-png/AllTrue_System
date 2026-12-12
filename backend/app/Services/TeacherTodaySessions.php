<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Http\Request;

/** The home page and sidebar only need the teacher's pending tasks, across all teaching campuses. */
final class TeacherTodaySessions
{
    public function __construct(
        private ClassSessionIndexReadService $index,
        private TodayClassSessionPreviews $previews,
    ) {
    }

    /** @param list<int> $campuses
     *  @return array{data: list<array<string, mixed>>, projected_count: int}
     */
    public function read(int $teacherId, array $campuses, Carbon $today): array
    {
        $date = $today->toDateString();
        // Do not forward caller filters, including branch and course detail (billing campus).
        $scope = Request::create('/', 'GET', ['start' => $date, 'end' => $date]);
        $scope->attributes->set('auth_role', 'teacher');
        $scope->attributes->set('auth_teacher_id', $teacherId);
        $scope->attributes->set('auth_campus_ids', $campuses);
        $rows = $this->index->buildQuery($scope)
            ->orderBy('cs.StartTime')->orderBy('cs.id')->limit(15001)->get();
        abort_if($rows->count() > 15000, 413, 'Today exceeds the session read limit');

        $pending = $occupied = [];
        foreach ($rows as $row) {
            $item = $this->index->transformRow($row, $campuses);
            $occupied[SubstituteScheduleService::occurrenceKey($item->student_class_id, $date, $item->start_time)] = true;
            if (strtolower($item->status) !== 'scheduled' || (int) $item->teacher_id !== $teacherId) {
                continue;
            }
            $pending[] = [
                'id' => (int) $item->id, 'status' => 'scheduled',
                'session_date' => $date, 'start_time' => $item->start_time, 'end_time' => $item->end_time,
                'student_name' => $item->student_name, 'subject_name' => $item->subject_name,
            ];
        }

        return [
            'data' => $pending,
            'projected_count' => count($this->previews->read($campuses, $today, $occupied, $teacherId)),
        ];
    }
}
