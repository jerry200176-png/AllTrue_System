<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $campus_id
 * @property string $status
 * @property string $parent_name
 * @property string $parent_phone
 * @property string $student_name
 * @property string $grade
 * @property string|null $school_name
 * @property string $subject
 * @property array<int, string>|null $preferred_slots
 * @property string|null $public_notes
 * @property string|null $staff_notes
 * @property string|null $trial_result
 * @property int|null $student_id
 * @property int|null $trial_student_class_id
 * @property int|null $enrolled_student_class_id
 * @property int|null $assigned_to
 * @property \Illuminate\Support\Carbon|null $follow_up_at
 * @property \Illuminate\Support\Carbon|null $consent_at
 * @property \Illuminate\Support\Carbon|null $contacted_at
 * @property \Illuminate\Support\Carbon|null $trial_scheduled_at
 * @property \Illuminate\Support\Carbon|null $trial_completed_at
 * @property \Illuminate\Support\Carbon|null $enrolled_at
 * @property \Illuminate\Support\Carbon $created_at
 * @method static static create(array $attributes = [])
 * @method static static findOrFail($id, $columns = ['*'])
 */
class AdmissionInquiry extends Model
{
    public const STATUS_NEW = 'new';
    public const STATUS_CONTACTED = 'contacted';
    public const STATUS_TRIAL_SCHEDULED = 'trial_scheduled';
    public const STATUS_TRIAL_COMPLETED = 'trial_completed';
    public const STATUS_ENROLLED = 'enrolled';
    public const STATUS_LOST = 'lost';

    protected $table = 'admission_inquiries';

    protected $fillable = [
        'campus_id', 'status', 'parent_name', 'parent_phone', 'parent_phone_hash',
        'student_name', 'student_name_hash', 'grade', 'school_name', 'subject',
        'preferred_slots', 'public_notes', 'staff_notes', 'consent_at', 'assigned_to',
        'contacted_at', 'trial_scheduled_at', 'trial_completed_at', 'enrolled_at',
        'follow_up_at',
        'trial_result', 'student_id', 'trial_student_class_id', 'enrolled_student_class_id',
    ];

    protected $casts = [
        'parent_name' => 'encrypted',
        'parent_phone' => 'encrypted',
        'student_name' => 'encrypted',
        'school_name' => 'encrypted',
        'preferred_slots' => 'array',
        'public_notes' => 'encrypted',
        'staff_notes' => 'encrypted',
        'consent_at' => 'datetime',
        'contacted_at' => 'datetime',
        'trial_scheduled_at' => 'datetime',
        'trial_completed_at' => 'datetime',
        'enrolled_at' => 'datetime',
        'follow_up_at' => 'datetime',
    ];

    public static function mask(string|null $value, int $visible = 1): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }
        return mb_substr($value, 0, $visible) . '***';
    }

    public static function maskPhone(string|null $value): string
    {
        $value = trim((string) $value);
        if (mb_strlen($value) <= 4) {
            return '****';
        }
        return str_repeat('*', max(0, mb_strlen($value) - 4)) . mb_substr($value, -4);
    }

    /**
     * #6951: a closed inquiry goes back to the step it was closed from (its own dates tell) and is due today.
     * A trial nobody attended goes back to 已聯絡; its link stays until the next booking replaces it (scheduleTrial).
     * $otherSubject: a trial attended in the old subject must not be turned into a course in the new one, so a new trial is booked.
     */
    public function reopen(bool $otherSubject = false): void
    {
        if ($this->trial_result === 'attended' && !$otherSubject) {
            $this->status = self::STATUS_TRIAL_COMPLETED;
        } else {
            $this->fill([
                'status' => $this->contacted_at !== null ? self::STATUS_CONTACTED : self::STATUS_NEW,
                'trial_result' => null, 'trial_scheduled_at' => null, 'trial_completed_at' => null,
            ]);
        }
        $this->follow_up_at = today();
        $this->save();
    }

    /** Staff queue CTA hint — never trust client to invent transitions. */
    public function nextAction(): string
    {
        if (!$this->assigned_to && !in_array($this->status, [self::STATUS_ENROLLED, self::STATUS_LOST], true)) {
            return 'claim';
        }
        return match ($this->status) {
            self::STATUS_NEW => 'contact',
            self::STATUS_CONTACTED => 'schedule_trial',
            self::STATUS_TRIAL_SCHEDULED => 'record_result',
            self::STATUS_TRIAL_COMPLETED => $this->trial_result === 'attended' ? 'enroll_or_lost' : 'mark_lost',
            self::STATUS_ENROLLED, self::STATUS_LOST => 'done',
            default => 'review',
        };
    }

    public function lastActionAt(): ?\Illuminate\Support\Carbon
    {
        return $this->enrolled_at
            ?? $this->trial_completed_at
            ?? $this->trial_scheduled_at
            ?? $this->contacted_at
            ?? $this->created_at;
    }
}
