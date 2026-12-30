<?php

namespace App\Services;

use App\Models\CoursePackage;
use App\Models\Student;
use App\Models\StudentClass;
use App\Support\DeadlockRetry;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** One receipt per shared pool change. Entitlement and usage remain with the original package and ledger. */
final class CoursePackageSessionHistory
{
    public function __construct(private SharedPackagePlanningService $planning)
    {
    }

    public function history(Request $request, int $id): JsonResponse
    {
        $input = $request->validate([
            'changes_for_member' => 'required|integer|min:1',
            'preview_action' => 'required_with:quantity|in:renew,set',
            'quantity' => 'required_with:preview_action|integer|between:1,999',
        ]);

        return DB::transaction(function () use ($request, $id, $input) {
            $memberId = (int) $input['changes_for_member'];
            $pkg = $this->package($request, $id, false);
            $editable = $this->editable($pkg, $memberId, false);
            $plan = $this->planning->summarize($pkg);
            $history = $this->scoped($pkg)->latest('id');
            $state = [
                'package_id' => $id, 'member_id' => $memberId, 'campus_id' => (int) $pkg->campus_id,
                'student_id' => (int) $pkg->student_id,
                'total_sessions' => (int) $pkg->total_sessions, 'used_sessions' => (int) $plan['actual_consumed'],
                'remaining_sessions' => (int) $plan['remaining_sessions'], 'editable' => $editable,
            ];
            if (isset($input['preview_action'])) {
                $target = self::target($input['preview_action'], (int) $input['quantity'], $state['total_sessions']);
                abort_if(!$editable || $target > 999 || $target === $state['total_sessions'] || $target < $state['used_sessions'],
                    422, '請核對本次堂數');
                $state['revision'] = (int) ($history->value('id') ?? 0);
                $state['forecast'] = [
                    'action' => $input['preview_action'], 'quantity' => (int) $input['quantity'],
                    'total' => $target, 'remaining' => $target - $state['used_sessions'],
                ];
            } else {
                $rows = $history->get();
                $state['revision'] = (int) ($rows->first()->id ?? 0);
                $state['changes'] = $rows->map(fn ($row) => $this->receipt($row))->all();
            }
            return response()->json($state)->header('Cache-Control', 'private, no-store');
        });
    }

    private static function target(string $action, int $quantity, int $before): int
    {
        return $action === 'renew' ? $before + $quantity : $quantity;
    }

    private function package(Request $request, int $id, bool $lock): CoursePackage
    {
        $pkg = ($lock ? CoursePackage::query()->lockForUpdate() : CoursePackage::query())->find($id);
        abort_unless($pkg !== null, 404, '找不到方案');
        $role = $request->attributes->get('auth_role');
        $allowed = in_array($role, ['director', 'admin'], true)
            && in_array((int) $pkg->campus_id, $request->attributes->get('auth_campus_ids', []), true);
        abort_unless($role === 'super_admin' || $allowed, 403);
        return $pkg;
    }

    private function editable(CoursePackage $pkg, ?int $memberId, bool $lock): bool
    {
        $students = Student::query()->whereKey($pkg->student_id);
        $classes = StudentClass::query()->where('PackageID', $pkg->id)->orderBy('ID');
        $student = ($lock ? $students->sharedLock() : $students)->first();
        $members = ($lock ? $classes->lockForUpdate() : $classes)->get();
        abort_unless($student && $pkg->isOwnedBy((int) $student->getKey(), $student->CampusID)
            && $members->every(fn ($row) => (int) $row->StudentID === (int) $pkg->student_id), 403);
        $member = $members->firstWhere('ID', $memberId);
        abort_if($memberId !== null && !$member, 403);
        // The ledger is summed by package. A link to another student cannot be the basis of a balance or a receipt.
        $foreign = DB::table('package_session_ledger as l')
            ->leftJoin('StudentClass as owner', 'owner.ID', '=', 'l.student_class_id')
            ->leftJoin('ClassSession as cs', 'cs.id', '=', 'l.class_session_id')
            ->leftJoin('StudentClass as current_course', 'current_course.ID', '=', 'cs.StudentClassID')
            ->where('l.package_id', $pkg->id)
            ->where(fn (Builder $q) => $q->where('owner.StudentID', '<>', $pkg->student_id)
                ->orWhere('current_course.StudentID', '<>', $pkg->student_id));
        abort_if(($lock ? $foreign->sharedLock() : $foreign)->first(['l.id']) !== null, 409, '方案扣堂歸屬不一致，請先核對');

        // applyUpdate synchronizes the counters of every member, including stopped courses.
        return !$pkg->stop && $pkg->enabled && (string) $pkg->billing_mode === 'count'
            && $members->every(fn ($row) => ($row->ScheduleMode ?? 'count') === 'count')
            && ($memberId === null || empty($member->Stop));
    }

    private function scoped(CoursePackage $pkg): Builder
    {
        return DB::table('course_package_session_changes')->where('package_id', $pkg->id)
            ->where('student_id', $pkg->student_id)->where('campus_id', $pkg->campus_id);
    }

    /** @param callable(CoursePackage,array<string,mixed>):JsonResponse $apply */
    public function update(Request $request, int $id, callable $apply): JsonResponse
    {
        $tracked = $request->has('session_change');
        $data = $request->validate([
            'name' => 'nullable|string|max:128', 'paid' => 'nullable|boolean', 'paid_at' => 'nullable|date',
            'stop' => 'nullable|boolean', 'closed_reason' => 'nullable|string|max:32',
            'settlement_day' => 'nullable|integer|min:1|max:31', 'rate' => 'nullable|numeric|min:0',
            'total_sessions' => ($tracked ? 'required' : 'nullable').'|integer|min:1|max:999',
        ] + ($tracked ? [
            'session_change' => 'required|array:action,member_id,request_id,expected_total,expected_used,student_id,campus_id,revision,quantity',
            'session_change.action' => 'required|in:renew,set',
            'session_change.member_id' => 'required|integer|min:1',
            'session_change.request_id' => 'required|uuid',
            'session_change.expected_total' => 'required|integer|between:1,999',
            'session_change.expected_used' => 'required|integer|min:0',
            'session_change.student_id' => 'required|integer|min:1',
            'session_change.campus_id' => 'required|integer|min:1',
            'session_change.revision' => 'required|integer|min:0',
            'session_change.quantity' => 'required|integer|between:1,999',
        ] : []));
        $change = $data['session_change'] ?? null;
        if ($change) {
            $target = self::target($change['action'], (int) $change['quantity'], (int) $change['expected_total']);
            abort_if(count($request->all()) !== 2 || (int) $data['total_sessions'] !== $target, 422, '請單獨核對本次堂數');
        }
        $actor = (int) ($request->attributes->get('auth_user')->id ?? 0);

        return DB::transaction(function () use ($request, $id, $apply, $data, $change, $actor) {
            // Lock before the first snapshot read, as in PackageDeductionService::lockPackage.
            $pkg = $this->package($request, $id, true);
            $before = (int) $pkg->total_sessions;
            $after = (int) ($data['total_sessions'] ?? $before);
            if (!$change && $after === $before) {
                return $apply($pkg, $data);
            }
            $member = $change ? (int) $change['member_id'] : null;
            $editable = $this->editable($pkg, $member, true);
            $last = $this->scoped($pkg)->latest('id')->first();
            $revision = (int) ($last->id ?? 0);
            $key = $change ? strtolower($change['request_id']) : null;
            if ($change) {
                abort_unless($actor > 0 && $pkg->isOwnedBy((int) $change['student_id'], (int) $change['campus_id']), 403);
                $prior = DB::table('course_package_session_changes')->where('package_id', $id)->where('request_id', $key)->first();
                if ($prior) {
                    abort_unless((int) $prior->actor_id === $actor && (int) $prior->member_id === $member
                        && (int) $prior->campus_id === (int) $pkg->campus_id && (int) $prior->student_id === (int) $pkg->student_id
                        && (int) $prior->used_before === (int) $change['expected_used']
                        && $prior->kind === $change['action'] && (int) $prior->previous_revision === (int) $change['revision']
                        && (int) $prior->total_before === (int) $change['expected_total'] && (int) $prior->total_after === $after,
                        409, '這次操作已用於其他變更，請重新核對');
                    return response()->json(['replayed' => true, 'change' => $this->receipt($prior)]);
                }
                abort_if(!$editable || $revision !== (int) $change['revision'] || $before !== (int) $change['expected_total'],
                    409, '方案已異動，請重新核對');
                abort_if($before === $after, 422, '總堂數未變更');
            } else {
                if (!$editable) {
                    $reason = $pkg->billing_mode === CoursePackage::BILLING_MODE_MONTHLY
                        ? app(PackageTotalSessionsService::class)->refusal($pkg, $after)
                        : '請先核對方案狀態及所有科目的計費方式，再調整總堂數';
                    return response()->json(['message' => $reason], 422);
                }
                // An older form has no revision. It cannot overwrite a newer, itemised renewal.
                abort_if($last && $last->request_id !== null, 409, '已有分期紀錄，請重新開啟續課畫面');
            }
            $plan = $this->planning->summarize($pkg);
            abort_if($change && (int) $change['expected_used'] !== (int) $plan['actual_consumed'], 409, '已用堂數已異動，請重新核對');
            if ($after < (int) $plan['actual_consumed']) {
                $reason = app(PackageTotalSessionsService::class)->refusal($pkg, $after);
                return response()->json(['message' => $reason ?? '新總堂數不可小於已使用堂數'], 422);
            }
            $response = $apply($pkg, $data);
            if (!$response->isSuccessful()) {
                return $response;
            }
            $body = $response->getData(true);
            $entry = $this->record($pkg, [
                'actor_id' => $actor, 'member_id' => $member, 'request_id' => $key,
                'kind' => $change['action'] ?? 'adjust', 'previous_revision' => $revision,
                'total_before' => $before, 'total_after' => $after, 'used_before' => $plan['actual_consumed'],
                'remaining_before' => $plan['remaining_sessions'], 'remaining_after' => $body['planning']['remaining_sessions'],
            ]);
            return $response->setData($body + ['replayed' => false, 'change' => $this->receipt($entry)]);
        }, DeadlockRetry::ATTEMPTS);
    }

    /** The managed cut holds the package lock, recounts the balance and verifies the ledger did not change. */
    public function recordManagedCut(CoursePackage $pkg, int $before, string $correlationId): void
    {
        $after = (int) $pkg->total_sessions;
        $plan = $this->planning->summarize($pkg);
        // The executor is a machine. Link the approval audit without attributing the edit to a staff member.
        $this->record($pkg, [
            'actor_id' => 0, 'member_id' => null, 'request_id' => $correlationId, 'kind' => 'adjust',
            'previous_revision' => (int) $this->scoped($pkg)->latest('id')->lockForUpdate()->value('id'),
            'total_before' => $before, 'total_after' => $after, 'used_before' => $plan['actual_consumed'],
            'remaining_before' => $plan['remaining_sessions'] + ($before - $after),
            'remaining_after' => $plan['remaining_sessions'],
        ]);
    }

    /** @param array<string,mixed> $entry */
    private function record(CoursePackage $pkg, array $entry): object
    {
        $entry += [
            'package_id' => $pkg->id, 'student_id' => $pkg->student_id, 'campus_id' => $pkg->campus_id,
            'recorded_at' => now('Asia/Taipei')->toDateTimeString(),
        ];
        $entry['id'] = DB::table('course_package_session_changes')->insertGetId($entry);
        return (object) $entry;
    }

    /** @return array<string, int|string> */
    private function receipt(object $row): array
    {
        return [
            'revision' => (int) $row->id, 'kind' => $row->kind, 'date' => substr($row->recorded_at, 0, 10),
            'amount' => (int) $row->total_after - (int) $row->total_before,
            'total_before' => (int) $row->total_before, 'total_after' => (int) $row->total_after,
            'remaining_before' => (int) $row->remaining_before, 'remaining_after' => (int) $row->remaining_after,
        ];
    }
}
