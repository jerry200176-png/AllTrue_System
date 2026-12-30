<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\PackageSessionLedger;
use App\Models\StudentClass;
use App\Support\DeadlockRetry;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PackageDeductionService
{
    private const GROUP_TYPES = ['one_on_two', 'one_on_three', 'one_on_many', 'tutoring'];

    /**
     * Record a deduction (-1) in the package ledger.
     *
     * Idempotency is net-based, like SessionDeductionService (#1338): a session is debited
     * only while its package net is not already negative, so undo + re-attend debits again
     * (#4275). Each cycle gets its own reason code (attendance, attendance#2, ...) to satisfy
     * the unique key (package_id, class_session_id, reason) without a schema change.
     *
     * @return bool true if a new row was written
     */
    public static function deductForSession(
        int $packageId,
        int $studentClassId,
        ?int $classSessionId,
        string $reason = 'attendance',
        ?int $recordedBy = null,
        ?string $note = null,
        ?string $requestId = null
    ): bool {
        if (!$classSessionId || $classSessionId <= 0) {
            return self::writeLedgerRow($packageId, $studentClassId, null, -1, $reason, $recordedBy, $note, $requestId);
        }

        return (bool) DB::transaction(function () use ($packageId, $studentClassId, $classSessionId, $reason, $recordedBy, $note, $requestId) {
            self::lockPackage($packageId);
            if (self::sessionNet($packageId, $classSessionId) < 0) {
                return false;
            }

            return self::writeLedgerRow(
                $packageId, $studentClassId, $classSessionId, -1,
                self::cycleReason($packageId, $classSessionId, $reason), $recordedBy, $note, $requestId
            );
        }, DeadlockRetry::ATTEMPTS);
    }

    /**
     * Record a reverse (+1) in the package ledger.
     * Net-based: only a session whose package net is negative (debited) is credited back.
     *
     * @return bool true if a new row was written
     */
    public static function reverseForSession(
        int $packageId,
        int $studentClassId,
        ?int $classSessionId,
        string $reason = 'retro_leave',
        ?int $recordedBy = null,
        ?string $note = null,
        ?string $requestId = null
    ): bool {
        if (!$classSessionId || $classSessionId <= 0) {
            return self::writeLedgerRow($packageId, $studentClassId, null, 1, $reason, $recordedBy, $note, $requestId);
        }

        return (bool) DB::transaction(function () use ($packageId, $studentClassId, $classSessionId, $reason, $recordedBy, $note, $requestId) {
            self::lockPackage($packageId);
            if (self::sessionNet($packageId, $classSessionId) >= 0) {
                return false;
            }

            return self::writeLedgerRow(
                $packageId, $studentClassId, $classSessionId, 1,
                self::cycleReason($packageId, $classSessionId, $reason), $recordedBy, $note, $requestId
            );
        }, DeadlockRetry::ATTEMPTS);
    }

    private static function writeLedgerRow(
        int $packageId,
        int $studentClassId,
        ?int $classSessionId,
        int $delta,
        string $reason,
        ?int $recordedBy,
        ?string $note,
        ?string $requestId
    ): bool {
        try {
            PackageSessionLedger::create([
                'package_id'       => $packageId,
                'student_class_id' => $studentClassId,
                'class_session_id' => $classSessionId,
                'delta'            => $delta,
                'reason'           => $reason,
                'recorded_by'      => $recordedBy,
                'note'             => $note,
                'request_id'       => $requestId,
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            if (str_contains($e->getMessage(), 'Duplicate entry') || str_contains($e->getMessage(), 'UNIQUE constraint')) {
                // Per-cycle reasons make a duplicate unexpected: a concurrent write saw the same net. Leave a trace.
                Log::warning('PackageLedger duplicate write skipped', [
                    'package_id' => $packageId, 'class_session_id' => $classSessionId, 'delta' => $delta, 'reason' => $reason,
                ]);
                return false;
            }
            throw $e;
        }

        return true;
    }

    /**
     * Serialize package ledger writers. The ledger reads after it go through currentLedger(), because under
     * REPEATABLE READ a caller whose outer transaction already read before this lock keeps that older snapshot (#4454).
     */
    private static function lockPackage(int $packageId): void
    {
        CoursePackage::query()->whereKey($packageId)->lockForUpdate()->first();
    }

    /**
     * The package's ledger rows as last committed (plus own writes): a locking read, not the caller's snapshot (#4454). On
     * package_id alone, so it locks this package's index range, never a class_session_id range other packages share.
     * Sort by id in PHP rather than SQL ORDER BY id: MySQL can choose a PRIMARY scan to satisfy ORDER BY id on a small
     * table, locking unrelated packages' uncommitted ledger rows (1205 in PackageSlotCurrentReadTest).
     */
    private static function currentLedger(int $packageId): Collection
    {
        return DB::table('package_session_ledger')->where('package_id', $packageId)->sharedLock()
            ->get(['id', 'class_session_id', 'delta', 'reason'])
            ->sortBy('id')
            ->values();
    }

    /** Whether non-retime ledger rows leave an active package seed (either net < 0 or an un-reset slot_seed marker). */
    private static function hasActivePackageSeedRows(Collection $nonRetimeRows): bool
    {
        $net = 0;
        $seedActive = false;
        foreach ($nonRetimeRows as $row) {
            $reason = (string) $row->reason;
            if ((int) $row->delta === 0 && preg_match('/^seed_reset(#\d+)?$/', $reason) === 1) {
                $net = 0;
                $seedActive = false;
                continue;
            }
            if ((int) $row->delta === 0 && preg_match('/^slot_seed(#\d+)?$/', $reason) === 1) {
                $seedActive = true;
                continue;
            }
            $net += (int) $row->delta;
        }

        return $net < 0 || $seedActive;
    }

    private static function hasActivePackageSeed(int $packageId, int $classSessionId): bool
    {
        $rows = self::currentLedger($packageId)
            ->where('class_session_id', $classSessionId)
            ->reject(fn ($row) => preg_match('/^retime(#\d+)?$/', (string) $row->reason) === 1);

        return self::hasActivePackageSeedRows($rows);
    }

    /**
     * #6687: when a deduplicated group-slot package creation seed (no course- or package-ledger rows of its own)
     * transitions from attended/late to absent/completed, persist a zero-delta slot_seed marker so it retains
     * handoff eligibility if the carrier is later cancelled (and is cleared by seed_reset if reset to scheduled).
     */
    public static function preserveDeduplicatedSeedCharge(
        int $packageId,
        int $studentClassId,
        int $classSessionId,
        ?int $recordedBy = null
    ): void {
        if ($packageId <= 0 || $studentClassId <= 0 || $classSessionId <= 0) {
            return;
        }

        DB::transaction(function () use ($packageId, $studentClassId, $classSessionId, $recordedBy) {
            self::lockPackage($packageId);
            $slot = self::groupSlot($packageId, $classSessionId);
            if ($slot === null || self::slotNet($packageId, $slot, null, true) >= 0) {
                return;
            }
            $courseEvents = DB::table('session_deduction_ledger')
                ->where('student_class_id', $studentClassId)
                ->where('class_session_id', $classSessionId)
                ->sharedLock()
                ->count();
            if ($courseEvents > 0) {
                return;
            }
            $nonRetime = self::currentLedger($packageId)
                ->where('class_session_id', $classSessionId)
                ->reject(fn ($row) => preg_match('/^retime(#\d+)?$/', (string) $row->reason) === 1);
            if ($nonRetime->isNotEmpty()) {
                return;
            }
            self::writeLedgerRow(
                $packageId,
                $studentClassId,
                $classSessionId,
                0,
                self::cycleReason($packageId, $classSessionId, 'slot_seed'),
                $recordedBy,
                '團班同時段未扣堂種子保留可移交計費資格（#6687）',
                null
            );
        }, DeadlockRetry::ATTEMPTS);
    }

    /**
     * Read current committed member StudentClass IDs in ascending ID order BEFORE acquiring lockPackage($packageId),
     * matching the codebase's StudentClass -> course_packages lock order (#3908, #6687).
     *
     * @return list<int>
     */
    private static function currentMemberIds(int $packageId): array
    {
        return DB::table('StudentClass')
            ->where('PackageID', $packageId)
            ->orderBy('ID')
            ->sharedLock()
            ->pluck('ID')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private static function recordRetimedSeedResetIfNeeded(
        int $packageId,
        int $studentClassId,
        int $classSessionId,
        ?int $recordedBy,
        ?string $note
    ): void {
        if (!self::hasActivePackageSeed($packageId, $classSessionId)) {
            return;
        }
        self::writeLedgerRow(
            $packageId,
            $studentClassId,
            $classSessionId,
            0,
            self::cycleReason($packageId, $classSessionId, 'seed_reset'),
            $recordedBy,
            $note ?? '純方案扣堂已重設（解除改時段前種子狀態）',
            null
        );
    }

    /** Package ledger net for one session: negative = debited. */
    private static function sessionNet(int $packageId, int $classSessionId): int
    {
        return (int) self::currentLedger($packageId)->where('class_session_id', $classSessionId)->sum('delta');
    }

    /** First unused reason for this session: $reason, then $reason#2, $reason#3, ... */
    private static function cycleReason(int $packageId, int $classSessionId, string $reason): string
    {
        $used = array_flip(self::currentLedger($packageId)->where('class_session_id', $classSessionId)
            ->pluck('reason')
            ->map(fn ($r) => (string) $r)
            ->all());
        $candidate = $reason;
        for ($n = 2; isset($used[$candidate]); $n++) {
            $suffix = '#' . $n;
            $candidate = substr($reason, 0, 64 - strlen($suffix)) . $suffix;
        }

        return $candidate;
    }

    /**
     * Recompute and persist the package counters from ledger.
     */
    public static function recomputeCounters(int $packageId): void
    {
        DB::transaction(function () use ($packageId) {
            $pkg = CoursePackage::lockForUpdate()->find($packageId);
            if (!$pkg) {
                return;
            }

            $pkg->recomputeCounters(true); // current ledger read, as above (#4454)
        });
    }

    /**
     * Called by SessionDeductionService hooks: if the StudentClass belongs to
     * a package, also write a package ledger entry and recompute.
     *
     * FR-003 — Group class deduplication:
     * In 一對三 / group packages, each member has its own ClassSession row per shared lesson.
     * Without dedup, one group lesson attended by 3 students would write 3 ledger -1 rows
     * (over-deduction), draining the shared pool at 3x the correct rate.
     * Strategy (ClassPass / Gympass "1 credit per group session" model):
     *   A (SessionDate, HH:MM) slot is debited once (deductUnderSlotRule). Deduct skips when the
     *   slot's package net is already negative (net, so a slot credited back can be debited again,
     *   #4275); a reverse credits only a session that carries a debit. When reverting the carrier
     *   while another active charged member remains in the same slot, handOffGroupSlotDebit()
     *   transfers the single slot debit to that member before crediting the leaving session so the
     *   slot stays debited once and the cancelled/reverted lesson leaves no orphaned net debit.
     *   Different timeslots on the same day (e.g. Math 16:00 + English 18:00) remain independent
     *   deductions (risk-3 guard).
     */
    public static function syncFromStudentClassDeduction(
        int $studentClassId,
        ?int $classSessionId,
        string $eventType,
        string $source,
        ?int $createdBy = null,
        ?string $note = null,
        ?array $slotOverride = null
    ): void {
        $sc = StudentClass::where('ID', $studentClassId)->first();
        if (!$sc || !$sc->isPartOfPackage()) {
            return;
        }

        $packageId = (int) $sc->PackageID;
        if ($packageId <= 0) {
            return;
        }

        DB::transaction(function () use ($packageId, $studentClassId, $classSessionId, $eventType, $source, $createdBy, $note, $slotOverride) {
            $memberIds = ($eventType === 'reverse' && $classSessionId && $classSessionId > 0)
                ? self::currentMemberIds($packageId)
                : null;
            self::lockPackage($packageId);
            if ($eventType === 'deduct') {
                self::deductUnderSlotRule($packageId, $studentClassId, $classSessionId, $source, $createdBy, $note);
            } elseif ($eventType === 'reverse') {
                if ($classSessionId && $classSessionId > 0) {
                    self::handOffGroupSlotDebit($packageId, $classSessionId, $createdBy, $slotOverride, $memberIds);
                }
                self::reverseForSession($packageId, $studentClassId, $classSessionId, $source, $createdBy, $note);
                if ($classSessionId && $classSessionId > 0 && self::sessionNet($packageId, $classSessionId) >= 0) {
                    self::recordRetimedSeedResetIfNeeded($packageId, $studentClassId, $classSessionId, $createdBy, $note);
                }
            }

            self::recomputeCounters($packageId);
        }, DeadlockRetry::ATTEMPTS);
    }

    /**
     * #4470 / #687 / #688: credit a debit that exists only in the package (a lesson already taught when the package was
     * created, or a conversion): the course ledger never knew it, so SessionDeductionService::reverseForSession() has
     * nothing to reverse there. For a group slot (FR-003), handOffGroupSlotDebit() transfers the single slot debit to
     * any remaining active charged sibling before crediting this session; if none remains, credit returns to the pool.
     * Pass $slotOverride = ['YYYY-MM-DD', 'HH:MM'] when the caller has already moved the session to a new slot
     * (e.g. RescheduleSessionService) so handoff inspects the original slot (#6687). Idempotent.
     *
     * @param array{0: string, 1: string}|null $slotOverride
     */
    public static function reversePackageOnlyDebit(int $studentClassId, int $classSessionId, string $source,
        ?int $recordedBy = null, ?string $note = null, ?array $slotOverride = null): bool
    {
        $packageId = (int) StudentClass::where('ID', $studentClassId)->value('PackageID');
        if ($packageId <= 0) {
            return false;
        }

        return (bool) DB::transaction(function () use ($packageId, $studentClassId, $classSessionId, $source, $recordedBy, $note, $slotOverride) {
            $memberIds = self::currentMemberIds($packageId);
            self::lockPackage($packageId);
            if (self::sessionNet($packageId, $classSessionId) >= 0) {
                // If this package-only seed was previously zeroed only by a group-slot retime deduplication, record a
                // zero-delta reset marker so a genuine reset-to-scheduled is distinguished from absent-after-attended (#6687).
                self::recordRetimedSeedResetIfNeeded($packageId, $studentClassId, $classSessionId, $recordedBy, $note);

                return false;
            }
            self::handOffGroupSlotDebit($packageId, $classSessionId, $recordedBy, $slotOverride, $memberIds);
            if (!self::reverseForSession($packageId, $studentClassId, $classSessionId, $source, $recordedBy, $note)) {
                return false;
            }
            if (self::sessionNet($packageId, $classSessionId) >= 0) {
                // Reversing a handed-off debit on a previously retimed seed returns net to 0 while non-retime net is
                // still -1 ([attended -1, retime +1, slot_handoff -1, reverse +1]); clear the historical seed too (#6687).
                self::recordRetimedSeedResetIfNeeded($packageId, $studentClassId, $classSessionId, $recordedBy, $note);
            }
            self::recomputeCounters($packageId);

            return true;
        }, DeadlockRetry::ATTEMPTS);
    }

    /**
     * FR-003: before crediting a leaving carrier in a group slot, transfer the single slot debit to an active charged
     * sibling (if one exists and the rest of the slot is not already debited). Caller holds lockPackage($packageId).
     *
     * @param array{0: string, 1: string}|null $slotOverride
     * @param list<int>|null $memberIds Current member course IDs read before lockPackage()
     */
    private static function handOffGroupSlotDebit(
        int $packageId,
        int $leavingSessionId,
        ?int $recordedBy = null,
        ?array $slotOverride = null,
        ?array $memberIds = null
    ): void {
        $heir = self::slotDebitHeir($packageId, $leavingSessionId, $slotOverride, $memberIds);
        if ($heir !== null) {
            self::deductForSession(
                $packageId,
                (int) $heir->StudentClassID,
                (int) $heir->id,
                'slot_handoff',
                $recordedBy,
                '團班同時段扣堂移交仍在場成員（FR-003）'
            );
        }
    }

    /**
     * The lesson that takes over a leaving lesson's group-slot debit, or null when the credit returns to the pool. Read-only,
     * so a preview can tell the two apart. Caller holds lockPackage($packageId).
     *
     * @param array{0: string, 1: string}|null $slotOverride
     * @param list<int>|null $memberIds
     */
    public static function slotDebitHeir(int $packageId, int $leavingSessionId, ?array $slotOverride = null, ?array $memberIds = null): ?object
    {
        $slot = self::groupSlot($packageId, $leavingSessionId, $slotOverride);
        if ($slot === null || self::sessionNet($packageId, $leavingSessionId) >= 0) {
            return null;
        }
        // Current-state locking read: under REPEATABLE READ, a sibling reversed by a concurrent transaction after this
        // caller opened its snapshot must not be treated as still attended/charged. Active package seeds (un-reset),
        // attended/late lessons, and course-ledger-charged lessons may inherit the slot debit (#6687).
        $heir = self::chargedLessons($packageId, $slot, true, $memberIds)->first(
            static fn ($lesson): bool => (int) $lesson->id !== $leavingSessionId
                && in_array(strtolower((string) $lesson->Status), ['attended', 'completed', 'late', 'absent'], true)
                && (in_array(strtolower((string) $lesson->Status), ['attended', 'late'], true)
                    || (int) $lesson->course_net > 0
                    || (bool) $lesson->package_debit)
        );

        return $heir !== null && self::slotNet($packageId, $slot, $leavingSessionId, true) >= 0 ? $heir : null;
    }

    /** Whether another lesson now carries this lesson's group-slot debit, so debiting this one would charge the slot twice. */
    public static function slotChargedByAnother(int $packageId, int $classSessionId): bool
    {
        $slot = self::groupSlot($packageId, $classSessionId);

        return $slot !== null && self::slotNet($packageId, $slot, $classSessionId, true) < 0;
    }

    /**
     * FR-003: debit one charged lesson unless its group slot (SessionDate, HH:MM) is already debited; other packages debit
     * per lesson. Attendance and package creation both debit through here, so neither debits a slot twice (#4455).
     */
    public static function deductUnderSlotRule(int $packageId, int $studentClassId, ?int $classSessionId, string $reason = 'attendance',
        ?int $recordedBy = null, ?string $note = null, ?string $requestId = null): bool
    {
        return (bool) DB::transaction(function () use ($packageId, $studentClassId, $classSessionId, $reason, $recordedBy, $note, $requestId) {
            self::lockPackage($packageId);
            if (self::attendanceSlotDebited($packageId, $classSessionId)) {
                return false;
            }

            return self::deductForSession($packageId, $studentClassId, $classSessionId, $reason, $recordedBy, $note, $requestId);
        }, DeadlockRetry::ATTEMPTS);
    }

    /**
     * Whether the package ledger already knows this lesson (debited now or before), or its group slot carries the debit.
     * A lesson's own ledger rows travel with it; the slot is the one it will be in ($movingToHm when its time changes).
     */
    public static function isKnownLesson(int $packageId, int $classSessionId, ?string $movingToHm = null): bool
    {
        $ledger = self::currentLedger($packageId);

        return $ledger->where('class_session_id', $classSessionId)->isNotEmpty()
            || self::attendanceSlotDebited($packageId, $classSessionId, $movingToHm, $ledger);
    }

    /**
     * #4470 The writer already owns the package lock. A sibling can carry its debit to another
     * time without writing any new ledger row. Read the target and every nonzero carrier at the
     * same current point, including our own edits. A zero-net lesson contributes nothing at any time.
     *
     * @param Collection<int, \stdClass>|null $ledger
     */
    private static function attendanceSlotDebited(
        int $packageId,
        ?int $lessonId,
        ?string $movingToHm = null,
        ?Collection $ledger = null
    ): bool {
        if (!$lessonId || $lessonId < 0) {
            return false;
        }
        $type = DB::table('course_packages')->where('id', $packageId)->sharedLock()->value('class_type');
        if (!in_array($type, self::GROUP_TYPES, true)) {
            return false;
        }

        $net = [];
        foreach ($ledger ?? self::currentLedger($packageId) as $entry) {
            $id = (int) $entry->class_session_id;
            if ($id > 0) {
                $net[$id] = ($net[$id] ?? 0) + (int) $entry->delta;
            }
        }
        $net = array_filter($net);
        if (!$net) {
            return false;
        }

        // No reverse wait edge: another writer may hold a lesson and be waiting for this package.
        // Never skip a locked lesson or mix fresh ledger rows with the caller's earlier snapshot.
        $connection = DB::connection();
        $query = $connection->table('ClassSession')->whereIn('id', array_keys($net + [$lessonId => 0]));
        if ($connection instanceof MySqlConnection) {
            $query->forceIndex('PRIMARY')->lock($connection->isMaria() ? 'lock in share mode nowait' : 'for share nowait');
        } else {
            $query->sharedLock();
        }
        try {
            $slots = $query->get(['id', 'SessionDate', 'StartTimeHM'])->keyBy('id');
        } catch (QueryException $e) {
            // NOWAIT reports 3572 on MySQL and 1205 on MariaDB. Laravel retries SQLSTATE 40001
            // at the outermost transaction, so a partially written course debit cannot survive.
            if ($connection instanceof MySqlConnection && in_array((int) ($e->errorInfo[1] ?? 0), [3572, 1205], true)) {
                throw new \PDOException('Group lesson changed during attendance', 40001, $e);
            }
            throw $e;
        }

        $target = $slots->get($lessonId);
        if (!$target || empty($target->SessionDate) || empty($target->StartTimeHM)) {
            return false;
        }
        $time = $movingToHm ?? $target->StartTimeHM;
        $total = 0;
        foreach ($net as $id => $delta) {
            $sibling = $slots->get($id);
            if ($sibling && $sibling->SessionDate === $target->SessionDate && $sibling->StartTimeHM === $time) {
                $total += $delta;
            }
        }

        return $total < 0;
    }

    /**
     * FR-003 after a lesson moved from $oldStartHm on the same date (#4455); slots follow current times, so a carried debit
     * already counts at the new time. Carried: the old slot keeps one debit on a member still charged there, and the
     * carried debit is credited if the new slot is debited. Not carried: a lesson charged before this edit debits a new
     * slot without a debit (a lesson marked attended in this request is left to its attendance deduction). Idempotent.
     * Runs in the time edit's transaction after lockForRetime(), so its reads are newer than the package lock.
     */
    public static function reslotRetimedSession(int $classSessionId, string $oldStartHm, string $statusBefore, ?int $recordedBy = null): bool
    {
        $lesson = DB::table('ClassSession as c')->join('StudentClass as sc', 'sc.ID', '=', 'c.StudentClassID')
            ->where('c.id', $classSessionId)->first(['sc.ID as course_id', 'sc.PackageID as package_id']);
        $packageId = (int) ($lesson->package_id ?? 0);
        if ($packageId <= 0) {
            return false;
        }
        $courseId = (int) $lesson->course_id;

        return (bool) DB::transaction(function () use ($packageId, $courseId, $classSessionId, $oldStartHm, $statusBefore, $recordedBy) {
            self::lockPackage($packageId);
            $slot = self::groupSlot($packageId, $classSessionId);
            if ($slot === null || $slot[1] === $oldStartHm) {
                return false;
            }
            $note = '改時段：同一時段只扣一堂（FR-003）';
            $wrote = false;
            if (self::sessionNet($packageId, $classSessionId) < 0) {
                $oldSlot = [$slot[0], $oldStartHm];
                $heir = self::slotNet($packageId, $oldSlot) >= 0 ? self::chargedLessons($packageId, $oldSlot)->first() : null;
                if ($heir !== null) {
                    $wrote = self::deductForSession($packageId, (int) $heir->StudentClassID, (int) $heir->id, 'retime', $recordedBy, $note);
                }
                if (self::slotNet($packageId, $slot, $classSessionId) < 0) {
                    $wrote = self::reverseForSession($packageId, $courseId, $classSessionId, 'retime', $recordedBy, $note) || $wrote;
                }
            } elseif (self::slotNet($packageId, $slot, $classSessionId) >= 0) {
                $self = self::chargedLessons($packageId, $slot)->firstWhere('id', $classSessionId);
                if ($self !== null && (in_array(strtolower($statusBefore), ['attended', 'late'], true) || (int) $self->course_net > 0 || $self->package_debit)) {
                    $wrote = self::deductForSession($packageId, $courseId, $classSessionId, 'retime', $recordedBy, $note);
                }
            }
            if ($wrote) {
                self::recomputeCounters($packageId);
            }

            return $wrote;
        });
    }

    /**
     * Before a lesson's start time changes: lock the lesson, its course and then its package (the attendance order), with
     * locking reads only. Called before the transaction's first plain read, so the snapshot those reads take is newer than
     * the package lock (#4454) and the time edit commits together with reslotRetimedSession().
     */
    public static function lockForRetime(int $classSessionId): void
    {
        $packageId = (int) DB::table('ClassSession as c')->join('StudentClass as sc', 'sc.ID', '=', 'c.StudentClassID')
            ->where('c.id', $classSessionId)->lockForUpdate()->value('sc.PackageID');
        if ($packageId > 0) {
            self::lockPackage($packageId);
        }
    }

    /**
     * The package's member lessons charged in a slot, oldest first: a course-ledger debit in any status (completed via a
     * learning-record approval, absent after attended), or attended / late (package-only creation seeds). An uncharged
     * completed lesson is not counted (not decided). Pass $currentRead = true (with $memberIds read via
     * currentMemberIds() before lockPackage()) so REPEATABLE READ snapshots see newly bound members and latest states (#6687).
     *
     * @param array{0: string, 1: string} $slot
     * @param list<int>|null $memberIds
     */
    private static function chargedLessons(int $packageId, array $slot, bool $currentRead = false, ?array $memberIds = null): Collection
    {
        $memberIds ??= DB::table('StudentClass')->where('PackageID', $packageId)
            ->pluck('ID')->map(fn ($id) => (int) $id)->all();
        if ($memberIds === []) {
            return collect();
        }
        $sessionQuery = DB::table('ClassSession as c')
            ->whereIn('c.StudentClassID', $memberIds)
            ->where('c.SessionDate', $slot[0])
            ->where('c.StartTimeHM', $slot[1])
            ->orderBy('c.id');
        if ($currentRead) {
            $sessionQuery->sharedLock();
        }
        $rows = $sessionQuery->get(['c.id', 'c.StudentClassID', 'c.Status', 'c.Note']);
        if ($rows->isEmpty()) {
            return collect();
        }

        $sessionIds = $rows->pluck('id')->map(fn ($id) => (int) $id)->all();
        $courseQuery = DB::table('session_deduction_ledger')->whereIn('class_session_id', $sessionIds);
        if ($currentRead) {
            $courseQuery->sharedLock();
        }
        $courseByPair = $courseQuery->get(['student_class_id', 'class_session_id', 'event_type'])
            ->groupBy(static fn ($r): string => ((int) $r->student_class_id) . ':' . ((int) $r->class_session_id));

        $ledgerBySession = self::currentLedger($packageId)
            ->reject(fn ($row) => preg_match('/^retime(#\d+)?$/', (string) $row->reason) === 1)
            ->groupBy('class_session_id');
        $packageActiveSeed = $ledgerBySession->map(fn (Collection $items) => self::hasActivePackageSeedRows($items));

        return $rows->each(function ($l) use ($courseByPair, $packageActiveSeed, $ledgerBySession) {
            $events = $courseByPair->get(((int) $l->StudentClassID) . ':' . ((int) $l->id), collect());
            $l->course_events = $events->count();
            $l->course_net = (int) $events->sum(static fn ($e): int => $e->event_type === 'deduct' ? 1 : ($e->event_type === 'reverse' ? -1 : 0));
            $l->package_debit = (bool) ($packageActiveSeed[$l->id] ?? false);
            $l->had_package_events = $ledgerBySession->has($l->id);
        })->filter(fn ($l) => (int) $l->course_net > 0
            || $l->package_debit
            || ((int) $l->course_events === 0
                && !$l->had_package_events
                && in_array(strtolower((string) $l->Status), ['attended', 'late'], true)
                && trim((string) ($l->Note ?? '')) !== 'manual-match'))
            ->values();
    }

    /**
     * FR-003 — The (SessionDate, HH:MM) slot of $classSessionId when the package is a
     * group class (one_on_two / one_on_three / one_on_many / tutoring); null for 1:1 packages
     * (per-member deduction) or when the session has no slot. HH:MM (the StartTimeHM column),
     * because swipe and self-study lessons store seconds in StartTime.
     *
     * @param array{0: string, 1: string}|null $slotOverride
     * @return array{0: string, 1: string}|null
     */
    private static function groupSlot(int $packageId, ?int $classSessionId, ?array $slotOverride = null): ?array
    {
        if (!$classSessionId || $classSessionId <= 0) {
            return null;
        }

        $pkgClassType = (string) DB::table('course_packages')
            ->where('id', $packageId)
            ->value('class_type');

        if (!in_array($pkgClassType, self::GROUP_TYPES, true)) {
            return null;
        }

        if ($slotOverride !== null
            && trim((string) $slotOverride[0]) !== '' && trim((string) $slotOverride[1]) !== '') {
            return [(string) $slotOverride[0], (string) $slotOverride[1]];
        }

        $cs = DB::table('ClassSession')->where('id', $classSessionId)->first(['SessionDate', 'StartTimeHM']);
        if (!$cs || empty($cs->SessionDate) || empty($cs->StartTimeHM)) {
            return null;
        }

        return [(string) $cs->SessionDate, (string) $cs->StartTimeHM];
    }

    /**
     * Package ledger net of every session in the slot, optionally leaving one session out: negative = the slot is
     * debited. $currentRead also locks the lessons. Attendance uses attendanceSlotDebited() to avoid
     * waiting for a lesson while holding its package (#4454, #4470).
     *
     * @param array{0: string, 1: string} $slot
     */
    public static function slotNet(int $packageId, array $slot, ?int $exceptSessionId = null, bool $currentRead = false): int
    {
        $ledger = self::currentLedger($packageId)->whereNotNull('class_session_id');
        $ids = $ledger->pluck('class_session_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        if ($ids === []) {
            return 0;
        }
        $query = DB::table('ClassSession')->whereIn('id', $ids)
            ->where('SessionDate', $slot[0])->where('StartTimeHM', $slot[1]);
        if ($currentRead) {
            $query->sharedLock();
        }
        $inSlot = array_flip($query->pluck('id')->map(fn ($id) => (int) $id)->all());
        if ($exceptSessionId !== null) {
            unset($inSlot[$exceptSessionId]);
        }

        return (int) $ledger->filter(fn ($row) => isset($inSlot[(int) $row->class_session_id]))->sum('delta');
    }

    /**
     * FR-004 — Rebuild the entire ledger from ClassSession (source of truth).
     *
     * Stripe-style data-repair playbook: the canonical state is replayed from the
     * unforgeable event source (attended ClassSessions) rather than patched in-place.
     *
     * Deletes every existing ledger row for the package, then inserts exactly one -1
     * delta per unique (SessionDate, StartTime) slot across all member StudentClasses
     * marked attended or late. Group-class duplicates are collapsed at this step
     * so the rebuilt total equals the physical number of lessons taught.
     *
     * Idempotent: running rebuild twice produces identical ledger state.
     * Atomic: wrapped in a DB transaction; on failure, nothing persists.
     *
     * @return array{
     *   package_id: int,
     *   total_sessions: int,
     *   remaining_sessions: int,
     *   used_sessions: int,
     *   rebuilt_entries: int,
     *   deleted_entries: int,
     *   dry_run: bool,
     *   error?: string
     * }
     */
    public static function rebuildLedgerFromSessions(int $packageId, bool $dryRun = false): array
    {
        $pkg = CoursePackage::find($packageId);
        if (!$pkg) {
            return ['error' => 'Package not found', 'package_id' => $packageId];
        }

        // One attended slot per (SessionDate, HH:MM) of the member lessons. The real rebuild reads them under the package
        // lock (#5739), so a lesson marked attended through deductForSession() (same lock) cannot fall between read and write.
        $buildRows = static function () use ($packageId): array {
            $memberClassIds = StudentClass::where('PackageID', $packageId)
                ->pluck('ID')
                ->map(fn ($id) => (int) $id)
                ->all();

            $rebuiltRows = [];
            if (!empty($memberClassIds)) {
                // Group attended sessions by (SessionDate, HH:MM), the slot deductions use (#4470); pick the earliest id as
                // the representative class_session_id for the ledger row.
                $attended = ClassSession::whereIn('StudentClassID', $memberClassIds)
                    ->whereIn('Status', ['attended', 'late'])
                    // A swipe matched without a lesson is self-study. Its attendance alone never proves a charge.
                    // For these rows use the owning course's net debit, as the package under-debit audit does.
                    ->where(function ($query) {
                        $query->whereRaw("TRIM(COALESCE(Note, '')) <> ?", ['manual-match'])
                            ->orWhereExists(function ($ledger) {
                                $ledger->selectRaw('1')->from('session_deduction_ledger as d')
                                    ->whereColumn('d.class_session_id', 'ClassSession.id')
                                    ->whereColumn('d.student_class_id', 'ClassSession.StudentClassID')
                                    ->groupBy('d.class_session_id', 'd.student_class_id')
                                    ->havingRaw("IF(COUNT(d.minutes) = COUNT(*),
                                        SUM(CASE d.event_type WHEN 'deduct' THEN d.minutes WHEN 'reverse' THEN -d.minutes ELSE 0 END),
                                        SUM(CASE d.event_type WHEN 'deduct' THEN 1 WHEN 'reverse' THEN -1 ELSE 0 END)) > 0");
                            });
                    })
                    ->orderBy('id')
                    ->get(['id', 'StudentClassID', 'SessionDate', 'StartTimeHM']);

                $slotMap = [];
                foreach ($attended as $cs) {
                    $date = (string) ($cs->SessionDate ?? '');
                    $time = (string) ($cs->StartTimeHM ?? '');
                    if ($date === '' || $time === '') {
                        continue;
                    }
                    $key = $date . '|' . $time;
                    if (!isset($slotMap[$key])) {
                        $slotMap[$key] = [
                            'class_session_id' => (int) $cs->id,
                            'student_class_id' => (int) $cs->StudentClassID,
                        ];
                    }
                }
                $rebuiltRows = array_values($slotMap);
            }

            return $rebuiltRows;
        };

        $existingCount = PackageSessionLedger::where('package_id', $packageId)->count();

        if ($dryRun) {
            $rebuiltRows = $buildRows();
            $projectedNet = -1 * count($rebuiltRows);
            $projectedRemaining = max(0, (int) $pkg->total_sessions + $projectedNet);
            return [
                'package_id'         => (int) $pkg->id,
                'total_sessions'     => (int) $pkg->total_sessions,
                'remaining_sessions' => $projectedRemaining,
                'used_sessions'      => max(0, (int) $pkg->total_sessions - $projectedRemaining),
                'rebuilt_entries'    => count($rebuiltRows),
                'deleted_entries'    => $existingCount,
                'dry_run'            => true,
            ];
        }

        $rebuiltRows = DB::transaction(function () use ($packageId, $buildRows): array {
            // Member courses (ID order), then the package, the same order as deductForSession()/reverseForSession() and the
            // POP ledger repair (TD-102), so a rebuild and a deduction cannot deadlock. The package lock still comes before the
            // reads below, so a repair holding it at READ COMMITTED never sees new ledger rows land mid-check (#5739).
            StudentClass::where('PackageID', $packageId)->orderBy('ID')->lockForUpdate()->pluck('ID');
            $locked = CoursePackage::lockForUpdate()->find($packageId);
            $rebuiltRows = $buildRows();
            PackageSessionLedger::where('package_id', $packageId)->delete();

            foreach ($rebuiltRows as $row) {
                PackageSessionLedger::create([
                    'package_id'       => $packageId,
                    'student_class_id' => $row['student_class_id'],
                    'class_session_id' => $row['class_session_id'],
                    'delta'            => -1,
                    'reason'           => 'attended',
                    'recorded_by'      => null,
                    'note'             => 'rebuilt by PackageDeductionService::rebuildLedgerFromSessions',
                    'request_id'       => null,
                ]);
            }

            if ($locked) {
                $locked->recomputeCounters();
            }

            foreach (StudentClass::where('PackageID', $packageId)->get() as $sc) {
                $scNet = PackageSessionLedger::where('package_id', $packageId)
                    ->where('student_class_id', $sc->ID)
                    ->sum('delta');
                $sc->UsedSessions = max(0, abs((int) $scNet));
                $sc->RemainingSessions = max(0, (int) ($locked?->remaining_sessions ?? 0));
                $sc->save();
            }

            return $rebuiltRows;
        });

        $pkg->refresh();

        Log::info('PackageLedger rebuilt', [
            'package_id'         => $pkg->id,
            'total_sessions'     => $pkg->total_sessions,
            'remaining_sessions' => $pkg->remaining_sessions,
            'used_sessions'      => $pkg->used_sessions,
            'rebuilt_entries'    => count($rebuiltRows),
            'deleted_entries'    => $existingCount,
        ]);

        return [
            'package_id'         => (int) $pkg->id,
            'total_sessions'     => (int) $pkg->total_sessions,
            'remaining_sessions' => (int) $pkg->remaining_sessions,
            'used_sessions'      => (int) $pkg->used_sessions,
            'rebuilt_entries'    => count($rebuiltRows),
            'deleted_entries'    => $existingCount,
            'dry_run'            => false,
        ];
    }

    /**
     * Full recompute: recalculate from all ledger rows (for repair).
     * Also refreshes each member StudentClass.RemainingSessions for display compatibility.
     */
    public static function fullRecompute(int $packageId): array
    {
        $pkg = CoursePackage::find($packageId);
        if (!$pkg) {
            return ['error' => 'Package not found'];
        }

        DB::transaction(function () use ($pkg) {
            $pkg = CoursePackage::lockForUpdate()->find($pkg->id);
            $pkg->recomputeCounters();

            $memberClasses = StudentClass::where('PackageID', $pkg->id)->get();
            foreach ($memberClasses as $sc) {
                $scNet = PackageSessionLedger::where('package_id', $pkg->id)
                    ->where('student_class_id', $sc->ID)
                    ->sum('delta');
                $scUsed = max(0, abs((int) $scNet));

                $sc->UsedSessions = $scUsed;
                $sc->RemainingSessions = max(0, $pkg->remaining_sessions);
                $sc->save();
            }
        });

        $pkg->refresh();

        return [
            'package_id'         => $pkg->id,
            'total_sessions'     => $pkg->total_sessions,
            'remaining_sessions' => $pkg->remaining_sessions,
            'used_sessions'      => $pkg->used_sessions,
        ];
    }

    /**
     * Current-read check (under caller's package lock) for whether this session carries effective package-ledger
     * charge evidence on $packageId: mirrors chargedLessons() by also checking net excluding `retime` / `retime#N`
     * rows that only neutralized a debit during group-slot merge.
     */
    public static function hasPackageDebit(int $packageId, int $classSessionId): bool
    {
        if ($packageId <= 0 || $classSessionId <= 0) {
            return false;
        }
        $rows = self::currentLedger($packageId)->where('class_session_id', $classSessionId);

        return (int) $rows->sum('delta') < 0
            || (int) $rows->reject(fn ($row) => preg_match('/^retime(#\d+)?$/', (string) $row->reason) === 1)->sum('delta') < 0;
    }

    /**
     * Keep package ledgers and counters consistent when ClassSessionContractReassigner moves a lesson
     * between contracts. Runs inside the caller's transaction after both courses and packages are locked.
     */
    public static function syncReassignedSession(
        int $classSessionId,
        int $oldStudentClassId,
        int $oldPackageId,
        int $newStudentClassId,
        int $newPackageId,
        bool $isCharged,
        ?int $recordedBy = null,
        ?string $note = null
    ): void {
        if ($oldPackageId <= 0 && $newPackageId <= 0) {
            return;
        }

        if ($oldPackageId > 0 && $oldPackageId === $newPackageId) {
            DB::table('package_session_ledger')
                ->where('package_id', $oldPackageId)
                ->where('class_session_id', $classSessionId)
                ->update(['student_class_id' => $newStudentClassId]);
            self::recomputeCounters($oldPackageId);

            return;
        }

        if ($oldPackageId > 0) {
            self::lockPackage($oldPackageId);
            if (self::sessionNet($oldPackageId, $classSessionId) < 0) {
                $slot = self::groupSlot($oldPackageId, $classSessionId);
                self::reverseForSession($oldPackageId, $oldStudentClassId, $classSessionId, 'contract_reassign', $recordedBy, $note);
                if ($slot !== null && self::slotNet($oldPackageId, $slot) >= 0) {
                    $heir = self::chargedLessons($oldPackageId, $slot)->first();
                    if ($heir !== null) {
                        self::deductForSession($oldPackageId, (int) $heir->StudentClassID, (int) $heir->id, 'contract_reassign', $recordedBy, $note);
                    }
                }
            }
            self::recomputeCounters($oldPackageId);
        }

        if ($newPackageId > 0) {
            if ($isCharged) {
                self::deductUnderSlotRule($newPackageId, $newStudentClassId, $classSessionId, 'contract_reassign', $recordedBy, $note);
            }
            self::recomputeCounters($newPackageId);
        }
    }
}
