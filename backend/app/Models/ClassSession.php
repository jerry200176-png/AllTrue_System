<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use App\Services\ClassSessionMaterializationService;
use App\Services\HeldClassSessionOverlap;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int $StudentClassID
 * @property int|null $SubjectID  Per-session subject override; null = inherit from StudentClass.
 * @property-read \App\Models\Subject|null $subject  Per-session subject override relation.
 * @property string $SessionDate
 * @property string $StartTime
 * @property string $EndTime
 * @property int|null $session_charge  Per-session charge override; null = use standard charge.
 * @property string $Status
 * @property string $Note
 * @property bool $IsContractException
 * @property \Carbon\CarbonInterface|null $created_at
 * @property \Carbon\CarbonInterface|null $updated_at
 * @property int|null $ActiveSlotFlag
 * @property string|null $StartTimeHM
 * @property string|null $OriginalSessionDate  Frozen series slot date (occurrence identity P1); null = extra/legacy.
 * @property string|null $OriginalStartTimeHM  Frozen series slot HH:MM (occurrence identity P1); immutable once set.
 * @property \App\Models\StudentClass|null $studentClass
 * @property int|string|null $sid Optional projection/aggregate attribute; no schema change.
 * @property string|null $first_live Optional projection/aggregate attribute; no schema change.
 * @property string|null $first_any Optional projection/aggregate attribute; no schema change.
 * @property int|string|null $cnt Optional projection/aggregate attribute; no schema change.
 * @property int|string|null $TeacherID Optional projection/aggregate attribute; no schema change.
 * @property int|null $campus_id Optional projection/aggregate attribute; no schema change.
 * @property string|null $campus_name Optional projection/aggregate attribute; no schema change.
 * @property int|null $LeaveWorkflowId Optional projection/aggregate attribute; no schema change.
 * @property string|null $LeaveWorkflowStatus Optional projection/aggregate attribute; no schema change.
 * @property string|null $LeaveWorkflowReason Optional projection/aggregate attribute; no schema change.
 * @property bool|null $is_past_or_started Optional projection/aggregate attribute; no schema change.
 * @property bool|null $is_late_leave Optional projection/aggregate attribute; no schema change.
 * @property string|null $leave_cutoff_at Optional projection/aggregate attribute; no schema change.
 * @property string|null $session_start_at Optional projection/aggregate attribute; no schema change.
 */

class ClassSession extends Model
{
    /** A lesson that happened: it uses an entitlement and is billable. The one list (#6216 follow-up); do not retype it. */
    public const HELD_STATUSES = ['attended', 'completed', 'late'];

    /** Note tags of lessons cancelled in bulk by a pause, a close or the orphan sweep; a resume restores exactly these. */
    public const PAUSE_CANCEL_TAGS = ['[暫停取消]', '[結案取消]', '[孤兒停用取消]'];

    public const PAUSED_PROJECTION_CANCEL_NOTE = 'projected-paused-cancelled';

    /** #6627, transient, set by LessonNotHeld::flag(): cancelled, and automatic planning must not refill it. Null = not looked up. */
    public ?bool $notHeld = null;

    /** #6686, transient, set with $notHeld: the audit row that marks it as released by a person (ReleasedClassSession), also after it is booked again. */
    public ?int $releaseMark = null;

    protected $table = 'ClassSession';

    private static ?bool $settlementLockColumnExists = null;

    /**
     * Request-memo of usage-settled course IDs. Null means not loaded yet.
     * Loaded once per request so bulk ClassSession create/update does not
     * repeat `exists(select * from StudentClass …)` per row (Sentry #1731).
     *
     * @var array<int, true>|null
     */
    private static ?array $lockedCourseIdSet = null;

    private ?bool $preloadedCourseSettlementLocked = null;

    private ?StudentClass $preloadedStudentClass = null;

    /** Transient creation receipt for the schedule audit observer. Never a database column. */
    public ?string $manualBatchDigest = null;

    /** Transient provenance for a cancellation written by a selected contract reduction. */
    public bool $cancelledByContractLessonReduction = false;

    /**
     * Explicitly authorised parallel-course write (EnrollmentService force flow).
     * This is transient model state; direct ClassSession::create() remains
     * protected by the student overlap guard by default.
     */
    private bool $allowStudentOverlap = false;

    protected $fillable = [
        'StudentClassID',
        'SubjectID',
        'SessionDate',
        'StartTime',
        'EndTime',
        'Status',
        'Note',
        'IsContractException',
        'session_charge',
        'OriginalSessionDate',
        'OriginalStartTimeHM',
    ];

    protected $casts = [
        'IsContractException' => 'boolean',
        'session_charge' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (ClassSession $session) {
            $session->assertCourseIsMutable();
            if (!$session->allowsStudentOverlap()) {
                app(ClassSessionMaterializationService::class)->assertStudentSlotAvailableForSession($session);
                app(HeldClassSessionOverlap::class)->assertFree($session);
            }
        });
        static::updating(function (ClassSession $session) {
            if ($session->isDirty(['StudentClassID', 'SessionDate', 'StartTime', 'EndTime', 'Status'])) {
                $session->assertCourseIsMutable();
                if (!$session->allowsStudentOverlap()) {
                    app(ClassSessionMaterializationService::class)->assertStudentSlotAvailableForSession($session);
                    app(HeldClassSessionOverlap::class)->assertFree($session);
                }
            }
        });
    }

    /** #6665: a held lesson's slot check locks the student row; the lock must last until the lesson is written. */
    public function save(array $options = [])
    {
        return in_array(strtolower(trim((string) $this->getAttribute('Status'))), self::HELD_STATUSES, true)
            ? DB::transaction(fn (): bool => parent::save($options))
            : parent::save($options);
    }

    public function setAllowStudentOverlap(bool $allow = true): self
    {
        $this->allowStudentOverlap = $allow;

        return $this;
    }

    public function allowsStudentOverlap(): bool
    {
        return $this->allowStudentOverlap;
    }

    public function setPreloadedStudentClass(StudentClass $studentClass): self
    {
        $this->preloadedStudentClass = $studentClass;

        return $this;
    }

    public function preloadedStudentClass(): ?StudentClass
    {
        return $this->preloadedStudentClass;
    }

    public function setPreloadedCourseSettlementLock(?bool $locked): self
    {
        $this->preloadedCourseSettlementLocked = $locked;

        return $this;
    }

    public static function resetSettlementLockCache(): void
    {
        self::$lockedCourseIdSet = null;
        self::$settlementLockColumnExists = null;
    }

    /**
     * @return array<int, true>
     */
    private static function lockedCourseIdSet(): array
    {
        if (self::$lockedCourseIdSet !== null) {
            return self::$lockedCourseIdSet;
        }

        self::$settlementLockColumnExists ??= Schema::hasColumn('StudentClass', 'settlement_locked_at');
        if (!self::$settlementLockColumnExists) {
            return self::$lockedCourseIdSet = [];
        }

        $ids = StudentClass::query()
            ->where(function ($query) {
                $query->whereNotNull('settlement_locked_at')
                    ->orWhereIn('closed_reason', StudentClass::USAGE_LOCK_CLOSURES);
            })
            ->pluck('ID')
            ->all();

        $set = [];
        foreach ($ids as $id) {
            $set[(int) $id] = true;
        }

        return self::$lockedCourseIdSet = $set;
    }

    /**
     * #6778: the pause cancelled this lesson once it had started, so nobody ever said whether it was taught. The bulk cancel stamps
     * updated_at. A later edit of the row moves that stamp and can only make this answer "unknown", never "unused".
     */
    public function pausedAfterItStarted(): bool
    {
        if (strtolower((string) $this->Status) !== 'cancelled' || !\Illuminate\Support\Str::contains((string) $this->Note, self::PAUSE_CANCEL_TAGS)) {
            return false;
        }

        return !$this->SessionDate || !$this->StartTime
            || \Carbon\Carbon::parse(substr((string) $this->SessionDate, 0, 10) . ' ' . $this->StartTime)->lte(\Carbon\Carbon::parse($this->updated_at ?? now()));
    }

    /** #6779: the lesson is over — an earlier day, or today past its end time (no end time today counts as over). */
    public function hasEnded(): bool
    {
        $date = substr((string) $this->SessionDate, 0, 10);
        $today = \Carbon\Carbon::today()->toDateString();

        return $date < $today || ($date === $today && (empty($this->EndTime)
            || \App\Services\Scheduling\ContractSessionSchedule::sessionEndedByEndTime($date, (string) $this->EndTime)));
    }

    private function assertCourseIsMutable(): void
    {
        $courseId = (int) $this->getAttribute('StudentClassID');
        if ($courseId <= 0) {
            return;
        }

        $status = strtolower((string) $this->getAttribute('Status'));
        $usedStatuses = self::HELD_STATUSES;
        $sameUsedUnit = $this->exists && in_array($status, $usedStatuses, true)
            && in_array(strtolower((string) $this->getRawOriginal('Status')), $usedStatuses, true)
            && !$this->isDirty(['StudentClassID', 'SessionDate', 'StartTime', 'EndTime']);
        if (!in_array($status, \App\Support\SessionStatus::futureReservationExclusionStatuses(), true) && !$sameUsedUnit) {
            SubjectCreditTransfer::assertBookingAllowed($courseId);
        }

        if ($this->preloadedCourseSettlementLocked !== null) {
            if ($this->preloadedCourseSettlementLocked) {
                throw ValidationException::withMessages([
                    'student_class_id' => 'Course sessions cannot change after usage settlement.',
                ]);
            }

            return;
        }

        if (isset(self::lockedCourseIdSet()[$courseId])) {
            throw ValidationException::withMessages([
                'student_class_id' => '此課程已提前結清，堂次與點名紀錄已鎖定。',
            ]);
        }
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<StudentClass, $this> */
    public function studentClass()
    {
        return $this->belongsTo(StudentClass::class, 'StudentClassID', 'ID');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Models\Subject, $this> */
    public function subject()
    {
        return $this->belongsTo(\App\Models\Subject::class, 'SubjectID', 'id');
    }

    public const ENDED_UNMARKED_STATUSES = ['scheduled', 'absent', 'completed', 'attended'];

    /**
     * 待補點名 (#4770): an ended lesson with no live sign-in. The attendance list and the nav badge share it.
     * In-app #504: a lesson already marked taught (completed / attended) but never signed in is listed too, the same set the
     * part-time payroll warning (FinanceController::parttimeUnmarkedLessons) calls 沒點名; 補登 there writes the sign-in.
     */
    public function scopeEndedUnmarked($query, string $now)
    {
        return $query->whereDoesntHave('signIns', fn ($q) => $q->whereNull('VoidedAt'))
            ->whereIn('ClassSession.Status', self::ENDED_UNMARKED_STATUSES)
            ->whereRaw("CONCAT(ClassSession.SessionDate, ' ', COALESCE(ClassSession.EndTime, '23:59:59')) <= ?", [$now]);
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<StudentSignIn, $this> */
    public function signIns()
    {
        return $this->hasMany(StudentSignIn::class, 'ClassSessionID', 'id');
    }

    /**
     * All session rows for payment-slip display (attended, scheduled, leave, etc.).
     * Cancelled sessions are excluded.
     *
     * @param  array<int>  $studentClassIds
     * @return list<array{class_session_id:int,student_class_id:int,date:string,start_time:?string,end_time:?string,status:string,subject:?string}>
     */
    public static function sessionsForPaymentSlip(
        array $studentClassIds,
        ?string $periodStart = null,
        ?string $periodEnd = null
    ): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $studentClassIds))));
        if ($ids === []) {
            return [];
        }

        $multiCourse = count($ids) > 1;

        return static::query()
            ->whereIn('StudentClassID', $ids)
            ->whereNotIn('Status', ['cancelled'])
            ->when($periodStart !== null, fn ($q) => $q->whereDate('SessionDate', '>=', $periodStart))
            ->when($periodEnd !== null, fn ($q) => $q->whereDate('SessionDate', '<=', $periodEnd))
            ->with(['studentClass'])
            ->orderBy('SessionDate')
            ->orderBy('StartTime')
            ->orderBy('id')
            ->get()
            ->map(function (ClassSession $s) use ($multiCourse) {
                $date = $s->SessionDate ? substr((string) $s->SessionDate, 0, 10) : '';
                $st = $s->StartTime ? substr((string) $s->StartTime, 0, 5) : null;
                $et = $s->EndTime ? substr((string) $s->EndTime, 0, 5) : null;
                $row = [
                    'class_session_id' => (int) $s->getKey(),
                    'student_class_id' => (int) $s->StudentClassID,
                    'date'             => $date,
                    'start_time'       => $st,
                    'end_time'         => $et,
                    'status'           => (string) ($s->Status ?? ''),
                ];
                if ($multiCourse && $s->studentClass) {
                    $row['subject'] = $s->studentClass->displaySubjectName();
                }

                return $row;
            })
            ->values()
            ->all();
    }
}
