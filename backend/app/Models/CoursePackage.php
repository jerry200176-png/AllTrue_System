<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $student_id
 * @property int $campus_id
 * @property string|null $class_type
 * @property bool $paid
 * @property string|null $paid_at
 * @property string|null $billing_mode
 * @property bool $stop
 * @property float|string|null $rate
 * @property string|null $rate_unit
 */
class CoursePackage extends Model
{
    protected $table = 'course_packages';

    const BILLING_MODE_SESSION = 'count';
    const BILLING_MODE_MONTHLY = 'date';

    protected $fillable = [
        'student_id',
        'campus_id',
        'name',
        'billing_mode',
        'settlement_day',
        'total_sessions',
        'remaining_sessions',
        'used_sessions',
        'rate',
        'rate_unit',
        'class_type',
        'paid',
        'paid_at',
        'stop',
        'closed_reason',
        'enabled',
    ];

    protected $casts = [
        'paid'    => 'boolean',
        'stop'    => 'boolean',
        'enabled' => 'boolean',
    ];

    /** in-app #428: a paid trial package (create-multi-subject) records its fee by paid_at alone; see StudentClass::isTrialFeeRecordedByDate. */
    public function isTrialFeeRecordedByDate(): bool
    {
        return (bool) $this->paid
            && strtolower(trim((string) ($this->class_type ?? ''))) === 'trial'
            && trim((string) ($this->paid_at ?? '')) !== '';
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<Student, $this> */
    public function student()
    {
        return $this->belongsTo(Student::class, 'student_id', 'id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<Campus, $this> */
    public function campus()
    {
        return $this->belongsTo(Campus::class, 'campus_id', 'id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<StudentClass, $this> */
    public function studentClasses()
    {
        return $this->hasMany(StudentClass::class, 'PackageID', 'id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<PackageSessionLedger, $this> */
    public function ledgerEntries()
    {
        return $this->hasMany(PackageSessionLedger::class, 'package_id', 'id');
    }

    /**
     * Net remaining from ledger (authoritative).
     */
    public function computeRemainingFromLedger(bool $current = false): int
    {
        // $current: a shared-locked read, for callers whose transaction may hold an older snapshot (#4456).
        $entries = $this->ledgerEntries();
        $netDelta = (int) ($current ? $entries->sharedLock() : $entries)->sum('delta');
        return max(0, $this->total_sessions + $netDelta);
    }

    /**
     * Recompute and persist remaining/used from ledger.
     */
    public function recomputeCounters(bool $current = false): void
    {
        $remaining = $this->computeRemainingFromLedger($current);
        $this->remaining_sessions = $remaining;
        $this->used_sessions = max(0, $this->total_sessions - $remaining);
        $this->save();
    }

    /**
     * Check if this course package is settled (paid).
     */
    public function isSettled(): bool
    {
        return (bool) ($this->paid ?? false);
    }

    /** A plan of this student in the student's own current campus. A course linked to any other plan must not read or change it. */
    public function isOwnedBy(int $studentId, ?int $currentCampusId): bool
    {
        return $currentCampusId !== null && (int) $this->student_id === $studentId && (int) $this->campus_id === $currentCampusId;
    }
}
