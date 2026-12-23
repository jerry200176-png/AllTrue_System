<?php

namespace App\Services;

use App\Exceptions\RescheduleSessionException;
use App\Models\ClassSession;
use App\Models\SchedulingNote;
use App\Models\Student;
use App\Models\StudentClass;
use App\Support\ClassTypeCapacity;
use App\Support\DeadlockRetry;
use App\Support\LearningRecordMutableOwnership;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * #6468 phase 1: the slot a director wants is taken. Find which one other lesson could move so it fits.
 *
 * Nothing here decides what a clash is: every plan is really executed by RescheduleSessionService inside a
 * transaction that is rolled back, so a proposal passes exactly the checks the confirmed change will pass.
 * ponytail: one other lesson per plan; a chain of two or more needs a real search and is added when pilots ask for it.
 */
class RescheduleChainPlanner
{
    public const FLAG = 'schedule-chain';
    private const DAYS = 7;
    private const MAX_OPTIONS = 3;
    private const MAX_TRIALS = 24; // each trial runs the real write path; keeps the answer within a few seconds
    private const OPEN = '09:00';
    private const CLOSE = '21:30';

    public function __construct(
        private RescheduleSessionService $reschedule,
        private ScheduleGuardService $guard,
        private ClassSessionMaterializationService $materialization,
        private SubstituteService $substitutes,
    ) {
    }

    /**
     * @param  array<string, mixed>  $wanted  payload of learning-records/reschedule-session, already authorised
     * @param  int  $campus  current pilot campus of the requested lesson
     * @return array{options: list<array<string, mixed>>, notes: list<array<string, mixed>>, empty_reason: ?string, fits: bool}
     */
    public function plan(array $wanted, int $campus, int $userId): array
    {
        $mine = $this->requestedSession($wanted);
        $refusal = $this->trial([], $wanted, $mine, $userId, $campus);
        if (!$refusal) {
            return ['options' => [], 'notes' => [], 'empty_reason' => null, 'fits' => true];
        }
        if ($refusal->errorCode() !== 'schedule_conflict') {
            return ['options' => [], 'notes' => [], 'empty_reason' => $refusal->getMessage(), 'fits' => false];
        }

        $blockers = $this->blockers($refusal->context()['conflicts'] ?? [], $wanted, $mine, $campus);
        $notes = SchedulingNote::query()->whereNull('removed_at')->whereIn('student_id', $blockers->map(fn ($s) => $this->studentId($s))->unique()->all())
            ->orderBy('id')->get()->groupBy('student_id');
        $movable = $blockers->filter(fn ($s) => !$notes->get($this->studentId($s), collect())->contains('kind', 'fixed'));

        $slots = collect();
        DB::beginTransaction(); // only to read the timetable with the requested lesson's old seat free
        try {
            $this->vacate($mine);
            foreach ($movable as $blocker) {
                $slots = $slots->merge($this->freeSlots($blocker, $notes->get($this->studentId($blocker), collect()), $mine));
            }
        } finally {
            DB::rollBack();
        }

        $options = [];
        $usedDays = [];
        $trials = 0;
        foreach ($slots->sortBy('distance')->values() as $slot) {
            $day = $slot['session']->id . '|' . $slot['date'];
            if (isset($usedDays[$day])) {
                continue; // one time per day, so the choices really differ
            }
            if ($trials++ >= self::MAX_TRIALS || count($options) >= self::MAX_OPTIONS) {
                break;
            }
            $move = ['session' => $slot['session'], 'date' => $slot['date'], 'start' => $slot['start'], 'end' => $slot['end']];
            if ($this->trial([$move], $wanted, $mine, $userId, $campus) === null) {
                $usedDays[$day] = true;
                $options[] = [
                    'key' => $day . '|' . $slot['start'],
                    'moves' => [
                        $this->describe($mine, $wanted['new_date'], $wanted['start_time'], $wanted['end_time'], true, $campus),
                        $this->describe($slot['session'], $slot['date'], $slot['start'], $slot['end'], false, $campus),
                    ],
                ];
            }
        }

        return [
            'options' => $options,
            'notes' => $this->presentNotes($notes->flatten(1), $campus),
            'empty_reason' => match (true) {
                $options !== [] => null,
                $blockers->isEmpty() => '卡住的那一堂不能由這裡移動（例如別的分校、已點名或已寫評量的課）。請換一個新時間。',
                $movable->isEmpty() => '卡住的學生都記著「課固定，不要動」。要動的話，先刪除下面的筆記。',
                $blockers->count() > 1 => '這個時段有 ' . $blockers->count() . ' 堂課擋著，只動一堂排不進去。請換一個新時間。',
                default => '前後 7 天，老師有來的日子都挪不出空位。請換一個新時間。',
            },
            'fits' => false,
        ];
    }

    /**
     * Apply a plan the director confirmed: all of it or nothing.
     *
     * @param  list<array{session: ClassSession, date: string, start: string, end: string}>  $moves
     * @param  array<string, mixed>  $wanted
     */
    public function apply(array $moves, array $wanted, int $userId, int $campus): void
    {
        $mine = $this->requestedSession($wanted); // outside: the transaction's first read must come after its locks, or it sees an old timetable
        try {
            DB::transaction(fn () => $this->execute($moves, $wanted, $mine, $userId, $campus), DeadlockRetry::ATTEMPTS);
        } catch (\Throwable $e) {
            throw DeadlockRetry::causedBy($e) ? $this->busy() : $e;
        }
    }

    /** @param  array<string, mixed>  $wanted */
    public function requestedSession(array $wanted): ClassSession
    {
        $session = ClassSession::query()->where('StudentClassID', (int) $wanted['student_class_id'])
            ->whereDate('SessionDate', $wanted['old_date'])
            ->whereRaw('SUBSTRING(StartTime, 1, 5) = ?', [substr((string) $wanted['old_start_time'], 0, 5)])
            ->where('Status', '!=', 'cancelled')->orderBy('id')->first();
        if (!$session) {
            throw new RescheduleSessionException('找不到指定堂次，請重新整理後再試。', 409, 'plan_stale');
        }

        return $session;
    }

    /** Only an upcoming, unmarked lesson without a teacher-written record may be moved for someone else. */
    public function canMove(ClassSession $session): bool
    {
        return strtolower((string) $session->Status) === 'scheduled'
            && Carbon::parse($this->date($session) . ' ' . $session->StartTime)->isFuture()
            && !LearningRecordMutableOwnership::protectedRecordForSlot((int) $session->StudentClassID, $this->date($session), (string) $session->StartTime);
    }

    /** @param  \Illuminate\Support\Collection<int, SchedulingNote>  $notes */
    private function presentNotes($notes, int $campus): array
    {
        if ($notes->isEmpty()) {
            return [];
        }
        $names = Student::query()->where('CampusID', $campus)
            ->whereIn('id', $notes->pluck('student_id')->unique()->all())->pluck('name', 'id');

        return $notes->filter(fn (SchedulingNote $n) => $names->has($n->student_id))
            ->map(fn (SchedulingNote $n) => $this->presentNote($n, (string) $names[$n->student_id]))->values()->all();
    }

    /** @return array<string, mixed> */
    public function presentNote(SchedulingNote $note, string $name): array
    {
        return [
            'id' => $note->id, 'student_id' => $note->student_id, 'student_name' => $name, 'text' => $note->text(),
        ];
    }

    /** Run the plan for real and undo it. Null = it works. One short transaction per trial, so nobody waits for the whole search. */
    private function trial(array $moves, array $wanted, ClassSession $mine, int $userId, int $campus): ?RescheduleSessionException
    {
        DB::beginTransaction();
        try {
            $this->execute($moves, $wanted, $mine, $userId, $campus);

            return null;
        } catch (RescheduleSessionException $e) {
            return $e;
        } catch (\Throwable $e) {
            return DeadlockRetry::causedBy($e) ? $this->busy() : throw $e;
        } finally {
            DB::rollBack();
        }
    }

    private function execute(array $moves, array $wanted, ClassSession $mine, int $userId, int $campus): void
    {
        // Same lock order as a normal reschedule (contract, then lesson); several contracts always in id order.
        $courseIds = collect($moves)->map(fn ($m) => (int) $m['session']->StudentClassID)->push((int) $mine->StudentClassID)->unique()->sort()->values();
        $courses = StudentClass::query()->whereIn('ID', $courseIds->all())->orderBy('ID')->lockForUpdate()->get()->keyBy('ID');
        // A transfer may commit between proposal and confirmation. Check every locked
        // contract against this one campus before vacating either slot, including on retry.
        $students = $courses->pluck('StudentID')->unique()->sort()->values();
        $matched = Student::query()->whereIn('id', $students->all())->where('CampusID', $campus)
            ->orderBy('id')->lockForUpdate()->pluck('id');
        if ($courses->count() !== $courseIds->count() || $matched->count() !== $students->count()) {
            throw $this->stale();
        }
        $this->lockUnchanged($mine);
        // The requested lesson gives up its old seat first, so the other student can take it (a swap).
        $this->vacate($mine);
        foreach ($moves as $move) {
            $session = $this->lockUnchanged($move['session']);
            $course = $courses->get((int) $session->StudentClassID) ?? throw $this->stale();
            if (!$this->canMove($session)) {
                throw $this->stale();
            }
            $notes = SchedulingNote::query()->whereNull('removed_at')->where('student_id', (int) $course->StudentID)->get();
            if ($notes->contains(fn (SchedulingNote $n) => $n->forbids($move['date'], $move['start'], $move['end']))) {
                throw new RescheduleSessionException('排課筆記寫這位學生不能這樣排，請重新試排。', 409, 'note_refused');
            }
            $clash = $this->guard->studentOverlapConflict($course, $move['date'], $move['start'], $move['end'], [(int) $session->id]);
            $elsewhere = $this->materialization->findStudentSlotConflict($course, $move['date'], $move['start'], $move['end'], excludeSessionIds: [(int) $session->id]);
            if ($clash || $elsewhere) {
                throw new RescheduleSessionException((string) ($clash['message'] ?? '這位學生同時段已有別的課。'), 409, 'student_overlap');
            }
            $this->move($session, [
                'student_class_id' => (int) $session->StudentClassID,
                'old_date' => $this->date($session), 'old_start_time' => substr((string) $session->StartTime, 0, 5),
                'new_date' => $move['date'], 'start_time' => $move['start'], 'end_time' => $move['end'],
            ], $userId);
        }
        $this->restore($mine);
        $this->move($mine, $wanted, $userId);
    }

    /** The service finds the lesson again by its slot; anything but the intended lesson undoes the whole plan. */
    private function move(ClassSession $session, array $payload, int $userId): void
    {
        $done = $this->reschedule->execute(['ensure_schedule_exception' => true] + $payload, $userId);
        if ((int) ($done['session_id'] ?? 0) !== (int) $session->id) {
            throw $this->stale();
        }
    }

    /** Lock the lesson and refuse when it is no longer what the plan was made from (another director was faster). */
    private function lockUnchanged(ClassSession $seen): ClassSession
    {
        $now = ClassSession::query()->lockForUpdate()->find($seen->id);
        if (!$now || [$now->Status, $this->date($now), $now->StartTime, $now->EndTime] !== [$seen->Status, $this->date($seen), $seen->StartTime, $seen->EndTime]) {
            throw $this->stale();
        }

        return $now;
    }

    private function stale(): RescheduleSessionException
    {
        return new RescheduleSessionException('課表剛剛有變動，請重新試排。', 409, 'plan_stale');
    }

    private function busy(): RescheduleSessionException
    {
        return new RescheduleSessionException('有人正在改同一段課表，請再按一次。', 409, 'schedule_busy');
    }

    /** Inside the open transaction only: free the seat without an audit row, then put the exact status back. */
    private function vacate(ClassSession $mine): void
    {
        DB::table('ClassSession')->where('id', $mine->id)->update(['Status' => 'leave']);
    }

    private function restore(ClassSession $mine): void
    {
        DB::table('ClassSession')->where('id', $mine->id)->update(['Status' => $mine->Status]);
    }

    /** @return \Illuminate\Support\Collection<int, ClassSession> */
    private function blockers(array $conflicts, array $wanted, ClassSession $mine, int $campus)
    {
        $courseIds = collect($conflicts)->flatMap(fn ($c) => $c['overlap_details'] ?? [])->pluck('course_id')->map(fn ($id) => (int) $id)
            ->filter()->unique()->values();

        return ClassSession::query()->whereIn('StudentClassID', $courseIds->all())->whereDate('SessionDate', $wanted['new_date'])
            ->where('id', '!=', $mine->id)->orderBy('id')->get()
            ->filter(fn (ClassSession $s) => substr((string) $s->StartTime, 0, 5) < substr((string) $wanted['end_time'], 0, 5)
                && substr((string) $s->EndTime, 0, 5) > substr((string) $wanted['start_time'], 0, 5))
            ->filter(fn (ClassSession $s) => $this->canMove($s))
            ->filter(fn (ClassSession $s) => Student::query()->whereKey($this->studentId($s))->where('CampusID', $campus)->exists())
            ->values();
    }

    /**
     * Free times of the lesson's own teacher, nearest first, only on days the teacher already comes in.
     *
     * @param  \Illuminate\Support\Collection<int, SchedulingNote>  $notes
     * @return list<array{session: ClassSession, date: string, start: string, end: string, distance: int}>
     */
    private function freeSlots(ClassSession $session, $notes, ClassSession $mine): array
    {
        $course = StudentClass::query()->findOrFail((int) $session->StudentClassID);
        $teacher = $this->teacherOf($session);
        // The seat being given up is already vacated here, yet its teacher does come in that day (a swap needs exactly this day).
        $swapDay = $this->teacherOf($mine) === $teacher ? $this->date($mine) : null;
        $from = Carbon::parse($this->date($session) . ' ' . $session->StartTime);
        $minutes = (int) $from->diffInMinutes(Carbon::parse($this->date($session) . ' ' . $session->EndTime));
        $seats = min(ScheduleGuardService::TEACHER_SLOT_ABSOLUTE_MAX, ClassTypeCapacity::for((string) $course->ClassType));
        $today = now()->toDateString();
        $candidateDates = [];
        for ($d = -self::DAYS; $d <= self::DAYS; $d++) {
            $date = $from->copy()->addDays($d)->toDateString();
            if ($date >= $today) {
                $candidateDates[$d] = $date;
            }
        }
        if ($candidateDates === []) {
            return [];
        }
        // #6424: read the whole candidate window once (constant queries) instead of twice per day.
        $window = $this->substitutes->busySlotsWithCapacityByDateRange(
            $teacher,
            min($candidateDates),
            max($candidateDates),
            [],
            (int) $course->StudentID,
        );
        $out = [];
        foreach ($candidateDates as $d => $date) {
            $day = $window[$date] ?? ['has_any' => false, 'slots' => []];
            // The whole day, this student included: a day with no lessons at all is a day the teacher does not come in.
            if (!$day['has_any'] && $date !== $swapDay) {
                continue;
            }
            // Same seat rule as the write guard, per candidate time: a one-to-one lesson shares with nobody, a group is full when
            // the most students present at one moment reach the incoming student's own class size. Anything finer is decided by the trial.
            $taken = collect($day['slots']);
            for ($t = Carbon::parse($date . ' ' . self::OPEN); $t->copy()->addMinutes($minutes)->format('H:i') <= self::CLOSE && $t->toDateString() === $date; $t->addMinutes(30)) {
                $start = $t->format('H:i');
                $end = $t->copy()->addMinutes($minutes)->format('H:i');
                $there = $taken->filter(fn ($b) => $start < substr((string) $b['end_time'], 0, 5) && $end > substr((string) $b['start_time'], 0, 5));
                if ($t->isPast() || ($d === 0 && $start === $from->format('H:i')) || $end < $start
                    || $notes->contains(fn (SchedulingNote $n) => $n->forbids($date, $start, $end))
                    || $there->contains('class_type', 'one_on_one') || $this->mostAtOnce($there) >= $seats) {
                    continue;
                }
                // Another day costs more than another hour; a very different hour costs more than one day.
                $hourShift = abs((int) $from->copy()->setDateFrom($t)->diffInMinutes($t, false));
                $out[] = ['session' => $session, 'date' => $date, 'start' => $start, 'end' => $end, 'distance' => abs($d) * 120 + $hourShift];
            }
        }

        return $out;
    }

    /** Most students present at one moment, like ScheduleGuardService::countDistinctStudents: back-to-back lessons never add up. */
    private function mostAtOnce(\Illuminate\Support\Collection $rows): int
    {
        return (int) $rows->max(fn ($at) => $rows
            ->filter(fn ($b) => $b['start_time'] <= $at['start_time'] && $at['start_time'] < $b['end_time'])->unique('occupant_key')->count());
    }

    private function describe(ClassSession $s, string $date, string $start, string $end, bool $requested, int $campus): array
    {
        $course = StudentClass::query()->findOrFail((int) $s->StudentClassID);
        $student = Student::query()->whereKey((int) $course->StudentID)->where('CampusID', $campus)->first(['name']);
        if (!$student) {
            throw $this->stale();
        }

        return [
            'session_id' => (int) $s->id, 'requested' => $requested, 'student_id' => (int) $course->StudentID,
            'student_name' => (string) $student->name,
            'subject' => (string) $course->displaySubjectName(),
            'from' => ['date' => $this->date($s), 'start' => substr((string) $s->StartTime, 0, 5), 'end' => substr((string) $s->EndTime, 0, 5)],
            'to' => ['date' => substr($date, 0, 10), 'start' => substr($start, 0, 5), 'end' => substr($end, 0, 5)],
        ];
    }

    private function teacherOf(ClassSession $s): int
    {
        $course = StudentClass::query()->findOrFail((int) $s->StudentClassID);

        return SubstituteScheduleService::teacherForOccurrence((int) $course->ID, $this->date($s), (int) $course->TeacherID, (string) $s->StartTime);
    }

    private function date(ClassSession $s): string
    {
        return Carbon::parse($s->SessionDate)->toDateString();
    }

    private function studentId(ClassSession $s): int
    {
        return (int) StudentClass::query()->whereKey((int) $s->StudentClassID)->value('StudentID');
    }
}
