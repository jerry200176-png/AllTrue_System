<?php

namespace App\Http\Controllers;

use App\Exceptions\RescheduleSessionException;
use App\Helpers\FeatureFlag;
use App\Models\ClassSession;
use App\Models\SchedulingNote;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\RescheduleChainPlanner;
use App\Support\LearningRecordMutableOwnership;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** #6468 phase 1: propose which other lesson to move, apply it on the director's confirm, remember a "no". */
class RescheduleChainController extends Controller
{
    private const WANTED = [
        'student_class_id' => 'required|integer', 'old_date' => 'required|date_format:Y-m-d', 'old_start_time' => 'required|date_format:H:i',
        'new_date' => 'required|date_format:Y-m-d|after_or_equal:today', 'start_time' => 'required|date_format:H:i',
        'end_time' => 'required|date_format:H:i|after:start_time', 'subject' => 'nullable|string|max:32',
    ];

    public function __construct(private RescheduleChainPlanner $planner)
    {
    }

    /** Is the pilot on here? The screen asks before it offers the button. */
    public function show(Request $request): JsonResponse
    {
        $campusId = (int) $request->query('branch_id');
        $enabled = $this->mayUse($request, $campusId);

        return response()->json([
            'enabled' => $enabled,
            'notes_count' => $enabled ? $this->activeNotesQuery($campusId)->count() : 0,
        ]);
    }

    /** #6468 phase 1: visible, editable list of all active scheduling notes for a pilot campus (no hidden memory). */
    public function indexNotes(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => 'required|integer|min:1',
            'student_id' => 'nullable|integer|min:1',
        ]);
        $campusId = (int) $data['branch_id'];
        if (!$this->mayUse($request, $campusId)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $query = $this->activeNotesQuery($campusId);
        if (!empty($data['student_id'])) {
            $query->where('scheduling_notes.student_id', (int) $data['student_id']);
        }
        $presented = $this->planner->presentNotes($query->orderBy('scheduling_notes.id')->get());
        usort($presented, static fn (array $a, array $b): int => [$a['student_name'], $a['id']] <=> [$b['student_name'], $b['id']]);

        return response()->json(['data' => $presented]);
    }

    public function plan(Request $request): JsonResponse
    {
        $wanted = $request->validate(self::WANTED);
        if ($refusal = $this->refuseCourse($request, (int) $wanted['student_class_id'], $wanted)) {
            return $refusal;
        }
        try {
            $result = $this->planner->plan($wanted, $this->campusIds($request), $this->userId($request));
        } catch (RescheduleSessionException $e) {
            return $this->failed($e);
        }
        $this->record($request, 'schedule.chain.plan', $result['options'] ? 'proposed' : ($result['fits'] ? 'fits' : 'none'), count($result['options']));

        return response()->json($result);
    }

    public function apply(Request $request): JsonResponse
    {
        $data = $request->validate(self::WANTED + [
            'moves' => 'required|array|size:1', 'moves.*.session_id' => 'required|integer',
            'moves.*.from.date' => 'required|date_format:Y-m-d', 'moves.*.from.start' => 'required|date_format:H:i', 'moves.*.from.end' => 'required|date_format:H:i',
            'moves.*.to.date' => 'required|date_format:Y-m-d|after_or_equal:today', 'moves.*.to.start' => 'required|date_format:H:i',
        ]);
        $wanted = array_diff_key($data, ['moves' => 1]);
        if ($refusal = $this->refuseCourse($request, (int) $wanted['student_class_id'], $wanted)) {
            return $refusal;
        }
        $moves = [];
        foreach ($data['moves'] as $move) {
            $session = ClassSession::query()->find((int) $move['session_id']);
            if (!$session || ($refusal = $this->refuseCourse($request, (int) $session->StudentClassID))) {
                return $refusal ?? response()->json(['message' => '找不到這堂課，請重新試排。', 'code' => 'plan_stale'], 409);
            }
            // The lesson length is the server's; a lesson that moved or changed length since the plan was shown makes the plan void.
            $now = [substr((string) $session->SessionDate, 0, 10), substr((string) $session->StartTime, 0, 5), substr((string) $session->EndTime, 0, 5)];
            if ($now !== [$move['from']['date'], $move['from']['start'], $move['from']['end']]) {
                return response()->json(['message' => '課表剛剛有變動，請重新試排。', 'code' => 'plan_stale'], 409);
            }
            $length = \Carbon\Carbon::parse((string) $session->StartTime)->diffInMinutes(\Carbon\Carbon::parse((string) $session->EndTime));
            $moves[] = ['session' => $session, 'date' => $move['to']['date'], 'start' => $move['to']['start'],
                'end' => \Carbon\Carbon::parse($move['to']['start'])->addMinutes((int) $length)->format('H:i')];
        }
        try {
            $this->planner->apply($moves, $wanted, $this->userId($request));
        } catch (RescheduleSessionException $e) {
            return $this->failed($e);
        }
        $this->record($request, 'schedule.chain.apply', 'applied', 1);

        return response()->json(['committed' => true]);
    }

    public function storeNote(Request $request): JsonResponse
    {
        $data = $request->validate([
            'student_id' => 'required|integer', 'kind' => 'required|in:fixed,unavailable',
            'weekday' => 'required_if:kind,unavailable|nullable|integer|between:1,7',
            'start_time' => 'nullable|date_format:H:i|required_with:end_time', 'end_time' => 'nullable|date_format:H:i|after:start_time|required_with:start_time',
        ]);
        $campusId = (int) Student::query()->whereKey((int) $data['student_id'])->value('CampusID');
        if (!$this->mayUse($request, $campusId)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $fact = ['student_id' => (int) $data['student_id'], 'kind' => $data['kind']]
            + ($data['kind'] === 'fixed' ? ['weekday' => null, 'start_time' => null, 'end_time' => null]
                : ['weekday' => (int) $data['weekday'], 'start_time' => $data['start_time'] ?? null, 'end_time' => $data['end_time'] ?? null]);
        $note = SchedulingNote::query()->whereNull('removed_at')->firstOrCreate($fact, ['campus_id' => $campusId, 'created_by' => $this->userId($request)]);
        $this->record($request, 'schedule.chain.note', $data['kind'], 1);

        return response()->json($this->planner->presentNotes(collect([$note]))[0], 201);
    }

    public function destroyNote(Request $request, int $id): JsonResponse
    {
        $note = SchedulingNote::query()->whereNull('removed_at')->find($id);
        if (!$note || !$this->mayUse($request, (int) Student::query()->whereKey($note->student_id)->value('CampusID'))) {
            return response()->json(['message' => '找不到這則筆記'], 404);
        }
        $note->update(['removed_at' => now(), 'removed_by' => $this->userId($request)]);

        return response()->json(['removed' => true]);
    }

    /** Same boundary as learning-records/reschedule-session: the student's campus, and never a lesson whose record a teacher wrote. */
    private function refuseCourse(Request $request, int $courseId, ?array $wanted = null): ?JsonResponse
    {
        $course = StudentClass::query()->find($courseId);
        if (!$course) {
            return response()->json(['message' => '找不到課程'], 404);
        }
        if (!$this->mayUse($request, (int) Student::query()->whereKey((int) $course->StudentID)->value('CampusID'))) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return $wanted && LearningRecordMutableOwnership::protectedRecordForSlot($courseId, $wanted['old_date'], $wanted['old_start_time'])
            ? response()->json(['message' => '這堂課老師已寫評量，請用一般調課處理。', 'code' => 'session_protected'], 409) : null;
    }

    /** @return Builder<SchedulingNote> */
    private function activeNotesQuery(int $campusId): Builder
    {
        $studentTable = (new Student())->getTable();

        // Scope by the student's current campus (matching RescheduleChainPlanner & destroyNote) so notes created
        // before a student transferred campuses remain visible and deletable at their current campus with no hidden memory.
        return SchedulingNote::query()
            ->select('scheduling_notes.*')
            ->join($studentTable, "{$studentTable}.id", '=', 'scheduling_notes.student_id')
            ->whereNull('scheduling_notes.removed_at')
            ->where("{$studentTable}.CampusID", $campusId);
    }

    private function mayUse(Request $request, int $campusId): bool
    {
        $campusIds = $this->campusIds($request);

        return $campusId > 0 && ($campusIds === null || in_array($campusId, $campusIds, true)) && FeatureFlag::enabled(RescheduleChainPlanner::FLAG, $campusId);
    }

    /** @return list<int>|null null = super_admin, every campus */
    private function campusIds(Request $request): ?array
    {
        return $request->attributes->get('auth_role') === 'super_admin' ? null
            : array_values(array_map('intval', (array) $request->attributes->get('auth_campus_ids', [])));
    }

    private function userId(Request $request): int
    {
        return (int) ($request->attributes->get('auth_user')->id ?? 0);
    }

    private function failed(RescheduleSessionException $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), 'code' => $e->errorCode()] + $e->context(), $e->httpStatus());
    }

    /** Counts only (how many plans were shown, applied, refused): the phase-1 exit test. */
    private function record(Request $request, string $event, string $reason, int $rows): void
    {
        SecurityAuditEvent::append($event, 'success', [
            'actor_type' => 'user', 'actor_id' => $this->userId($request), 'correlation_id' => $request->attributes->get('request_id'),
        ], ['reason_code' => $reason, 'row_count' => $rows]);
    }
}
