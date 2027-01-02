<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StudentClassPricingAmendment extends Model
{
    protected $table = 'student_class_pricing_amendments';

    public $timestamps = false;

    protected $fillable = [
        'student_class_id',
        'effective_from',
        'rate',
        'rate_unit',
        'source_reference',
        'lesson_split',
        'reason',
        'created_by_user_id',
        'created_at',
        'voided_at',
        'voided_by_user_id',
        'void_reason',
    ];

    protected $casts = [
        'rate' => 'integer',
        'lesson_split' => 'array',
        'created_at' => 'datetime',
        'voided_at' => 'datetime',
    ];

    /** @return list<int> */
    public static function agreedLessonIds(int $courseId): array
    {
        return self::query()->where('student_class_id', $courseId)->whereNull('voided_at')->sharedLock()
            ->get()->pluck('lesson_split.lesson_ids')->filter()->first() ?? [];
    }

    /** Only an existing makeup with its original creation receipt can inherit a leave's price. */
    public function lessonRate(int $lessonId, array &$billed = []): ?int
    {
        $split = $this->getAttribute('lesson_split');
        $course = (int) $this->getAttribute('student_class_id');
        while (($index = array_search($lessonId, $split['lesson_ids'] ?? [], true)) === false) {
            $receipts = ScheduleAuditLog::query()->where('session_id', $lessonId)->where('action_type', 'create')->get();
            $made = $receipts->count() === 1 ? $receipts->first()->new_data : null;
            if (isset($made['source']) || (int) ($made['StudentClassID'] ?? 0) !== $course || ($made['Status'] ?? '') !== 'scheduled'
                || !preg_match('/^' . \App\Services\CourseLeaveCascadeService::NOTE_AUTO_EXTENDED . ':ld=(\d{4}-\d\d-\d\d):ls=(\d+)$/D', $made['Note'] ?? '', $match)
                || (int) $match[2] >= $lessonId) {
                return null;
            }
            $sessions = ClassSession::where('StudentClassID', $course);
            if (!(clone $sessions)->whereKey($lessonId)->whereNotIn('Status', ['cancelled', 'voided'])->exists()
                || !$sessions->whereKey($match[2])->whereDate('SessionDate', $match[1])
                    ->whereIn('Status', \App\Support\SessionStatus::confirmedLeaveStatuses())->exists()) {
                return null;
            }
            $lessonId = (int) $match[2];
        }
        if (isset($billed[$lessonId])) return null;
        $billed[$lessonId] = true;
        return $index < $split['first_count'] ? $split['first_rate'] : (int) $this->getAttribute('rate');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<StudentClass, $this> */
    public function studentClass()
    {
        return $this->belongsTo(StudentClass::class, 'student_class_id', 'ID');
    }
}
