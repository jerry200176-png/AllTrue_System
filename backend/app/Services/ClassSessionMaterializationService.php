<?php

namespace App\Services;

use App\Exceptions\SlotOccupiedException;
use App\Models\ClassSession;
use App\Models\StudentClass;
use App\Support\SessionStatus;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Single write authority for ClassSession row creation (Phase 1 refactor).
 *
 * Idempotent on (StudentClassID, SessionDate, StartTime HH:MM). Interactive
 * future writes are guarded at the model boundary; historical imports and
 * read-side projections retain their existing audit/repair semantics.
 */
class ClassSessionMaterializationService
{
    /**
     * Only 'cancelled' frees a slot: the active-only unique index's generated
     * column is `CASE WHEN Status = 'cancelled' THEN NULL ELSE 1 END` (#957 D1),
     * so the guard must mirror it exactly — anything else still occupies the slot.
     */
    private const SLOT_FREEING_STATUS = 'cancelled';

    /**
     * Return the non-cancelled ClassSession that already holds the target slot
     * for this course, or null if the slot is free. This is the single source of
     * truth for slot-occupancy checks (`uq_class_session_slot` is on
     * StudentClassID + SessionDate + StartTime for non-cancelled rows).
     *
     * Matches on StartTime HH:MM, consistent with upsertSlot's idempotency key.
     */
    public function findActiveSlotConflict(
        int $courseId,
        mixed $sessionDate,
        mixed $startTime,
        ?int $excludeSessionId = null
    ): ?ClassSession {
        $date = $this->normalizeDate($sessionDate);
        $startHm = substr($this->normalizeTimeForStorage($startTime), 0, 5);

        if ($courseId <= 0 || $date === '' || $startHm === '') {
            return null;
        }

        return ClassSession::query()
            ->where('StudentClassID', $courseId)
            ->whereDate('SessionDate', $date)
            ->whereRaw('SUBSTRING(StartTime, 1, 5) = ?', [$startHm])
            ->when($excludeSessionId !== null, fn ($q) => $q->where('id', '!=', $excludeSessionId))
            ->whereRaw('LOWER(Status) <> ?', [self::SLOT_FREEING_STATUS])
            ->orderBy('id')
            ->first();
    }

    /**
     * Guard a single-row move/create: throw SlotOccupiedException (rendered as
     * HTTP 422) when a genuine non-cancelled session already holds the target
     * slot. Callers use this immediately before their `save()`/create so the
     * director gets an actionable message instead of a raw 1062 → 500.
     */
    public function assertSlotAvailable(
        int $courseId,
        mixed $sessionDate,
        mixed $startTime,
        ?int $excludeSessionId = null
    ): void {
        $conflict = $this->findActiveSlotConflict($courseId, $sessionDate, $startTime, $excludeSessionId);
        if ($conflict !== null) {
            throw SlotOccupiedException::fromConflict(
                $courseId,
                $this->normalizeDate($sessionDate),
                $this->normalizeTimeForStorage($startTime),
                $conflict
            );
        }
    }

    /**
     * @param  array<string, mixed>  $slot
     * @return array{session: ClassSession, created: bool}
     */
    public function upsertSlot(array $slot): array
    {
        $studentClassId = (int) ($slot['StudentClassID'] ?? 0);
        $sessionDate = $this->normalizeDate($slot['SessionDate'] ?? null);
        $startTime = $this->normalizeTimeForStorage($slot['StartTime'] ?? null);
        $startHm = substr($startTime, 0, 5);

        if ($studentClassId <= 0 || $sessionDate === '' || $startHm === '') {
            throw new InvalidArgumentException('ClassSession slot requires StudentClassID, SessionDate, and StartTime.');
        }

        return DB::transaction(function () use ($slot, $studentClassId, $sessionDate, $startTime, $startHm) {
            $reviveCancelled = !empty($slot['_revive_cancelled']);
            $existing = ClassSession::query()
                ->where('StudentClassID', $studentClassId)
                ->whereDate('SessionDate', $sessionDate)
                ->whereRaw('SUBSTRING(StartTime, 1, 5) = ?', [$startHm])
                ->when($reviveCancelled, fn ($q) => $q->whereRaw('LOWER(Status) <> ?', ['cancelled']))
                ->lockForUpdate()
                ->orderBy('id')
                ->first();

            if ($existing) {
                return ['session' => $existing, 'created' => false];
            }

            $studentClass = ($slot['_student_class'] ?? null) instanceof StudentClass
                ? $slot['_student_class']
                : StudentClass::query()->whereKey($studentClassId)->lockForUpdate()->first();
            if (!$studentClass) {
                throw new InvalidArgumentException('ClassSession slot references an unknown StudentClass.');
            }

            $payload = $this->buildCreatePayload($slot, $studentClassId, $sessionDate, $startTime);
            $session = new ClassSession($payload);
            $session->manualBatchDigest = $slot['_manual_batch_digest'] ?? null;
            $session->setPreloadedStudentClass($studentClass);
            if (!empty($slot['_allow_student_overlap'])) {
                $this->assertStudentSlotAvailableForSession($session, otherCampusesOnly: true);
                // #6665: a forced trial may overlap a booking, never a lesson the student already attended.
                app(HeldClassSessionOverlap::class)->assertFree($session);
                $session->setAllowStudentOverlap();
            }
            if (($slot['_student_class'] ?? null) instanceof StudentClass) {
                $session->setPreloadedCourseSettlementLock(
                    $slot['_student_class']->isUsageSettlementLocked()
                );
            }
            $session->save();
            $session->setAllowStudentOverlap(false);
            $session->setPreloadedCourseSettlementLock(null);

            return [
                'session' => $session,
                'created' => true,
            ];
        });
    }

    public function assertStudentSlotAvailableForSession(ClassSession $session, bool $otherCampusesOnly = false): void
    {
        $studentClassId = (int) $session->getAttribute('StudentClassID');
        $status = strtolower(trim((string) $session->getAttribute('Status')));
        $note = strtolower((string) $session->getAttribute('Note'));
        $sessionDate = $this->normalizeDate($session->getAttribute('SessionDate'));
        if ($studentClassId <= 0
            || !in_array($status, ['scheduled', 'rescheduled'], true)
            || $sessionDate < now()->toDateString()
            // Read-side monthly projection and schedule repair are derived
            // views, not a director booking action; retain their batched query
            // budget and let the duplicate audit report any legacy collision.
            || str_contains($note, 'projected-monthly-materialized')
            || str_contains($note, 'auto-materialized-from-schedule-read-repair')) {
            return;
        }

        $studentClass = $session->preloadedStudentClass()
            ?? StudentClass::query()->whereKey($studentClassId)->first();
        if (!$studentClass) {
            // A few legacy audit/constraint tests intentionally create a bare
            // ClassSession row without its parent contract. There is no student
            // identity to compare in that case; keep the existing FK behaviour
            // and leave the overlap guard inapplicable.
            return;
        }

        $this->assertStudentSlotAvailable(
            $studentClass,
            $studentClassId,
            $sessionDate,
            $this->normalizeTimeForStorage($session->getAttribute('StartTime')),
            $this->normalizeTimeForStorage($session->getAttribute('EndTime')),
            $session->exists ? (int) $session->getKey() : null,
            outsideCampus: $otherCampusesOnly ? $studentClass->teachingCampusId() : null,
        );
    }

    /**
     * The write-time student overlap guard for a new 'scheduled' row of this course, as a value: null when the slot
     * is free (or in the past, where the save path does not guard), else the conflict upsertSlot() would throw.
     * Planners that pick slots themselves ask this instead of re-implementing the rule (in-app #380, R142).
     * An atomic multi-row plan passes the rows it moves away ($excludeSessionIds) and, inside its write
     * transaction, $lock = true for current locking reads (renewal shift, #4210). Defaults keep every other caller unchanged.
     *
     * @param  list<int>  $excludeSessionIds
     */
    public function findStudentSlotConflict(StudentClass $studentClass, string $sessionDate, string $startTime, string $endTime, ?string $asOf = null, array $excludeSessionIds = [], bool $lock = false, ?int $outsideCampus = null): ?SlotOccupiedException
    {
        $date = $this->normalizeDate($sessionDate);
        // $asOf: a planner's own reference day (e.g. a report run --as-of a past date); defaults to the write path's today.
        if ($date < ($asOf ?? now()->toDateString())) {
            return null;
        }
        try {
            $this->assertStudentSlotAvailable(
                $studentClass,
                (int) $studentClass->getKey(),
                $date,
                $this->normalizeTimeForStorage($startTime),
                $this->normalizeTimeForStorage($endTime),
                null,
                $excludeSessionIds,
                $lock,
                $outsideCampus,
            );

            return null;
        } catch (SlotOccupiedException $e) {
            return $e;
        }
    }

    /** @param  list<int>  $excludeSessionIds */
    private function assertStudentSlotAvailable(
        StudentClass $studentClass,
        int $studentClassId,
        string $sessionDate,
        string $startTime,
        string $endTime,
        ?int $excludeSessionId = null,
        array $excludeSessionIds = [],
        bool $lock = false,
        ?int $outsideCampus = null,
    ): void {
        $studentId = (int) $studentClass->getAttribute('StudentID');
        $packageId = (int) $studentClass->getAttribute('PackageID');
        if ($studentId <= 0
            || ((int) $studentClass->getAttribute('Stop') === 1
                && (int) $studentClass->getAttribute('RemainingSessions') <= 0)) {
            return;
        }

        // Shared subjects and trial lessons may overlap locally. One student cannot occupy two campuses.
        $trial = strtolower(trim((string) $studentClass->ClassType)) === 'trial';
        $teachingCampus = $studentClass->teaching_campus_id;
        $occupiesStudent = static function ($query, string $locationSql) use ($outsideCampus, $teachingCampus, $packageId, $trial) {
            if ($outsideCampus !== null) {
                $query->whereNotIn(DB::raw($locationSql), \App\Support\TeachingCampus::sameSiteIds($outsideCampus));
                return;
            }
            $query->where(function ($scope) use ($locationSql, $teachingCampus, $packageId, $trial) {
                // Another campus, unless the two are paired in perfflags.clash_exempt_campus_pairs (kept in SQL: no extra read).
                $scope->where(function ($far) use ($locationSql, $teachingCampus) {
                    $far->whereRaw($locationSql.' <> COALESCE(?, st.CampusID)', [$teachingCampus]);
                    foreach (\App\Support\TeachingCampus::clashExemptPairs() as [$a, $b]) {
                        $far->whereRaw("NOT ({$locationSql} IN (?, ?) AND COALESCE(?, st.CampusID) IN (?, ?))", [$a, $b, $teachingCampus, $a, $b]);
                    }
                });
                if (!$trial) {
                    $scope->orWhere(function ($local) use ($packageId) {
                        $local->whereRaw("LOWER(COALESCE(sc.ClassType, '')) <> ?", ['trial']);
                        if ($packageId > 0) {
                            $local->where(fn ($q) => $q->whereNull('sc.PackageID')->orWhere('sc.PackageID', '!=', $packageId));
                        }
                    });
                }
            });
        };
        $activeStatuses = SessionStatus::futureReservationExclusionStatuses();
        $sessionConflict = ClassSession::query()
            ->from('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->leftJoin('Student as st', 'st.id', '=', 'sc.StudentID')
            ->tap(fn ($q) => $occupiesStudent($q, StudentClass::teachingCampusSql()))
            ->where('sc.StudentID', $studentId)
            ->where('cs.StudentClassID', '!=', $studentClassId)
            ->when($excludeSessionId !== null, fn ($query) => $query->where('cs.id', '!=', $excludeSessionId))
            ->when($excludeSessionIds !== [], fn ($query) => $query->whereNotIn('cs.id', $excludeSessionIds))
            ->whereDate('cs.SessionDate', $sessionDate)
            ->where(function ($query) {
                $query->where('sc.Stop', 0)->orWhereNull('sc.Stop');
            })
            // Legacy ClassSession rows outside the other contract's effective
            // period are historical residue and must not block a new slot.
            ->where(function ($query) use ($sessionDate) {
                $query->whereNull('sc.StartDate')
                    ->orWhereDate('sc.StartDate', '<=', $sessionDate);
            })
            ->where(function ($query) use ($sessionDate) {
                $query->whereNull('sc.EndDate')
                    ->orWhereDate('sc.EndDate', '>=', $sessionDate);
            })
            ->whereNotIn('cs.Status', $activeStatuses)
            ->where('cs.StartTime', '<', $endTime)
            ->where('cs.EndTime', '>', $startTime)
            ->orderBy('cs.id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first(['cs.*']);

        if ($sessionConflict) {
            throw SlotOccupiedException::fromStudentConflict(
                $studentClassId,
                $sessionDate,
                $startTime,
                (int) $sessionConflict->getKey(),
                $sessionConflict->getAttribute('Status') !== null
                    ? (string) $sessionConflict->getAttribute('Status')
                    : null,
                (int) ($sessionConflict->getAttribute('StudentClassID') ?? 0),
            );
        }

        // A schedule may exist before its ClassSession is materialized. Check it
        // here too, otherwise a later backfill could recreate the overlap.
        $scheduleConflicts = DB::table('schedules as s')
            ->leftJoin('StudentClass as sc', 'sc.ID', '=', 's.student_course_id')
            ->leftJoin('Student as st', 'st.id', '=', 's.student_id')
            ->tap(fn ($q) => $occupiesStudent($q, 'COALESCE(sc.teaching_campus_id, s.branch_id)'))
            ->where('s.student_id', $studentId)
            ->whereDate('s.schedule_date', $sessionDate)
            ->where('s.status', 'scheduled')
            ->where(function ($query) use ($studentClassId) {
                $query->whereNull('s.student_course_id')
                    ->orWhere('s.student_course_id', '!=', $studentClassId);
            })
            // A linked schedule whose StudentClass was deleted is orphaned
            // metadata, not a current student booking. It is invisible in
            // course details and must not block materialization. Genuine
            // schedule-only makeup rows keep the NULL course id and remain
            // authoritative occupancy evidence.
            ->where(function ($query) {
                $query->whereNull('s.student_course_id')
                    ->orWhereNotNull('sc.ID');
            })
            // An original_schedule_id row is a substitute/reschedule history
            // anchor. Its live ClassSession is checked above; the anchor itself
            // must not block a valid renewal at the same student time.
            ->whereNull('s.original_schedule_id')
            ->where(function ($query) {
                $query->whereNull('sc.ID')
                    ->orWhere('sc.Stop', 0)
                    ->orWhereNull('sc.Stop');
            })
            // Apply the same contract-period boundary to schedule-only rows;
            // otherwise stale future plans can look like a live conflict.
            ->where(function ($query) use ($sessionDate) {
                $query->whereNull('sc.StartDate')
                    ->orWhereDate('sc.StartDate', '<=', $sessionDate);
            })
            ->where(function ($query) use ($sessionDate) {
                $query->whereNull('sc.EndDate')
                    ->orWhereDate('sc.EndDate', '>=', $sessionDate);
            })
            ->where('s.start_time', '<', substr($endTime, 0, 5))
            ->where('s.end_time', '>', substr($startTime, 0, 5))
            ->orderBy('s.id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get(['s.id', 's.status', 's.student_course_id', 's.start_time']);
        // A plan's moving lesson leaves its slot: a dated row of that lesson (same course, date and start, e.g. a
        // makeup row) is not a separate booking (#4210 r4359415468). Genuine schedule-only rows still count.
        if ($excludeSessionIds !== [] && $scheduleConflicts->isNotEmpty()) {
            $moving = ClassSession::query()->whereKey($excludeSessionIds)->whereDate('SessionDate', $sessionDate)
                ->when($lock, fn ($query) => $query->lockForUpdate())->get(['StudentClassID', 'StartTime'])
                ->map(fn ($s) => (int) $s->StudentClassID . '|' . substr((string) $s->StartTime, 0, 5))->all();
            $scheduleConflicts = $scheduleConflicts->reject(fn ($row) => in_array(
                (int) $row->student_course_id . '|' . substr((string) $row->start_time, 0, 5), $moving, true))->values();
        }

        // Match availability's source-of-truth rule: a scheduled exception
        // backed only by cancelled/leave ClassSessions is stale and cannot
        // block materialization. Keep schedule-only makeup rows as busy.
        $scheduleConflict = app(StaleScheduleExceptionFilter::class)
            ->rejectStale($scheduleConflicts, $sessionDate, $lock)[0] ?? null;

        if ($scheduleConflict) {
            throw SlotOccupiedException::fromStudentScheduleConflict(
                $studentClassId,
                $sessionDate,
                $startTime,
                $scheduleConflict,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $slot
     * @return array<string, mixed>
     */
    private function buildCreatePayload(array $slot, int $studentClassId, string $sessionDate, string $startTime): array
    {
        $payload = [
            'StudentClassID' => $studentClassId,
            'SessionDate' => $sessionDate,
            'StartTime' => $startTime,
            'EndTime' => $this->normalizeTimeForStorage($slot['EndTime'] ?? '18:00:00'),
            'Status' => (string) ($slot['Status'] ?? 'scheduled'),
            'Note' => array_key_exists('Note', $slot) ? (string) $slot['Note'] : '',
        ];

        if (array_key_exists('SubjectID', $slot)) {
            $payload['SubjectID'] = $slot['SubjectID'] !== null ? (int) $slot['SubjectID'] : null;
        }

        if (array_key_exists('IsContractException', $slot)) {
            $payload['IsContractException'] = (int) (bool) $slot['IsContractException'];
        }

        if (array_key_exists('session_charge', $slot)) {
            $payload['session_charge'] = $slot['session_charge'] !== null ? (int) $slot['session_charge'] : null;
        }

        // Occurrence identity P1: freeze the expanded series slot on create. Extras
        // (manual_occurrence bookings) have no series slot, so identity stays NULL.
        if (empty($slot['_extra_occurrence'])) {
            $payload['OriginalSessionDate'] = $sessionDate;
            $payload['OriginalStartTimeHM'] = substr($startTime, 0, 5);
        }

        return $payload;
    }

    private function normalizeDate(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return substr((string) $value, 0, 10);
    }

    private function normalizeTimeForStorage(mixed $value): string
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            return '00:00:00';
        }

        if (preg_match('/^\d{2}:\d{2}$/', $raw)) {
            return $raw . ':00';
        }

        if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $raw)) {
            return $raw;
        }

        return substr($raw, 0, 8);
    }
}
