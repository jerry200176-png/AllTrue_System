<?php

namespace App\Services;

use App\Models\{ClassSession, CoursePackage, ScheduleAuditLog, Student, StudentClass};
use App\Support\{DeadlockRetry, TeachingCampus};
use App\Services\Scheduling\ReleasedClassSession;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** #6065. Preview and commit the same concrete dates on an existing shared count package. */
final class PackageSessionBatchService
{
    public const MAX_SLOTS = 52;

    /** Existing group lessons can be joined without another credit. Verify exact eligibility again on booking. */
    public static function groupSlots(CoursePackage $package, Collection $active): array
    {
        if (!in_array($package->class_type, SharedPackagePlanningService::GROUP_CLASS_TYPES, true)) return [];

        return ClassSession::whereIn('StudentClassID', $active->pluck('ID'))->where('Status', 'scheduled')
            ->whereBetween('SessionDate', [today()->toDateString(), today()->addDays(730)->toDateString()])
            ->orderBy('SessionDate')->orderBy('StartTime')->orderBy('id')->toBase()->get(['id', 'StudentClassID', 'SessionDate', 'StartTime'])
            ->map(fn ($s) => ['date' => substr($s->SessionDate, 0, 10), 'start_time' => substr($s->StartTime, 0, 5),
                'session_id' => (int) $s->id, 'student_class_id' => (int) $s->StudentClassID])->all();
    }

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
        $available = $this->planning->manualAvailable($package, $usage);
        if ($write && $this->replayed($history, $slots, $digest, $actor)) {
            return ['can_book' => true, 'created_count' => 0, 'replayed' => true, 'available_sessions' => $available];
        }

        $group = in_array($package->class_type, SharedPackagePlanningService::GROUP_CLASS_TYPES, true);
        $conflicts = $planned = $byDate = $cost = $rooms = [];
        foreach ($slots as $index => $slot) {
            $date = $slot['date'];
            $start = $slot['start_time'];
            $courseId = $slot['student_class_id'];
            $course = $courses->get($courseId);
            $issue = ['index' => $index, 'date' => $date, 'start_time' => $start];
            $duration = max(30, min(480, $course->resolveSessionDurationForWeekday(Carbon::parse($date)->dayOfWeekIso) ?: 120));
            $campus = $meta[$courseId]['branch_id'];
            $end = Carbon::parse($date.' '.$start)->addMinutes($duration)->format('H:i');
            $joins = $group ? $history->filter(function ($s) use ($date, $start, $end, $campus, $active, $courseId, $package) {
                $other = $active->get($s->StudentClassID);
                return $other && (int) $other->ID !== $courseId && $s->Status === 'scheduled' && $s->SessionDate === $date
                    && substr($s->StartTime, 0, 5) === $start && substr($s->EndTime, 0, 5) === $end
                    && (int) ($other->teaching_campus_id ?: $package->campus_id) === $campus;
            }) : collect();
            if (isset($slot['join_session_id']) && !$joins->contains('id', $slot['join_session_id'])) {
                $conflicts[] = $issue + ['code' => 'join_changed', 'message' => '原課已變動，請移除這一筆再選時段。'];
                continue;
            }
            try {
                [$row] = $this->dates->slots($course, (int) $course->SubjectID, [$slot], substr((string) $course->StartDate, 0, 10),
                    $start, $duration, $joins->pluck('id')->map(fn ($id) => (int) $id)->all());
            } catch (HttpResponseException $e) {
                $response = $e->getResponse();
                $conflicts[] = $issue + ['code' => $response->getStatusCode() === 409 ? 'student_conflict' : 'invalid_slot',
                    'message' => json_decode((string) $response->getContent(), true)['message']];
                continue;
            }
            $end = substr($row['EndTime'], 0, 5);
            $occupied = $history->contains(fn ($s) => (int) $s->StudentClassID === $courseId && $s->SessionDate === $date
                && substr($s->StartTime, 0, 5) === $start && strtolower($s->Status) !== 'cancelled');
            if ($occupied || $this->materializer->findStudentSlotConflict($course, $date, $start, $end, lock: $write)) {
                $conflicts[] = $issue + ['code' => 'student_conflict', 'message' => '這個時段已有課堂紀錄，請改選其他時段。'];
                continue;
            }
            foreach ($byDate[$date] ?? [] as $prior) {
                if ($prior['end'] <= $start || $end <= $prior['start']) continue;
                if ($group && $prior['start'] === $start && $prior['end'] === $end
                    && $prior['courseId'] !== $courseId && $prior['campus'] === $campus) continue;
                $conflicts[] = $issue + ['code' => 'draft_overlap', 'message' => '與草稿中另一堂課重疊。'];
                continue 2;
            }
            $byDate[$date][] = compact('start', 'end', 'courseId', 'campus');
            $key = $group ? $date.'|'.$start : $index;
            $cost[$key] = (int) $joins->isEmpty();
            if (array_sum($cost) > $available) {
                $conflicts[] = $issue + ['code' => 'package_full', 'message' => '超出方案可排堂數，請減少堂次。'];
                continue;
            }
            foreach ($joins as $s) {
                $other = $active->get($s->StudentClassID);
                if (!$course->room_id || (int) $course->room_id !== (int) $other->room_id) continue;
                $rooms[$course->room_id.'|'.$date][$s->id] = ['start_time' => $start, 'end_time' => $end,
                    'room_teacher_id' => SubstituteScheduleService::teacherForOccurrence($other->ID, $date, $other->TeacherID, $start, $write)];
            }
            $planned[$index] = $row;
        }
        foreach (PackagePlannedDates::conflicts($meta, $planned, $write, $rooms) as $i => $busy) {
            $crossCampus = in_array('cross_campus', array_column($busy, 'type'), true);
            $conflicts[] = ['index' => $i, 'date' => $slots[$i]['date'], 'start_time' => $slots[$i]['start_time']] + ($crossCampus
                ? ['code' => 'cross_campus', 'message' => '老師同時在其他分校上課。']
                : ['code' => 'schedule_conflict', 'message' => '老師或教室在這個時段已有安排。']);
        }
        if ($conflicts !== []) {
            usort($conflicts, fn ($a, $b) => $a['index'] <=> $b['index']);
            return ['can_book' => false, 'conflicts' => $conflicts, 'available_sessions' => $available, 'message' => $conflicts[0]['message']];
        }

        // A fresh preview can intentionally rebook a date after the original lesson moved away.
        $nonce = $write ? substr($digest, 0, 24) : bin2hex(random_bytes(12));
        $fingerprint = $nonce.substr(hash('sha256', json_encode([$nonce, $actor, $package->id, $package->campus_id, $package->class_type, $meta, $slots,
            array_column($planned, 'EndTime'), $available, $usage['remaining_sessions'], $usage['future_planned_sessions'], $history], JSON_THROW_ON_ERROR)), 0, 40);
        $result = ['can_book' => true, 'available_sessions' => $available - array_sum($cost), 'conflicts' => []];
        if (!$write) return $result + ['preview_digest' => $fingerprint, 'slot_count' => count($cost),
            'teacher_ids' => array_map(fn ($m) => $m['teacher_id'], $meta),
            'end_times' => array_map(fn ($s) => substr($s['EndTime'], 0, 5), $planned)];
        abort_unless(hash_equals($fingerprint, $digest), 409, '方案或日期已變動，請重新核對。');

        foreach ($planned as $row) {
            $saved = $this->materializer->upsertSlot($row + ['_revive_cancelled' => true, '_manual_batch_digest' => $digest]);
            abort_unless($saved['created'], 409, '該時段已有紀錄，請重新核對。');
            ReleasedClassSession::take($courses->get($row['StudentClassID']), $saved['session']); // #6686
        }

        return $result + ['created_count' => count($planned), 'replayed' => false];
    }

    /** A retry is only a receipt while every originally booked slot still exists unchanged. */
    private function replayed(Collection $history, array $slots, string $digest, int $actor): bool
    {
        $receipts = ScheduleAuditLog::where('action_type', 'create')->where('operator_id', $actor)
            ->where('new_data->batch_digest', $digest)->orderBy('id')->get(['session_id', 'new_data']);
        if ($receipts->isEmpty()) return false;
        $active = $history->where('Status', 'scheduled')->keyBy('id');
        $changed = '原批次已異動，請重新核對。';
        abort_unless($receipts->count() === count($slots), 409, $changed);
        foreach ($receipts as $i => $receipt) {
            $row = $active->get($receipt->session_id);
            $original = $receipt->new_data;
            abort_unless($row && (int) $row->StudentClassID === $slots[$i]['student_class_id']
                && $row->SessionDate === $slots[$i]['date'] && substr($row->StartTime, 0, 5) === $slots[$i]['start_time']
                && (int) $original['StudentClassID'] === (int) $row->StudentClassID && $original['SessionDate'] === $row->SessionDate
                && substr($original['StartTime'], 0, 5) === substr($row->StartTime, 0, 5)
                && substr($row->EndTime, 0, 5) === substr($original['EndTime'], 0, 5), 409, $changed);
        }

        return true;
    }
}
