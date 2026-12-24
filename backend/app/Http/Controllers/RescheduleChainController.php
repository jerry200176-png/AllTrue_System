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
use Illuminate\Support\Facades\DB;

/** #6468 phase 1: propose which other lesson to move, apply it on the director's confirm, remember a "no". */
class RescheduleChainController extends Controller
{
    private const WANTED = [
        'branch_id' => 'sometimes|required|integer|min:1',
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
            'usage' => $enabled ? $this->usage($campusId) : null,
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
        $presented = $query->orderBy('scheduling_notes.id')->get()
            ->map(fn (SchedulingNote $note) => $this->planner->presentNote($note, (string) $note->getAttribute('student_name')))->all();
        usort($presented, static fn (array $a, array $b): int => [$a['student_name'], $a['id']] <=> [$b['student_name'], $b['id']]);

        return response()->json(['data' => $presented]);
    }

    public function plan(Request $request): JsonResponse
    {
        // `replan`: the screen asks again after a "no" was saved or a note removed. Still the same proposal, not a new one.
        $wanted = $request->validate(self::WANTED + ['replan' => 'sometimes|boolean']);
        $replan = (bool) ($wanted['replan'] ?? false);
        $campus = $this->courseCampus($request, (int) $wanted['student_class_id'], $wanted['branch_id'] ?? null, $wanted);
        if ($campus instanceof JsonResponse) {
            return $campus;
        }
        unset($wanted['branch_id'], $wanted['replan']);
        try {
            $result = $this->planner->plan($wanted, $campus, $this->userId($request));
        } catch (RescheduleSessionException $e) {
            return $this->failed($e);
        }
        $this->record($request, $campus, 'schedule.chain.plan', $result['options'] ? ($replan ? 'replanned' : 'proposed') : ($result['fits'] ? 'fits' : 'none'), count($result['options']));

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
        $campus = $this->courseCampus($request, (int) $wanted['student_class_id'], $wanted['branch_id'] ?? null, $wanted);
        if ($campus instanceof JsonResponse) {
            return $campus;
        }
        unset($wanted['branch_id']);
        $moves = [];
        foreach ($data['moves'] as $move) {
            $session = ClassSession::query()->find((int) $move['session_id']);
            if (!$session) {
                return response()->json(['message' => '找不到這堂課，請重新試排。', 'code' => 'plan_stale'], 409);
            }
            $other = $this->courseCampus($request, (int) $session->StudentClassID, $campus);
            if ($other instanceof JsonResponse) {
                return $other;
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
            $this->planner->apply($moves, $wanted, $this->userId($request), $campus);
        } catch (RescheduleSessionException $e) {
            return $this->failed($e);
        }
        $this->record($request, $campus, 'schedule.chain.apply', 'applied', 1);

        return response()->json(['committed' => true]);
    }

    /** 「只有這次不行，不用記」: nothing to remember, but the phase-1 numbers need to know a proposal was turned down. */
    public function refuseOnce(Request $request): JsonResponse
    {
        $campusId = (int) $request->validate(['branch_id' => 'required|integer|min:1'])['branch_id'];
        if (!$this->mayUse($request, $campusId)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $this->record($request, $campusId, 'schedule.chain.refuse', 'one_off', 1);

        return response()->json(['recorded' => true]);
    }

    public function storeNote(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => 'sometimes|required|integer|min:1',
            'student_id' => 'required|integer', 'kind' => 'required|in:fixed,unavailable',
            'weekday' => 'required_if:kind,unavailable|nullable|integer|between:1,7',
            'start_time' => 'nullable|date_format:H:i|required_with:end_time', 'end_time' => 'nullable|date_format:H:i|after:start_time|required_with:start_time',
        ]);
        $fact = ['student_id' => (int) $data['student_id'], 'kind' => $data['kind']]
            + ($data['kind'] === 'fixed' ? ['weekday' => null, 'start_time' => null, 'end_time' => null]
                : ['weekday' => (int) $data['weekday'], 'start_time' => $data['start_time'] ?? null, 'end_time' => $data['end_time'] ?? null]);
        return DB::transaction(function () use ($request, $fact, $data): JsonResponse {
            $student = Student::query()->whereKey($fact['student_id'])->lockForUpdate()->first();
            if (!$student || !$this->mayUse($request, (int) $student->CampusID)
                || (isset($data['branch_id']) && (int) $data['branch_id'] !== (int) $student->CampusID)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
            $note = SchedulingNote::query()->whereNull('removed_at')->firstOrCreate($fact, [
                'campus_id' => (int) $student->CampusID, 'created_by' => $this->userId($request),
            ]);
            $this->record($request, (int) $student->CampusID, 'schedule.chain.note', $data['kind'], 1);

            return response()->json($this->planner->presentNote($note, (string) $student->name), 201);
        });
    }

    public function destroyNote(Request $request, int $id): JsonResponse
    {
        // Legacy forms may omit branch_id. A list action additionally belongs to
        // the campus shown when the list was loaded, even for a director of multiple campuses.
        $data = $request->validate(['branch_id' => 'sometimes|required|integer|min:1']);

        return DB::transaction(function () use ($request, $id, $data): JsonResponse {
            $note = SchedulingNote::query()->whereNull('removed_at')->lockForUpdate()->find($id);
            $campus = $note ? (int) Student::query()->whereKey($note->student_id)->lockForUpdate()->value('CampusID') : 0;
            if (!$note || !$this->mayUse($request, $campus)
                || (isset($data['branch_id']) && (int) $data['branch_id'] !== $campus)) {
                return response()->json(['message' => '找不到這則筆記'], 404);
            }
            $note->update(['removed_at' => now(), 'removed_by' => $this->userId($request)]);

            return response()->json(['removed' => true]);
        });
    }

    /** Same boundary as learning-records/reschedule-session: the student's campus, and never a lesson whose record a teacher wrote. */
    private function courseCampus(Request $request, int $courseId, ?int $expected, ?array $wanted = null): int|JsonResponse
    {
        $course = StudentClass::query()->find($courseId);
        if (!$course) {
            return response()->json(['message' => '找不到課程'], 404);
        }
        $campus = (int) Student::query()->whereKey((int) $course->StudentID)->value('CampusID');
        if (!$this->mayUse($request, $campus) || ($expected !== null && $campus !== $expected)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return $wanted && LearningRecordMutableOwnership::protectedRecordForSlot($courseId, $wanted['old_date'], $wanted['old_start_time'])
            ? response()->json(['message' => '這堂課老師已寫評量，請用一般調課處理。', 'code' => 'session_protected'], 409) : $campus;
    }

    /** @return Builder<SchedulingNote> */
    private function activeNotesQuery(int $campusId): Builder
    {
        // Preserve the operational Student scope. Take the displayed name and the current
        // campus from the same snapshot, including students who transferred with notes.
        $students = Student::query()->select(['id', 'name'])->where('CampusID', $campusId);

        return SchedulingNote::query()
            ->select('scheduling_notes.*', 'current_student.name as student_name')
            ->joinSub($students, 'current_student', 'current_student.id', '=', 'scheduling_notes.student_id')
            ->whereNull('scheduling_notes.removed_at');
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

    /**
     * The phase-1 exit test, per campus, last 28 days: proposals shown, applied, turned down with a note, turned down once.
     * Events written before 2026-12-24 carry no campus and are not counted.
     *
     * @return array{days: int, proposed: int, applied: int, refused_note: int, refused_once: int}
     */
    private function usage(int $campusId): array
    {
        $counts = ['days' => 28, 'proposed' => 0, 'applied' => 0, 'refused_note' => 0, 'refused_once' => 0];
        $events = DB::table('security_audit_events')->where('campus_id', $campusId)
            ->whereIn('event_type', ['schedule.chain.plan', 'schedule.chain.apply', 'schedule.chain.note', 'schedule.chain.refuse'])
            ->where('occurred_at', '>=', now()->subDays(28))->get(['event_type', 'metadata']);
        foreach ($events as $event) {
            $reason = json_decode((string) $event->metadata, true)['reason_code'] ?? null;
            $key = match ($event->event_type) {
                'schedule.chain.plan' => $reason === 'proposed' ? 'proposed' : null,
                'schedule.chain.apply' => 'applied',
                'schedule.chain.note' => 'refused_note',
                default => 'refused_once',
            };
            if ($key !== null) {
                $counts[$key]++;
            }
        }

        return $counts;
    }

    /** Counts only (how many plans were shown, applied, refused), each with its campus: the phase-1 exit test. */
    private function record(Request $request, int $campusId, string $event, string $reason, int $rows): void
    {
        SecurityAuditEvent::append($event, 'success', [
            'campus_id' => $campusId, 'actor_type' => 'user', 'actor_id' => $this->userId($request), 'correlation_id' => $request->attributes->get('request_id'),
        ], ['reason_code' => $reason, 'row_count' => $rows]);
    }
}
