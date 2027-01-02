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

    public function lessonRate(int $lessonId): ?int
    {
        $split = $this->getAttribute('lesson_split');
        $index = array_search($lessonId, $split['lesson_ids'] ?? [], true);
        return $index === false ? null : ($index < $split['first_count'] ? $split['first_rate'] : (int) $this->getAttribute('rate'));
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<StudentClass, $this> */
    public function studentClass()
    {
        return $this->belongsTo(StudentClass::class, 'student_class_id', 'ID');
    }
}
