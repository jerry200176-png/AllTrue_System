<?php

namespace App\Services;

use App\Models\{ClassSession, CoursePackage, ScheduleAuditLog, Student, StudentClass};
use App\Support\{DeadlockRetry, TeachingCampus};
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** #6065. Preview and commit the same concrete dates on an existing shared count package. */
final class PackageSessionBatchService
{
    public const MAX_SLOTS = 52;

    public function __construct(
        private readonly PackagePlannedDates $dates,
        private readonly SharedPackagePlanningService $planning,
        private readonly ClassSessionMaterializationService $materializer,
    ) {}

    public function evaluate(int $id, array $slots, int $actor, ?array $campuses, ?string $digest = null): array
    {
        $package = CoursePackage::findOrFail($id);
        $this->authorize($package, $campuses);
        $members = StudentClass::where('PackageID', $id)->orderBy('ID')->get()->keyBy('ID');
        if ($digest === null) {
            $owner = Student::whereKey($package->student_id)->value('CampusID');
            abort_unless((int) $owner === (int) $package->campus_id, 403);

            return $this->plan($package, $members, $slots, $actor, null);
        }

        // Discover keys outside the transaction. No consistent read before locking all writers' keys.
        return DB::transaction(function () use ($package, $members, $slots, $actor, $campuses, $digest) {
            DB::table('User')->whereIn('id', $members->pluck('TeacherID')->unique())->orderBy('id')->lockForUpdate()->get(['id']);
            $rooms = $members->pluck('room_id')->filter()->unique();
            if ($rooms->isNotEmpty()) DB::table('rooms')->whereIn('id', $rooms)->orderBy('id')->lockForUpdate()->get(['id']);
            $owner = Student::whereKey($package->student_id)->lockForUpdate()->value('CampusID');
            $locked = StudentClass::where('PackageID', $package->id)->orderBy('ID')->lockForUpdate()->get()->keyBy('ID');
            $current = CoursePackage::whereKey($package->id)->lockForUpdate()->firstOrFail();
            $this->authorize($current, $campuses);
            abort_unless((int) $owner === (int) $current->campus_id && (int) $package->student_id === (int) $current->student_id, 403);
            $keys = fn ($rows) => $rows->map(fn ($row) => [(int) $row->TeacherID, (int) $row->room_id])->all();
            abort_if($keys($locked) !== $keys($members), 409, '方案已更新，請重新核對。');

            return $this->plan($current, $locked, $slots, $actor, $digest);
        }, DeadlockRetry::ATTEMPTS);
    }

    private function authorize(CoursePackage $package, ?array $campuses): void
    {
        $campus = (int) $package->campus_id;
        abort_if($campus <= 0 || ($campuses !== null && !in_array($campus, $campuses, true)), 403);
        abort_if($package->billing_mode !== CoursePackage::BILLING_MODE_SESSION || $package->stop || !$package->enabled,
            422, '請選擇使用中的多科堂數方案。');
    }

    private function plan(CoursePackage $package, Collection $members, array $slots, int $actor, ?string $digest): array
    {
        $write = $digest !== null;
        $active = $members->reject(fn ($m) => (bool) $m->Stop);
        abort_if($active->count() < 2 || $members->contains(fn ($m) => (int) $m->StudentID !== (int) $package->student_id),
            422, '方案成員已變動，請重新選擇。');
        $courses = $active->toBase()->only(array_column($slots, 'student_class_id'));
        $meta = [];
        foreach ($courses as $course) {
            abort_if($course->scheduling_policy !== ManualSessionBookingService::POLICY
                || $course->ScheduleMode !== 'count' || (int) $course->SessionCount <= 0, 422, '只能選擇逐堂排課的科目。');
            $campus = (int) ($course->teaching_campus_id ?: $package->campus_id);
            $refusal = TeachingCampus::teacherRefusal((int) $course->TeacherID, $campus);
            $refusal ??= TeachingCampus::roomRefusal((int) $course->room_id, $campus);
            if ($refusal) abort(422, $refusal);
            $meta[(int) $course->ID] = [
                'teacher_id' => (int) $course->TeacherID, 'room_id' => $course->room_id, 'branch_id' => $campus,
                'class_type' => $course->ClassType, 'exclude_course_id' => (int) $course->ID,
                'exclude_student_id' => (int) $course->StudentID, 'subject' => (int) $course->SubjectID,
            ];
        }
        foreach ($slots as $slot) abort_unless(isset($meta[$slot['student_class_id']]), 422, '請選擇同一方案內使用中的科目。');

        $history = ClassSession::whereIn('StudentClassID', $members->keys())->whereIn('SessionDate', array_column($slots, 'date'))
            ->orderBy('id')->when($write, fn ($q) => $q->lockForUpdate())->toBase()
            ->get(['id', 'StudentClassID', 'SessionDate', 'StartTime', 'EndTime', 'Status']);
        $usage = $this->planning->summarize($package);
        $available = max(0, $usage['remaining_sessions'] - $usage['future_planned_sessions']);
        if ($write && $this->replayed($history, $slots, $digest, $actor)) {
            return ['can_book' => true, 'created_count' => 0, 'replayed' => true, 'available_sessions' => $available];
        }

        $group = in_array($package->class_type, SharedPackagePlanningService::GROUP_CLASS_TYPES, true);
        // The guard caches each teacher's campuses. Never reuse a preview's cache on commit or transaction retry.
        $guard = app(ScheduleGuardService::class);
        $conflicts = $planned = $byDate = $cost = [];
        foreach ($slots as $index => $slot) {
            $date = $slot['date'];
            $start = $slot['start_time'];
            $courseId = $slot['student_class_id'];
            $course = $courses->get($courseId);
            $issue = ['index' => $index, 'date' => $date, 'start_time' => $start];
            $duration = $course->resolveSessionDurationForWeekday(Carbon::parse($date)->dayOfWeekIso);
            try {
                [$row] = $this->dates->slots($course, (int) $course->SubjectID, [$slot], substr((string) $course->StartDate, 0, 10),
                    $start, max(30, min(480, $duration ?: 120)));
            } catch (HttpResponseException $e) {
                $response = $e->getResponse();
                $conflicts[] = $issue + ['code' => $response->getStatusCode() === 409 ? 'student_conflict' : 'invalid_slot',
                    'message' => $response->getData(true)['message']];
                continue;
            }
            $end = substr($row['EndTime'], 0, 5);
            $campus = $meta[$courseId]['branch_id'];
            foreach ($byDate[$date] ?? [] as $prior) {
                if ($prior['end'] <= $start || $end <= $prior['start']) continue;
                if ($group && $prior['start'] === $start && $prior['end'] === $end
                    && $prior['courseId'] !== $courseId && $prior['campus'] === $campus) continue;
                $conflicts[] = $issue + ['code' => 'draft_overlap', 'message' => '與草稿中另一堂課重疊。'];
                continue 2;
            }
            $byDate[$date][] = compact('start', 'end', 'courseId', 'campus');
            $key = $group ? $date.'|'.$start : $index;
            $cost[$key] = true;
            if (count($cost) > $available) {
                $conflicts[] = $issue + ['code' => 'package_full', 'message' => '超出方案可排堂數，請減少堂次。'];
                continue;
            }
            $busy = $guard->validateOccurrences($meta[$courseId], [
                ['date' => $date, 'start_time' => $start, 'end_time' => $end],
            ], true, $write);
            if ($busy !== []) {
                $crossCampus = in_array('cross_campus', array_column($busy, 'type'), true);
                $conflicts[] = $issue + ($crossCampus
                    ? ['code' => 'cross_campus', 'message' => '老師同時在其他分校上課。']
                    : ['code' => 'schedule_conflict', 'message' => '老師或教室在這個時段已有安排。']);
                continue;
            }
            $planned[] = $row;
        }
        if ($conflicts !== []) {
            return ['can_book' => false, 'conflicts' => $conflicts, 'available_sessions' => $available, 'message' => $conflicts[0]['message']];
        }

        $fingerprint = hash('sha256', json_encode([$actor, $package->id, $package->campus_id, $package->class_type, $meta, $slots,
            array_column($planned, 'EndTime'), $usage['remaining_sessions'], $usage['future_planned_sessions'], $history], JSON_THROW_ON_ERROR));
        $result = ['can_book' => true, 'available_sessions' => $available - count($cost), 'conflicts' => []];
        if (!$write) return $result + ['preview_digest' => $fingerprint, 'slot_count' => count($cost),
            'end_times' => array_map(fn ($s) => substr($s['EndTime'], 0, 5), $planned)];
        abort_unless(hash_equals($fingerprint, $digest), 409, '方案或日期已變動，請重新核對。');

        foreach ($planned as $row) {
            $saved = $this->materializer->upsertSlot($row + ['_revive_cancelled' => true, '_manual_batch_digest' => $digest]);
            abort_unless($saved['created'], 409, '該時段已有紀錄，請重新核對。');
        }

        return $result + ['created_count' => count($planned), 'replayed' => false];
    }

    /** A retry is only a receipt while every originally booked slot still exists unchanged. */
    private function replayed(Collection $history, array $slots, string $digest, int $actor): bool
    {
        $active = $history->where('Status', 'scheduled');
        if ($active->count() < count($slots)) return false;
        $saved = ScheduleAuditLog::whereIn('session_id', $active->pluck('id'))->where('action_type', 'create')
            ->where('operator_id', $actor)->where('new_data->batch_digest', $digest)->pluck('session_id');
        if ($saved->count() !== count($slots)) return false;
        $keys = $active->whereIn('id', $saved)->map(fn ($s) => $s->StudentClassID.'|'.substr($s->SessionDate, 0, 10).'|'.substr($s->StartTime, 0, 5));
        $requested = collect($slots)->map(fn ($s) => implode('|', $s));

        return $keys->sort()->values()->all() === $requested->sort()->values()->all();
    }
}
