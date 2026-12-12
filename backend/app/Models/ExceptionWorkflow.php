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

    public const CLOSED_STATUSES = ['confirmed', 'waived', 'rejected', 'closed'];

    public function isClosed(): bool
    {
        return $this->closed_at !== null || in_array($this->status, self::CLOSED_STATUSES, true);
    }

    /**
     * Why the director cannot arrange a makeup on this case now, or null. Read it on the locked row. By status only: older
     * code could regenerate a closed case into candidate_ready with closed_at left behind, and those must stay finishable.
     */
    public function directorBlockedReason(): ?string
    {
        if (in_array($this->status, self::CLOSED_STATUSES, true)) {
            return '這筆請假已經結案，請重新整理畫面';
        }

        return in_array($this->status, [self::TEACHER_PENDING, self::PARENT_CHOOSING], true)
            ? '老師或家長正在處理這筆請假，請稍後再安排'
            : null;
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
}
