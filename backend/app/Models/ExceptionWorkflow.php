<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string|null $student_name Optional projection/aggregate attribute; no schema change.
 * @property int|null $teacher_user_id Effective instructor of the lesson (#6224).
 * @property \Illuminate\Support\Carbon|null $teacher_confirmed_at
 * @property \Illuminate\Support\Carbon|null $offered_at
 * @property int|null $failed_picks
 * @property \Carbon\CarbonInterface|null $escalated_at
 * @property string|null $escalation_reason
 */
class ExceptionWorkflow extends Model
{
    protected $table = 'exception_workflows';

    // #6224 teacher stage. The booked end state is the existing 'confirmed'.
    public const TEACHER_PENDING = 'teacher_pending';
    public const TEACHER_CONFIRMED = 'teacher_confirmed';
    public const PARENT_CHOOSING = 'parent_choosing';
    public const ESCALATED = 'escalated';

    protected $fillable = [
        'source_key',
        'campus_id',
        'student_id',
        'student_class_id',
        'class_session_id',
        'type',
        'status',
        'severity',
        'source_type',
        'source_id',
        'owner_user_id',
        'due_at',
        'closed_at',
        'closed_reason',
        'payload',
        'created_by_user_id',
        'parent_session_id',
        'teacher_user_id',
        'teacher_confirmed_at',
        'offered_at',
        'failed_picks',
        'escalated_at',
        'escalation_reason',
    ];

    protected $casts = [
        'payload' => 'array',
        'due_at' => 'datetime',
        'closed_at' => 'datetime',
        'teacher_confirmed_at' => 'datetime',
        'offered_at' => 'datetime',
        'escalated_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // #6224: the director's escalation notice stops asking once the case is closed or booked, on any path.
        static::saved(function (self $w) {
            if ($w->closed_at && $w->wasChanged(['closed_at', 'status'])) {
                Notification::where('SourceKey', "leave-escalation:{$w->id}")->whereNull('ResolvedAt')->update(['ResolvedAt' => now()]);
            }
        });
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<ExceptionWorkflowCandidate, $this> */
    public function candidates()
    {
        return $this->hasMany(ExceptionWorkflowCandidate::class, 'workflow_id', 'id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<Student, $this> */
    public function student()
    {
        return $this->belongsTo(Student::class, 'student_id', 'id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<StudentClass, $this> */
    public function studentClass()
    {
        return $this->belongsTo(StudentClass::class, 'student_class_id', 'ID');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<ClassSession, $this> */
    public function classSession()
    {
        return $this->belongsTo(ClassSession::class, 'class_session_id', 'id');
    }

    /**
     * Lock for a booking decision in the same order as ParentPortalController::requestLeave: the original ClassSession
     * first, then this case. One order everywhere means a resent leave and a pick or confirm queue instead of deadlocking.
     */
    public static function lockForBooking(int $id): ?self
    {
        $sessionId = static::query()->whereKey($id)->value('class_session_id');
        if ($sessionId) {
            ClassSession::query()->whereKey($sessionId)->lockForUpdate()->first();
        }

        return static::query()->whereKey($id)->lockForUpdate()->first();
    }
}
