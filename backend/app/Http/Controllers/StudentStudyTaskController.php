<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ScopesLearningPlanAccess;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentLearningPlan;
use App\Models\StudentPlanUnit;
use App\Models\StudentStudyTask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * 學生讀書任務 API (#5269 step 1). Campus-scoped via ScopesLearningPlanAccess, same rules as the learning plans:
 * reads: director, super_admin, a teacher who can see one of the student's courses;
 * writes: director, super_admin, a teacher who owns one of the student's courses. Unauthorised callers get 403
 * before any validation. The parent portal read endpoint is a later step.
 */
class StudentStudyTaskController extends Controller
{
    use ScopesLearningPlanAccess;

    private const DATE = ['date_format:Y-m-d'];

    private const MAX_ROWS = 500;

    /** Tasks of one student, oldest due date first; optional from/to (due date, inclusive). */
    public function index(Request $request, Student $student): JsonResponse
    {
        if (!$this->studentReadable($request, $student)) {
            return $this->forbidden();
        }
        $data = $request->validate(['from' => ['sometimes', ...self::DATE], 'to' => ['sometimes', ...self::DATE, 'after_or_equal:from']]);
        $q = StudentStudyTask::query()->where('campus_id', $student->CampusID)->where('student_id', $student->id);
        if (isset($data['from'])) {
            $q->where('due_date', '>=', $data['from']);
        }
        if (isset($data['to'])) {
            $q->where('due_date', '<=', $data['to']);
        }

        $tasks = $q->orderBy('due_date')->orderBy('id')->limit(self::MAX_ROWS + 1)->get();

        return response()->json([
            'data' => $tasks->take(self::MAX_ROWS)->all(),
            'has_more' => $tasks->count() > self::MAX_ROWS,
        ]);
    }

    public function store(Request $request, Student $student): JsonResponse
    {
        if (!$this->studentWritable($request, $student)) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'title' => ['required', 'string', 'min:1', 'max:120'], 'kind' => ['sometimes', Rule::in(StudentStudyTask::KINDS)],
            'due_date' => ['required', ...self::DATE], 'minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'note' => ['nullable', 'string', 'max:255'], 'plan_unit_id' => ['nullable', 'integer', 'min:1'],
        ]);
        return $this->withCurrentUnit($request, $student, $data['plan_unit_id'] ?? null, null,
            function () use ($request, $student, $data) {
                $task = StudentStudyTask::create([
                    'campus_id' => (int) $student->CampusID, 'student_id' => $student->id, 'plan_unit_id' => $data['plan_unit_id'] ?? null,
                    'title' => trim($data['title']), 'kind' => $data['kind'] ?? 'other', 'due_date' => $data['due_date'],
                    'minutes' => $data['minutes'] ?? null, 'note' => $this->cleanNote($data['note'] ?? null),
                    'created_by' => $request->attributes->get('auth_user')?->id,
                ]);

                return response()->json(['data' => $task->fresh()], 201);
            });
    }

    /** Edit, move to another day, or tick / untick (`done`). */
    public function update(Request $request, StudentStudyTask $task): JsonResponse
    {
        $student = $this->writableStudent($request, $task);
        $data = $request->validate([
            'title' => ['sometimes', 'string', 'min:1', 'max:120'], 'kind' => ['sometimes', Rule::in(StudentStudyTask::KINDS)],
            'due_date' => ['sometimes', ...self::DATE], 'minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1440'],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'], 'plan_unit_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'done' => ['sometimes', 'boolean'],
        ]);
        $changes = array_intersect_key($data, ['kind' => 1, 'due_date' => 1, 'minutes' => 1, 'plan_unit_id' => 1]);
        if (isset($data['title'])) {
            $changes['title'] = trim($data['title']);
        }
        if (array_key_exists('note', $data)) {
            $changes['note'] = $this->cleanNote($data['note']);
        }
        if (isset($data['done'])) {
            $changes += !$data['done'] ? ['done_at' => null, 'done_by' => null]
                : ($task->done_at === null ? ['done_at' => now(), 'done_by' => $request->attributes->get('auth_user')?->id] : []);
        }
        return $this->withCurrentUnit($request, $student, $data['plan_unit_id'] ?? null, $task,
            function () use ($task, $changes) {
                $task->update($changes);

                return response()->json(['data' => $task->fresh()]);
            });
    }

    public function destroy(Request $request, StudentStudyTask $task): JsonResponse
    {
        $this->writableStudent($request, $task);
        $task->delete();

        return response()->json(['message' => 'ok']);
    }

    /** The task's student when the caller may write for them, else 403 (404 if the student is gone). */
    private function writableStudent(Request $request, StudentStudyTask $task): Student
    {
        $student = Student::query()->where('id', $task->student_id)->where('CampusID', $task->campus_id)->first();
        abort_if($student === null, 404);
        abort_unless($this->studentWritable($request, $student), 403, 'Forbidden');

        return $student;
    }

    /** Only new links require a current, visible plan. An archived task can keep its existing unit. */
    private function withCurrentUnit(Request $request, Student $student, ?int $unitId, ?StudentStudyTask $task, \Closure $write): JsonResponse
    {
        if ($unitId === null) {
            return $write();
        }

        return DB::transaction(function () use ($request, $student, $unitId, $task, $write) {
            $current = Student::whereKey($student->id)->where('CampusID', $student->CampusID)->sharedLock()->first();
            if (!$current || !$this->studentWritable($request, $current)) {
                return $this->forbidden();
            }
            // Same order as plan edits: course, then plan, then unit. Recheck the link under lock.
            $scope = StudentLearningPlan::where('student_id', $student->id)->where('campus_id', $student->CampusID)
                ->whereIn('id', StudentPlanUnit::whereKey($unitId)->select('plan_id'));
            $courseId = (clone $scope)->value('student_class_id');
            $retained = $task && (int) $task->plan_unit_id === $unitId;
            $teacher = $this->teacherId($request);
            $visible = $retained || ($courseId && StudentClass::whereKey($courseId)->where('StudentID', $student->id)
                ->when($teacher !== null, fn ($q) => $q->visibleToTeacher($teacher))->sharedLock()->exists());
            $plan = $visible ? $scope->where('student_class_id', $courseId)->sharedLock()->first() : null;
            if ($plan && ($retained || $plan->status === 'active')
                && StudentPlanUnit::whereKey($unitId)->where('plan_id', $plan->id)->sharedLock()->exists()) {
                if ($task && !StudentStudyTask::whereKey($task->id)->where('student_id', $student->id)
                    ->where('campus_id', $student->CampusID)->where('plan_unit_id', $task->plan_unit_id)->lockForUpdate()->exists()) {
                    return response()->json(['message' => '這筆任務已變更，請重新載入後再修改。'], 409);
                }
                return $write();
            }

            return response()->json(['message' => '無法核對這位學生使用中的單元，請重新載入讀書計畫。'], 422);
        });
    }

    private function cleanNote(?string $note): ?string
    {
        $value = trim((string) $note);

        return $value === '' ? null : $value;
    }
}
