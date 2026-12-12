<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Http\Request;

/** Director home has no reason to materialize a lesson, an evaluation or a charge (#5177). */
final class DirectorTodaySessions
{
    public function __construct(
        private ClassSessionIndexReadService $index,
        private TodayClassSessionPreviews $previews,
    ) {
    }

    /** @param list<int> $campuses
     *  @return list<array<string,mixed>>
     */
    public function read(int $branch, Carbon $today, string $role, array $campuses): array
    {
        $date = $today->toDateString();
        // Do not forward course-detail filters: they would include the billing campus.
        $scope = Request::create('/', 'GET', [
            'branch_id' => $branch, 'start' => $date, 'end' => $date,
            // Even hidden cancellation placeholders occupy their slot. None are returned.
            'include_internal_placeholder' => true,
        ]);
        $scope->attributes->set('auth_role', $role);
        $scope->attributes->set('auth_campus_ids', $campuses);
        $rows = $this->index->buildQuery($scope)->orderBy('cs.id')->limit(15001)->get();
        abort_if($rows->count() > 15000, 413, 'Today exceeds the session read limit');

        $result = $occupied = [];
        foreach ($rows as $row) {
            $item = $this->index->transformRow($row, $role === 'super_admin' ? [] : $campuses);
            $course = $item->student_class_id;
            $occupied[SubstituteScheduleService::occurrenceKey($course, $date, $item->start_time)] = true;
            $status = strtolower($item->status);
            if (in_array($status, ['cancelled', 'voided'], true)) {
                continue;
            }
            $result[] = [
                'id' => $item->id, 'student_class_id' => $course,
                'student_name' => $item->student_name, 'teacher_name' => $item->teacher_name,
                'subject_name' => $item->subject_name, 'start_time' => $item->start_time,
                'end_time' => $item->end_time, 'status' => $status,
            ];
        }

        $result = array_merge($result, $this->previews->read([$branch], $today, $occupied));
        usort($result, fn ($a, $b) => [$a['start_time'], $a['student_class_id']] <=> [$b['start_time'], $b['student_class_id']]);
        return $result;
    }
}
