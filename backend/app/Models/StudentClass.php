<?php

namespace App\Models;

use App\Services\Scheduling\DeductionBasis;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * @property int|null $standard_lesson_minutes Minutes representing one standard billing
 *           unit for THIS course (RFC non-standard duration D1). Null for legacy /
 *           fixed-session courses; never falls back to a company-wide default.
 * @property string $deduction_basis One of DeductionBasis::all(); always reads as
 *           `fixed_session` when the column is null (see the accessor below).
 * @property array<string, mixed>|null $pricing_snapshot Immutable transaction pricing snapshot.
 * @property \App\Models\Student|null $student
 * @property \App\Models\User|null $teacher
 * @property \App\Models\CoursePackage|null $coursePackage
 * @property int|null $ID
 * @property int $StudentID
 * @property int $GradeID
 * @property int $SubjectID
 * @property int $TeacherID
 * @property int $by1
 * @property int $Period
 * @property string $StartDate
 * @property string|null $EndDate
 * @property int|null $week
 * @property string|null $time
 * @property int|null $week1
 * @property string|null $time1
 * @property int|null $week2
 * @property string|null $time2
 * @property int|null $week3
 * @property string|null $time3
 * @property int|null $week4
 * @property string|null $time4
 * @property int|null $week5
 * @property string|null $time5
 * @property int|null $week6
 * @property string|null $time6
 * @property int $TotalHours
 * @property string|null $Memo
 * @property int|null $Charge
 * @property int|null $Pay
 * @property string|null $PayDate
 * @property int $Paid
 * @property int|null $Disconunt
 * @property float|null $Rate
 * @property string $rate_unit
 * @property int|null $PackageID
 * @property int|null $PackageTotalSessions
 * @property string|null $PackageName
 * @property int|null $LearnTimeID
 * @property int|null $room_id
 * @property int|null $teaching_campus_id #5776: NULL = taught at the student's campus; never in $fillable (validated writers only)
 * @property int|null $actual_hours_adjustment #6879: signed amount in Charge that prices an hourly count contract on its lessons' exact hours; written only by HourlyContractHours
 * @property int|null $settlement_day
 * @property int|null $monthly_sessions
 * @property string $MDate
 * @property int $Stop
 * @property string|null $closed_reason
 * @property string $ScheduleMode
 * @property string $scheduling_policy
 * @property int|null $SessionCount
 * @property int|null $SessionDuration
 * @property int|null $PurchasedMinutes
 * @property int|null $RemainingMinutes
 * @property int|null $duration1
 * @property int|null $duration2
 * @property int|null $duration3
 * @property int|null $duration4
 * @property int|null $duration5
 * @property int|null $duration6
 * @property int|null $RemainingSessions
 * @property string $ClassType
 * @property int $UsedSessions
 * @property \Carbon\CarbonInterface|null $settlement_locked_at
 * @property string|null $settlement_snapshot
 * @property int|null $trial_converted_to_id
 * @property string|null $trial_target_class_type Trial courses only: regular class type the trial is for (in-app #426).
 * @property string|null $purchase_request_key sha256 of the purchase-batch request identity (#4349); null for legacy rows.
 * @property \App\Models\Subject|null $subjectRecord
 * @property string|null $review_checked_signature
 * @property int|string|null $monthly_session_count Optional projection/aggregate attribute; no schema change.
 * @property \Illuminate\Support\Carbon|null $created_at Optional legacy attribute only; absent from the current schema and normal rows.
 */
class StudentClass extends Model
{
    protected $table = 'StudentClass';
    protected $primaryKey = 'ID';
    public $timestamps = false;

    /** @var array<string, array<int, list<array{start:string,end:string}>>>|null Read-only projection context. */
    public ?array $fixedWeekdayHistory = null;

    protected $hidden = ['pricing_snapshot'];

    private bool $allowPricingSnapshotInitialization = false;

    /** Course memo is TEXT; keep a hard cap so paste cannot unbounded-grow the row. */
    public const MEMO_MAX_LENGTH = 8000;

    /** in-app #426: regular class types a trial course may target (trial_target_class_type). */
    public const TRIAL_TARGET_CLASS_TYPES = ['one_on_one', 'one_on_two', 'one_on_three'];

    protected $fillable = [
        'StudentID', 'GradeID', 'SubjectID', 'TeacherID', 'by1',
        'Period', 'StartDate', 'EndDate',
        'week', 'time', 'week1', 'time1', 'week2', 'time2',
        'week3', 'time3', 'week4', 'time4', 'week5', 'time5', 'week6', 'time6',
        'TotalHours', 'Memo', 'Charge', 'Pay', 'PayDate', 'Paid', 'Disconunt',
        'Rate', 'LearnTimeID', 'room_id', 'settlement_day', 'monthly_sessions', 'MDate', 'Stop', 'closed_reason',
        'settlement_locked_at', 'settlement_snapshot',
        'ScheduleMode', 'scheduling_policy', 'SessionCount', 'RemainingSessions',
        'ClassType', 'UsedSessions', 'SessionDuration',
        'PurchasedMinutes', 'RemainingMinutes',
        'standard_lesson_minutes', 'deduction_basis',
        'duration1', 'duration2', 'duration3', 'duration4', 'duration5', 'duration6',
        'rate_unit',
        'PackageID', 'PackageTotalSessions', 'PackageName',
        'trial_converted_to_id',
        'purchase_request_key',
        'trial_target_class_type',
    ];

    protected $casts = [
        'settlement_locked_at' => 'datetime',
        'pricing_snapshot' => 'array',
    ];

    protected static function booted(): void
    {
        static::saving(function (StudentClass $course): void {
            if ($course->exists && $course->agreed_renewal_price !== null
                && ($course->isDirty(['Rate', 'rate_unit']) || $course->PackageID
                    || $course->ScheduleMode === 'date' || in_array($course->ClassType, ['trial', 'tutoring'], true))) {
                $course->agreed_renewal_price = null;
            }
            if ($course->exists && $course->isDirty('pricing_snapshot') && !$course->allowPricingSnapshotInitialization) {
                throw new \LogicException('pricing_snapshot is immutable');
            }
        });
        // 確認不收 is terminal: no writer (update, renewal, pause, payment, delete) may reopen or settle it.
        // Checked against the committed row so a model loaded before the waiver cannot slip through.
        static::saving(function (StudentClass $course): void {
            if ($course->exists && $course->isDirty(['Paid', 'Pay', 'PayDate', 'Stop', 'closed_reason', 'Charge'])
                && ($closure = self::terminalClosureInDb((int) $course->getKey()))) {
                abort(422, $closure === 'refunded' ? self::REFUNDED_MESSAGE : '此合約已確認不收，不能再變更繳費或結案狀態');
            }
        });
        static::deleting(function (StudentClass $course): void {
            if ($closure = self::terminalClosureInDb((int) $course->getKey())) {
                abort(422, $closure === 'refunded' ? self::REFUNDED_MESSAGE : '此合約已確認不收，不能刪除');
            }
        });
        static::saved(function (StudentClass $course): void {
            if ($course->wasChanged(['settlement_locked_at', 'closed_reason'])) {
                ClassSession::resetSettlementLockCache();
            }
            if (!$course->wasRecentlyCreated && $course->wasChanged('StartDate')) {
                \App\Services\StudentClassStartDateCorrection::noteOtherWriter($course);
            }
        });
    }

    /**
     * Contracts whose history other ledgers point at (attendance, deductions, entitlement transfers, pricing
     * amendments) must never be hard-deleted; close them instead.
     */
    public static function hasOperationalHistory(array $ids): bool
    {
        return self::operationalHistoryReasons($ids, true) !== [];
    }

    /**
     * Which kinds of history keep these contracts from being erased (in-app #483: the refusal names them).
     * Keys are the table names below plus sign_in / held_session; $first stops at the first hit (cheap yes/no).
     *
     * @return list<string>
     */
    public static function operationalHistoryReasons(array $ids, bool $first = false): array
    {
        if ($ids === []) {
            return [];
        }
        $found = [];
        // Unbilled agreed-fee rows keep no invoice link — still block hard-delete.
        if (\Illuminate\Support\Facades\Schema::hasTable('invoice_corrections')
            && DB::table('invoice_corrections')->whereIn('student_class_id', $ids)->exists()) {
            $found[] = 'invoice_corrections';
            if ($first) {
                return $found;
            }
        }
        $sessionIds = DB::table('ClassSession')->whereIn('StudentClassID', $ids)->pluck('ID')->all();

        // Every append-only table that keeps a contract id. Add new ones here.
        $refs = [
            'session_deduction_ledger' => ['student_class_id'],
            'session_entitlement_transfers' => ['source_student_class_id', 'target_student_class_id'],
            'class_session_reassignments' => ['old_student_class_id', 'new_student_class_id'],
            'student_class_pricing_amendments' => ['student_class_id'],
            'dunning_events' => ['student_class_id'],
            'course_contract_group_members' => ['student_class_id'],
            'bug_report_contract_links' => ['student_class_id'],
            'contract_sibling_transfers' => ['source_student_class_id', 'target_student_class_id'],
            'contract_subject_credit_transfers' => ['source_student_class_id', 'target_student_class_id', 'template_student_class_id'],
        ];
        foreach ($refs as $table => $columns) {
            foreach ($columns as $column) {
                if (DB::table($table)->whereIn($column, $ids)->exists()) {
                    $found[] = $table;
                    if ($first) {
                        return $found;
                    }
                    break;
                }
            }
        }
        if ($sessionIds !== [] && DB::table('StudentSingIn')->whereIn('ClassSessionID', $sessionIds)->exists()) {
            $found[] = 'sign_in';
            if ($first) {
                return $found;
            }
        }
        if (DB::table('ClassSession')->whereIn('StudentClassID', $ids)
            ->whereRaw("LOWER(COALESCE(Status, '')) IN ('attended', 'completed', 'late', 'absent', 'leave')")->exists()) {
            $found[] = 'held_session';
        }

        return $found;
    }

    /** Terminal money closures (確認不收, 退費): no writer may reopen, re-bill, re-pay or change usage on them. */
    public const TERMINAL_MONEY_CLOSURES = ['waived', 'refunded'];

    /** Closures that lock attendance and sessions: the terminal money closures plus the early-settlement ones. */
    public const USAGE_LOCK_CLOSURES = ['usage_settled', 'contract_amended', ...self::TERMINAL_MONEY_CLOSURES];

    /** 確認不收. Only the head-office corrections of #6665 may still change which lessons were used on it; its money stays. */
    public function isWaived(): bool
    {
        return (string) $this->getAttribute('closed_reason') === 'waived';
    }

    public const REFUNDED_MESSAGE = '這門課已退費，不能再變更。';

    public function isTerminalMoneyClosure(): bool
    {
        return in_array((string) $this->getAttribute('closed_reason'), self::TERMINAL_MONEY_CLOSURES, true);
    }

    /**
     * #6456: a stopped monthly (date-mode) course with no close reason is 暫停 (it comes back) until its contract end date has
     * passed; after that it reads as finished (completed), as before. 結束 always stores a reason. One rule for every reader.
     */
    public static function isPausedMonthly(Model $course): bool
    {
        $end = substr((string) $course->getAttribute('EndDate'), 0, 10);

        return (string) ($course->getAttribute('ScheduleMode') ?? 'count') !== 'count'
            && (int) ($course->getAttribute('Stop') ?? 0) === 1
            && trim((string) ($course->getAttribute('closed_reason') ?? '')) === ''
            && ($end === '' || $end >= \Illuminate\Support\Carbon::today()->toDateString());
    }

    /** #6456: `source` values of a `student_class.closed` record that mark a real end (staff 結束, monthly renewal). */
    public const END_SOURCE_STAFF = 'staff_end';
    public const END_SOURCE_RENEWAL = 'renewal';
    /** A 結束 recorded on top of an old monthly pause already stored as a close: an end, but no same-day undo. */
    public const END_SOURCE_RECLOSE = 'staff_end_reclose';
    /** Written by the system just before a money flip or mode change would make an unrecorded close look like an old pause. */
    public const END_SOURCE_SYSTEM = 'system_end';
    /** #6627: atomic whole-package close; must be undone via the dedicated package-close undo route, never single-member resume. */
    public const END_SOURCE_PACKAGE_CLOSE = 'package_close';

    /**
     * #6456: the latest close record of the course is an end not undone since: marked with an end source, or a 結案
     * (`settled`, which a plain pause never stored). Monthly pauses saved before #6456 have no record or an unmarked
     * completed / settled_pending one.
     */
    public static function hasRecordedEnd(int $id): bool
    {
        $ref = SecurityAuditEvent::ref('student_class', $id);
        $last = DB::table('security_audit_events')->where('event_type', 'student_class.closed')->where('subject_ref', $ref)
            ->orderByDesc('id')->first(['id', 'metadata']);
        $meta = $last !== null ? (json_decode((string) $last->metadata, true) ?: []) : [];

        return $last !== null
            && (in_array($meta['source'] ?? null, [self::END_SOURCE_STAFF, self::END_SOURCE_RENEWAL, self::END_SOURCE_RECLOSE, self::END_SOURCE_SYSTEM, self::END_SOURCE_PACKAGE_CLOSE], true) || ($meta['reason_code'] ?? null) === 'settled')
            && !DB::table('security_audit_events')->where('event_type', 'student_class.close_reopened')
                ->where('subject_ref', $ref)->where('id', '>', $last->id)->exists();
    }

    /**
     * The moment (date and time) a stopped contract was closed, from its close record. Null when it is open or paused, or when no record
     * still standing says so (#6627). EndDate is not used: it follows the last planned lesson, which may well have been held.
     */
    public static function recordedCloseTime(int $id): ?string
    {
        $course = self::query()->whereKey($id)->first(['ID', 'Stop', 'closed_reason', 'ScheduleMode']);
        if ($course === null || (int) $course->Stop !== 1 || trim((string) $course->closed_reason) === ''
            || ((string) $course->ScheduleMode !== 'count' && !self::hasRecordedEnd($id))) {
            return null;
        }
        $last = DB::table('security_audit_events')->whereIn('event_type', ['student_class.closed', 'student_class.close_reopened'])
            ->where('subject_ref', SecurityAuditEvent::ref('student_class', $id))->orderByDesc('id')->first(['event_type', 'occurred_at']);

        return $last?->event_type === 'student_class.closed' ? (string) $last->occurred_at : null;
    }

    /**
     * Keep an end an end: call before a writer changes a closed course into a state an old monthly pause also used
     * (settled -> settled_pending, or a switch to monthly). Records the current close as an end unless one is recorded.
     * `$reasons` = the close reasons this writer is about to move away from.
     */
    public static function recordSystemEnd(Model $course, array $reasons = ['settled']): void
    {
        $reason = (string) ($course->getAttribute('closed_reason') ?? '');
        if (!in_array($reason, $reasons, true) || self::hasRecordedEnd((int) $course->getKey())) {
            return;
        }
        SecurityAuditEvent::append('student_class.closed', 'success', [
            'actor_type' => 'system', 'actor_id' => 0,
            'subject_type' => 'student_class', 'subject_id' => $course->getKey(),
            'campus_id' => (int) (DB::table('Student')->where('id', (int) $course->getAttribute('StudentID'))->value('CampusID') ?: 0) ?: null,
        ], ['reason_code' => $reason, 'source' => self::END_SOURCE_SYSTEM], true);
    }

    /** The committed (locked) terminal closure of a course, or null. */
    public static function terminalClosureInDb(int $id): ?string
    {
        $reason = $id > 0 ? DB::table('StudentClass')->where('ID', $id)->lockForUpdate()->value('closed_reason') : null;

        return in_array($reason, self::TERMINAL_MONEY_CLOSURES, true) ? $reason : null;
    }

    /** Initialize the immutable snapshot exactly once, immediately after creation. */
    public function initializePricingSnapshot(array $snapshot): void
    {
        if (!$this->exists || !$this->wasRecentlyCreated || $this->getAttribute('pricing_snapshot') !== null) {
            throw new \LogicException('pricing_snapshot may only be initialized at creation time');
        }

        $this->pricing_snapshot = $snapshot;
        $this->allowPricingSnapshotInitialization = true;
        try {
            $this->saveQuietly();
        } finally {
            $this->allowPricingSnapshotInitialization = false;
        }
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<Student, $this> */
    public function student()
    {
        return $this->belongsTo(Student::class, 'StudentID', 'id');
    }

    public function isUsageSettlementLocked(): bool
    {
        return $this->getAttribute('settlement_locked_at') !== null
            || in_array((string) $this->getAttribute('closed_reason'), self::USAGE_LOCK_CLOSURES, true);
    }

    /** #6996 (in-app #708): markers written by addSession() on manual makeup / backfill lessons. */
    public const CLOSED_MAKEUP_NOTE_MARKERS = ['系統加課', '系統補登加課', '系統調整堂次'];

    /**
     * #6996 (in-app #708): completed count contracts with unused purchased lessons may book a direct makeup lesson.
     * Refunded, waived, early-settled, amended, or converted-trial closures remain blocked; null means allowed.
     */
    public function addSessionClosureBlockMessage(bool $isSessionMode): ?string
    {
        $closedReason = (string) ($this->getAttribute('closed_reason') ?? '');
        $blocked = $this->isUsageSettlementLocked()
            || in_array($closedReason, ['settled', 'converted_trial'], true)
            || ($isSessionMode && $closedReason === 'settled_pending');
        if (!$blocked) {
            return null;
        }
        return match ($closedReason) {
            'refunded' => '此課程已退費結案，無法補課或補登。',
            'waived' => '此課程已標記確認不收，無法補課或補登。',
            'converted_trial' => '此試聽課程已轉為正式課程，無法補課或補登。',
            default => '此課程已提前結清或結案鎖定，無法補課或補登。',
        };
    }

    public function isCompletedMakeupEligibleCourse(): bool
    {
        return (int) ($this->getAttribute('Stop') ?? 0) === 1
            && strtolower((string) ($this->getAttribute('closed_reason') ?? '')) === 'completed'
            && $this->getAttribute('settlement_locked_at') === null
            && strtolower((string) ($this->getAttribute('ScheduleMode') ?? 'count')) === 'count';
    }

    public static function hasManualMakeupNote(?string $note): bool
    {
        $text = (string) ($note ?? '');
        foreach (self::CLOSED_MAKEUP_NOTE_MARKERS as $marker) {
            if (str_contains($text, $marker)) {
                return true;
            }
        }
        return false;
    }

    /**
     * #6996: for completed unlocked count courses only, preserve (or establish when $defaultMarker is given)
     * the addSession() provenance marker across note edits and reused slots. Active courses keep the raw note unchanged.
     */
    public function noteForUpdatedMakeupSession(?string $existingNote, ?string $newNote, ?string $defaultMarker = null): string
    {
        if (!$this->isCompletedMakeupEligibleCourse()) {
            return (string) ($newNote ?? '');
        }
        $cleaned = trim((string) ($newNote ?? ''));
        $prior = (string) ($existingNote ?? '');
        $markerToKeep = null;
        foreach (self::CLOSED_MAKEUP_NOTE_MARKERS as $marker) {
            if (str_contains($prior, $marker)) {
                $markerToKeep = $marker;
                break;
            }
        }
        $markerToKeep ??= $defaultMarker;
        if ($markerToKeep === null || $markerToKeep === '') {
            return (string) ($newNote ?? '');
        }
        if (str_contains($cleaned, $markerToKeep)) {
            return mb_strlen($cleaned) > 255 ? mb_substr($cleaned, -255) : $cleaned;
        }
        $combined = $cleaned === '' ? $markerToKeep : ($cleaned . '; ' . $markerToKeep);
        return mb_strlen($combined) > 255 ? mb_substr($combined, -255) : $combined;
    }

    /** #6996: activating a previously hidden unmarked row on a completed course creates a new capacity reservation. */
    public function existingSessionNeedsCapacityCheck(?ClassSession $existing): bool
    {
        return $existing === null
            || ($this->isCompletedMakeupEligibleCourse() && !self::hasManualMakeupNote($existing->Note));
    }

    /** SQL predicate matching a legitimate manual makeup/backfill booked on a completed unlocked count course. */
    public static function isClosedMakeupSessionSql(string $scAlias = 'sc', string $csAlias = 'cs'): string
    {
        return "(COALESCE({$scAlias}.Stop, 0) = 1"
            . " AND LOWER(COALESCE({$scAlias}.closed_reason, '')) = 'completed'"
            . " AND {$scAlias}.settlement_locked_at IS NULL"
            . " AND LOWER(COALESCE({$scAlias}.ScheduleMode, 'count')) = 'count'"
            . " AND (COALESCE({$csAlias}.Note, '') LIKE '%系統加課%'"
            . " OR COALESCE({$csAlias}.Note, '') LIKE '%系統補登加課%'"
            . " OR COALESCE({$csAlias}.Note, '') LIKE '%系統調整堂次%'))";
    }

    /** Scope a ClassSession query to active courses OR completed-course manual makeup sessions for RFID swipe. */
    public static function applySwipeSessionFilter($sessionQuery, int $studentId, int $studentCampusId, int $targetCampusId): void
    {
        $sessionQuery->where(function ($outer) use ($studentId, $studentCampusId, $targetCampusId) {
            $outer->whereHas('studentClass', function ($query) use ($studentId, $studentCampusId, $targetCampusId) {
                $query->where('StudentID', $studentId)->where('Stop', 0);
                \App\Support\TeachingCampus::scopeStudentCourseToCampus($query, $studentCampusId, $targetCampusId);
            })->orWhere(function ($makeup) use ($studentId, $studentCampusId, $targetCampusId) {
                $makeup->where(function ($noteQ) {
                    foreach (self::CLOSED_MAKEUP_NOTE_MARKERS as $marker) {
                        $noteQ->orWhere('Note', 'like', "%{$marker}%");
                    }
                })->whereHas('studentClass', function ($query) use ($studentId, $studentCampusId, $targetCampusId) {
                    $query->where('StudentID', $studentId)
                        ->where('Stop', 1)
                        ->where('closed_reason', 'completed')
                        ->whereNull('settlement_locked_at')
                        ->where(fn ($m) => $m->where('ScheduleMode', 'count')->orWhereNull('ScheduleMode'));
                    \App\Support\TeachingCampus::scopeStudentCourseToCampus($query, $studentCampusId, $targetCampusId);
                });
            });
        });
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<Subject, $this> */
    public function subjectRecord()
    {
        return $this->belongsTo(Subject::class, 'SubjectID', 'id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<User, $this> */
    public function teacher()
    {
        return $this->belongsTo(User::class, 'TeacherID', 'id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<ClassSession, $this> */
    public function classSessions()
    {
        return $this->hasMany(ClassSession::class, 'StudentClassID', 'ID');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<LearningRecord, $this> */
    public function learningRecords()
    {
        return $this->hasMany(LearningRecord::class, 'StudentClassID', 'ID');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<Invoice, $this> */
    public function invoices()
    {
        return $this->hasMany(Invoice::class, 'StudentClassID', 'ID');
    }

    /**
     * The course number in a search box (Founder 2026-11-16): staff see 「課程 004635」 on every screen and slip, so typing
     * `4635`, `004635`, `#4635` or `課程 004635` finds that contract. Null when the text is not a course number.
     */
    public static function idFromSearch(?string $term): ?int
    {
        return preg_match('/\A\s*(?:課程)?\s*#?\s*0*([1-9]\d{0,7})\s*\z/u', (string) $term, $m) === 1 ? (int) $m[1] : null;
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<StudentClassPricingAmendment, $this> */
    public function pricingAmendments()
    {
        return $this->hasMany(StudentClassPricingAmendment::class, 'student_class_id', 'ID');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<PaymentReport, $this> */
    public function paymentReports()
    {
        return $this->hasMany(PaymentReport::class, 'StudentClassID', 'ID');
    }

    /**
     * #5776: the campus this course is taught at: its teaching_campus_id, else the student's (billing) campus.
     * Billing, invoices, revenue and the parent portal stay on the student's campus; do not use this for them.
     */
    public function teachingCampusId(): int
    {
        $own = (int) ($this->getAttribute('teaching_campus_id') ?? 0);

        return $own > 0 ? $own : (int) (DB::table('Student')->where('id', (int) $this->getAttribute('StudentID'))->value('CampusID') ?? 0);
    }

    /** #5855: TeachingCampus::listCampusSql() as a scalar subquery for queries on this table without joins. */
    public static function listCampusSubquery(): string
    {
        return '(SELECT ' . \App\Support\TeachingCampus::listCampusSql('lc_room.campus_id', 'lc_student.CampusID')
            . ' FROM Student lc_student LEFT JOIN rooms lc_room ON lc_room.id = StudentClass.room_id'
            . ' WHERE lc_student.id = StudentClass.StudentID)';
    }

    /** #5776: the same rule in SQL for queries joining StudentClass ($course) and Student ($student). */
    public static function teachingCampusSql(string $course = 'sc', string $student = 'st'): string
    {
        if (!preg_match('/^\w+$/', $course) || !preg_match('/^\w+$/', $student)) {
            throw new \InvalidArgumentException('teachingCampusSql takes table aliases only');
        }

        return "COALESCE({$course}.teaching_campus_id, {$student}.CampusID)";
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<Room, $this> */
    public function room()
    {
        return $this->belongsTo(Room::class, 'room_id', 'id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<CoursePackage, $this> */
    public function coursePackage()
    {
        return $this->belongsTo(CoursePackage::class, 'PackageID', 'id');
    }

    public function isPartOfPackage(): bool
    {
        $packageId = (int) ($this->getAttribute('PackageID') ?? 0);
        return $packageId > 0;
    }

    /**
     * The contract's current Charge for a count-mode, non-package course. Charge already follows rate and
     * count edits, keeps renewal discounts and session_charge deltas, so an issued bill that still equals it is
     * not flagged. Null for every other course. Read-only (#4115).
     */
    public function currentContractCharge(): ?int
    {
        if ((string) ($this->ScheduleMode ?? 'count') !== 'count' || $this->isPartOfPackage()) {
            return null;
        }

        return max(0, (int) ($this->Charge ?? 0));
    }

    /** What Rate multiplies: TotalHours when rate_unit is hour, else SessionCount. */
    public function pricedQuantity(): int
    {
        return (string) $this->rate_unit === 'hour' ? (int) $this->TotalHours : (int) ($this->SessionCount ?? 0);
    }

    /** Rate x pricedQuantity(): the base Charge is compared with (G-009). */
    public function rateTimesQuantity(): int
    {
        return (int) round((float) ($this->Rate ?? 0) * $this->pricedQuantity());
    }

    /**
     * Non-financial effective-paid predicate for display, alerts, dunning, and notifications.
     *
     * A course is effectively paid if:
     * 1. StudentClass.Paid == 1 (explicit course-level paid flag)
     * 2. OR it belongs to a CoursePackage whose billing is settled (CoursePackage.paid == true).
     *
     * @param CoursePackage|null $package Optional preloaded or caller-supplied package instance
     * @param bool|null $rawPaidFlag Optional override for raw Paid flag
     * @return bool
     */
    public function isEffectivelyPaid(?CoursePackage $package = null, ?bool $rawPaidFlag = null): bool
    {
        $paid = $rawPaidFlag !== null ? $rawPaidFlag : ((int) ($this->Paid ?? 0) === 1);
        if ($paid) {
            return true;
        }

        if (!$this->isPartOfPackage()) {
            return false;
        }

        if ($package !== null) {
            return (bool) ($package->paid ?? false);
        }

        if ($this->relationLoaded('coursePackage')) {
            return (bool) ($this->coursePackage->paid ?? false);
        }

        $packageId = (int) ($this->getAttribute('PackageID') ?? 0);
        if ($packageId <= 0) {
            return false;
        }

        return CoursePackage::query()->where('id', $packageId)->where('paid', true)->exists();
    }

    /**
     * in-app #428: a trial records its fee by payment date alone and never gets an invoice by design, so its paid
     * flag is not legacy data to verify (no 需核對). Only a trial that actually carries the date qualifies: the
     * course's own Paid=1 needs ClassType=trial and PayDate; a paid state derived from the package needs the
     * package's class_type=trial and paid_at (a regular course bound to a trial package follows the package).
     * Shared by the course list, the tuition alerts and the accounting ledger so they cannot drift.
     * #4339 review: the package is read only when it belongs to this course's own student and campus (same owner rule as
     * BillingPayableResolver::validPaymentEvidence), so a stale PackageID to another student's or campus's package never
     * clears 需核對 with foreign billing metadata.
     */
    public function isTrialFeeRecordedByDate(?CoursePackage $package = null): bool
    {
        if ((int) ($this->Paid ?? 0) === 1) {
            return strtolower(trim((string) ($this->ClassType ?? ''))) === 'trial'
                && trim((string) ($this->PayDate ?? '')) !== '';
        }
        if (!$this->isPartOfPackage()) {
            return false;
        }
        $package ??= $this->coursePackage;
        $campusId = $this->student?->CampusID;

        return $package !== null && (int) $package->id === (int) $this->PackageID
            && (int) $package->student_id === (int) $this->StudentID
            && $campusId !== null && (int) $package->campus_id === (int) $campusId
            && $package->isTrialFeeRecordedByDate();
    }

    /**
     * Contract Charge after its Rate or quantity changes: Rate × quantity, keeping the manual delta
     * (old Charge − old base) only when the course has per-lesson session_charge adjustments (#798).
     * Shared by course edit and 調整合約總堂數 so the two writers agree (in-app #472). Null = leave Charge as is.
     */
    public static function chargeAfterChange(int $classId, int $oldCharge, int $oldBase, int $newBase, ?self $before = null): ?int
    {
        if ($newBase <= 0) {
            return null;
        }
        $hasAdjustments = DB::table('ClassSession')->where('StudentClassID', $classId)->whereNotNull('session_charge')->exists();

        // #6879: Charge - base also holds the exact-hours adjustment of an hourly contract; one now priced per lesson
        // drops it. (Without adjustments Charge restarts from the base and HourlyContractHours works it out again.)
        $row = DB::table('StudentClass')->where('ID', $classId)->first(['actual_hours_adjustment', 'rate_unit']);
        $leftHourly = (string) ($row->rate_unit ?? '') !== 'hour' ? (int) ($row->actual_hours_adjustment ?? 0) : 0;
        // A removed lesson's editor delta and its hourly compensation must leave together.
        // Read the previous contract under the writer's lock, before the new unit replaces the old pricing evidence.
        if ($hasAdjustments && $before && (int) $before->ID === $classId && $before->rate_unit === 'hour' && ($row->rate_unit ?? '') !== 'hour') {
            $state = app(\App\Services\Billing\HourlyContractHours::class)->forCourses([$before])[$classId] ?? null;
            if ($state !== null && !$state['review'] && !$state['locked']) {
                $leftHourly = $state['stored_adjustment'] + $state['excluded_editor_delta'];
            }
        }

        return max(0, $newBase + ($hasAdjustments ? $oldCharge - $oldBase - $leftHourly : 0));
    }

    /**
     * In-app #440 (Founder 2026-10-29, option A): a plain pause (Stop=1, no close reason) of a contract that never started is
     * not owed while paused and is listed again on resume. "Never started" = no payment (Paid flag, bill or payment report), no
     * session other than a cancelled or on-leave one (held or scheduled; in-app #654, Founder 2026-12-09: leave is not a lesson taught) and no observed taught lesson (legacy sign-ins, orphan assessments). In-app #599: a monthly (ScheduleMode=date) contract closed as
     * settled_pending that never started is treated the same. Every other closed contract and shared-package
     * members keep the F7 S3a rule (the package carries the obligation). One batch rule for every list that shows owed money.
     *
     * @param int[] $courseIds
     * @return array<int, true> course id => true
     */
    public static function unstartedPauseIds(array $courseIds): array
    {
        $courseIds = array_values(array_unique(array_filter(array_map('intval', $courseIds), fn (int $id) => $id > 0)));
        if ($courseIds === []) {
            return [];
        }
        $paused = static::query()->whereIn('ID', $courseIds)->where('Stop', 1)->where('Paid', '!=', 1)
            // In-app #599 (Founder 2026-11-26): a MONTHLY contract closed as 待核對 that never started is the same case. The list
            // showed its contract price as owed while 登記收款 computed NT$0 for the period and refused every amount.
            // Count-mode closures keep the F7 S3a rule (登記收款 still accepts money on them).
            ->where(fn ($q) => $q->whereNull('closed_reason')->orWhere('closed_reason', '')
                ->orWhere(fn ($m) => $m->where('closed_reason', 'settled_pending')->where('ScheduleMode', 'date')))
            ->where(fn ($q) => $q->whereNull('PackageID')->orWhere('PackageID', '<=', 0))
            ->pluck('ID')->map(fn ($id) => (int) $id)->all();
        $ids = array_fill_keys($paused, true);
        if ($ids === []) {
            return [];
        }
        $started = array_merge(
            DB::table('Invoice')->whereIn('StudentClassID', $paused)->where(fn ($q) => $q->whereNull('Status')->orWhere('Status', '!=', 'void'))->pluck('StudentClassID')->all(),
            DB::table('payment_reports')->whereIn('StudentClassID', $paused)->whereIn('status', ['pending', 'confirmed'])->pluck('StudentClassID')->all(),
            DB::table('ClassSession')->whereIn('StudentClassID', $paused)->whereRaw("LOWER(COALESCE(Status, '')) NOT IN ('cancelled', 'leave')")->pluck('StudentClassID')->all(), // #6071: a lesson on leave was not taught
        );
        foreach ($started as $id) {
            unset($ids[(int) $id]);
        }
        // Taught lessons that never got a ClassSession link (legacy sign-ins, approved orphan assessments) are usage too: the same
        // authoritative evidence the deduction count reads (SessionDeductionService::batchObservedUsedSessions).
        foreach (\App\Services\SessionDeductionService::batchObservedUsedSessions(array_keys($ids)) as $id => $used) {
            if ((int) $used > 0) {
                unset($ids[(int) $id]);
            }
        }

        return $ids;
    }

    public function isUnstartedPause(): bool
    {
        return isset(self::unstartedPauseIds([(int) $this->getKey()])[(int) $this->getKey()]);
    }

    /**
     * Courses a teacher may see: their own, plus ones they cover through a substitute schedule or makeup
     * (the student-classes list scope; also the teacher's duplicate-course pre-check, in-app #427).
     */
    public function scopeVisibleToTeacher($query, int $teacherId)
    {
        return $query->where(function ($q) use ($teacherId) {
            $q->where('TeacherID', $teacherId)
                ->orWhereExists(function ($sub) use ($teacherId) {
                    $sub->select(DB::raw(1))
                        ->from('schedules')
                        ->whereColumn('schedules.student_course_id', 'StudentClass.ID')
                        ->where('schedules.teacher_id', $teacherId)
                        ->where('schedules.status', 'scheduled')
                        ->whereNotNull('schedules.original_schedule_id');
                });
            \App\Services\SubstituteScheduleService::orWhereTeachesMakeup($q, 'StudentClass.ID', $teacherId);
        });
    }

    /**
     * F8 authority: a course holds its WEEKLY TEMPLATE seat iff Stop=0 and it is not a
     * used-up count course. Concrete ClassSession rows are NOT governed by this rule.
     */
    public function scopeHoldsTemplateSeat($query)
    {
        return self::applyHoldsTemplateSeat($query, $this->getTable());
    }

    /** Same rule for DB::table('StudentClass as sc') builders; pass the alias. */
    public static function applyHoldsTemplateSeat($query, string $alias)
    {
        return $query->where("$alias.Stop", 0)->where(function ($q) use ($alias) {
            $q->whereNull("$alias.ScheduleMode")
                ->orWhere("$alias.ScheduleMode", '!=', 'count')
                ->orWhereNull("$alias.RemainingSessions")
                ->orWhere("$alias.RemainingSessions", '>', 0)
                // A full-pool contract may have attended lessons from before the pool was
                // created. A course recount includes those lessons and can hit its cap while
                // shared credit is still available. Never borrow another student's balance.
                ->orWhereExists(function ($pool) use ($alias) {
                    $pool->selectRaw('1')->from('course_packages as seat_pool')
                        ->join('Student as seat_owner', 'seat_owner.id', '=', 'seat_pool.student_id')
                        ->whereColumn('seat_pool.id', "$alias.PackageID")
                        ->whereColumn('seat_pool.student_id', "$alias.StudentID")
                        ->whereColumn('seat_pool.campus_id', 'seat_owner.CampusID')
                        ->whereColumn('seat_pool.total_sessions', "$alias.SessionCount")
                        ->where("$alias.deduction_basis", 'fixed_session')
                        ->where('seat_pool.billing_mode', 'count')->where('seat_pool.enabled', 1)
                        ->where('seat_pool.stop', 0)->where('seat_pool.remaining_sessions', '>', 0);
                });
        });
    }

    /** Days without a live lesson after which a count course stops holding its weekly slot at other campuses. */
    public const IDLE_SEAT_RELEASE_DAYS = 30;

    /**
     * #5588 B3 (Founder 2026-12-08, option 1): a count course with lessons left but no live lesson in the last
     * IDLE_SEAT_RELEASE_DAYS days (and started before then) no longer blocks its teacher's weekly slot at another
     * campus; booking the student again schedules lessons, which hold the slot again. Same-campus seats are unchanged.
     */
    public static function applyNotIdleCountSeat($query, string $alias)
    {
        $cutoff = \Carbon\Carbon::today()->subDays(self::IDLE_SEAT_RELEASE_DAYS)->toDateString();

        return $query->where(function ($q) use ($alias, $cutoff) {
            $q->whereNull("$alias.ScheduleMode")
                ->orWhere("$alias.ScheduleMode", '!=', 'count')
                ->orWhereNull("$alias.StartDate")
                ->orWhere("$alias.StartDate", '>=', $cutoff)
                ->orWhereExists(fn ($live) => $live->select(DB::raw(1))->from('ClassSession as idle_cs')
                    ->whereColumn('idle_cs.StudentClassID', "$alias.ID")
                    ->where('idle_cs.SessionDate', '>=', $cutoff)
                    ->whereNotIn('idle_cs.Status', \App\Support\SessionStatus::futureReservationExclusionStatuses()));
        });
    }

    /**
     * Scope a query to only include courses that are effectively paid.
     * Paid=1 OR belongs to a settled CoursePackage (paid=1).
     */
    public function scopeEffectivelyPaid($query)
    {
        return $query->where(function ($q) {
            $q->where($this->qualifyColumn('Paid'), 1)
              ->orWhere(function ($q2) {
                  $q2->whereNotNull($this->qualifyColumn('PackageID'))
                     ->where($this->qualifyColumn('PackageID'), '>', 0)
                     ->whereExists(function ($sub) {
                         $sub->select(DB::raw(1))
                             ->from('course_packages')
                             ->whereColumn('course_packages.id', $this->qualifyColumn('PackageID'))
                             ->where('course_packages.paid', 1);
                     });
              });
        });
    }

    /**
     * Scope a query to only include courses that are effectively unpaid for dunning/reminders.
     * Paid!=1 AND does NOT belong to a settled CoursePackage (paid=1).
     */
    public function scopeEffectivelyUnpaid($query)
    {
        return $query->where(function ($q) {
            $q->where($this->qualifyColumn('Paid'), 0)
              ->orWhereNull($this->qualifyColumn('Paid'));
        })->where(function ($q) {
            $q->whereNull($this->qualifyColumn('PackageID'))
              ->orWhere($this->qualifyColumn('PackageID'), '<=', 0)
              ->orWhereNotExists(function ($sub) {
                  $sub->select(DB::raw(1))
                      ->from('course_packages')
                      ->whereColumn('course_packages.id', $this->qualifyColumn('PackageID'))
                      ->where('course_packages.paid', 1);
              });
        });
    }

    /**
     * Display-path "fully paid" predicate (R94 / DIRECTOR_PAYMENT_ALERT_RULES).
     *
     * Paid flag OR invoice amounts covering charge. Deliberately amount-based —
     * never treat "any payment exists" as paid (that would collapse partial).
     * Not the dunning *inclusion* rule (which may still key off Paid==1 only).
     */
    public static function isFullyPaid(bool $rawPaidFlag, int $paidAmount, int $charge): bool
    {
        return $rawPaidFlag || ($charge > 0 && $paidAmount >= $charge);
    }

    /**
     * Instance wrapper: use this course's Paid flag with a caller-supplied invoice sum.
     */
    public function isFullyPaidWithInvoiceAmount(int $paidAmount, ?int $charge = null): bool
    {
        $charge ??= (int) ($this->Charge ?? 0);

        return self::isFullyPaid($this->isEffectivelyPaid(), $paidAmount, $charge);
    }

    /**
     * 取得「某堂課當日」的標準時長（分鐘）。
     * 先查 duration1~duration6 對應 ISO weekday；否則 fallback 到 SessionDuration。
     * 供單堂時間調整時的費率換算使用（per-day > contract default）。
     *
     * @param  int  $isoWeekday 1=Mon ... 7=Sun
     */
    public function resolveSessionDurationForWeekday(int $isoWeekday): int
    {
        $map = [
            ['week1', 'duration1'], ['week2', 'duration2'], ['week3', 'duration3'],
            ['week4', 'duration4'], ['week5', 'duration5'], ['week6', 'duration6'],
        ];
        foreach ($map as [$wf, $df]) {
            if ((int) ($this->{$wf} ?? 0) === $isoWeekday) {
                $dur = (int) ($this->{$df} ?? 0);
                if ($dur >= 30) {
                    return $dur;
                }
            }
        }
        $fallback = (int) ($this->SessionDuration ?? 0);
        return $fallback > 0 ? $fallback : 0;
    }

    /**
     * #613 A1：契約「每堂標準分鐘」。分鐘制扣堂以此把分鐘換算為堂數顯示值。
     * 來源優先序：SessionDuration（契約預設）→ 60（無資料時的安全 fallback）。
     * 變動時長課（duration1..6 不一）仍以契約 SessionDuration 為準，差異由人工複核。
     */
    public const DEFAULT_SESSION_MINUTES = 60;

    public function perSessionMinutes(): int
    {
        $dur = (int) ($this->SessionDuration ?? 0);
        return $dur >= 1 ? $dur : self::DEFAULT_SESSION_MINUTES;
    }

    /**
     * Always read a concrete basis, never null.
     *
     * The column has a DB-level default, but a null can still be observed: on a
     * model instance that has not been refreshed since insert, and on any row
     * written during a rolling deploy before the migration landed. Both must read
     * as fixed_session — the fail-safe direction, since fixed_session is exactly
     * today's behaviour.
     */
    public function getDeductionBasisAttribute(mixed $value): string
    {
        return ($value === null || $value === '') ? DeductionBasis::FIXED_SESSION : (string) $value;
    }

    /**
     * RFC_NONSTANDARD_SESSION_DURATION_BILLING D2 — is this course opted in to
     * consuming entitlement by actual clock duration?
     */
    public function isActualDurationBasis(): bool
    {
        return $this->deduction_basis === DeductionBasis::ACTUAL_DURATION;
    }

    /**
     * This course's persisted standard billing unit, in minutes. Returns null when
     * unset — deliberately WITHOUT falling back to SessionDuration or any house
     * default (RFC §10 A1): the value must have been resolved and persisted at
     * opt-in time, so a missing one means "this course was never set up for
     * actual-duration billing" and callers must fail closed rather than guess.
     */
    public function resolvedStandardLessonMinutes(): ?int
    {
        $minutes = $this->standard_lesson_minutes;

        return ($minutes !== null && (int) $minutes >= 1) ? (int) $minutes : null;
    }

    /**
     * Has any entitlement already been consumed on this course?
     *
     * Once true, the billing contract (standard_lesson_minutes / deduction_basis /
     * purchased units) is frozen: entitlement is still derived as
     * SessionCount x standard_lesson_minutes, so changing any of them would
     * retroactively reinterpret every deduction already recorded.
     */
    public function hasDeductionHistory(): bool
    {
        return SessionDeductionLedger::query()
            ->where('student_class_id', $this->getKey())
            ->exists();
    }

    /** Human-readable subject for UI / slips (Subject 欄位或 SubjectID 對照). */
    /** @param array<int, string|null>|null $subjectNames Optional request-scoped lookup, including legacy BaseData fallback. */
    public function displaySubjectName(?array $subjectNames = null): string
    {
        $subject = $this->getAttribute('Subject');
        if ($subject !== null && $subject !== '') {
            return (string) $subject;
        }
        $id = (int) ($this->SubjectID ?? 0);
        if ($id <= 0) {
            return '課程';
        }

        if ($subjectNames !== null) {
            return (string) ($subjectNames[$id] ?? '課程');
        }

        // Loop callers (lists, sort comparators) hit this per row: one lookup per subject id, not per course.
        // Array store is per-process (fresh per request/test); 60s TTL bounds staleness in queue workers.
        return (string) Cache::store('array')->remember("subject_display_name:{$id}", 60, fn () => DB::table('Subject')->where('id', $id)->value('Subject_Name')
            ?? DB::table('BaseData')->where('Name', '課程')->where('id', $id)->value('Val')
            ?? '課程');
    }
}
