<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** @method static static create(array $attributes = []) */
/**
 * @property int $id
 * @property int $exam_round_id
 * @property int $exam_round_subject_id
 * @property int $student_id
 * @property float|string|null $score
 * @property bool $is_absent
 * @property string|null $notes
 * @property string|null $parent_comment
 * @property int|null $recorded_by_user_id
 * @property \Carbon\Carbon|null $recorded_at
 * @property string $source teacher|parent|student (#6225)
 * @property int|null $reported_by_parent_session_id
 * @property bool $needs_check a different value from another source is parked in pending_*
 * @property float|string|null $pending_score
 * @property bool|null $pending_is_absent
 * @property string|null $pending_source
 */
class ExamScore extends Model
{
    protected $table = 'exam_scores';

    protected $fillable = [
        'exam_round_id', 'exam_round_subject_id', 'student_id',
        'score', 'is_absent', 'notes', 'parent_comment', 'recorded_by_user_id', 'recorded_at',
        'source', 'reported_by_parent_session_id', 'needs_check', 'pending_score', 'pending_is_absent', 'pending_source',
    ];

    protected $casts = [
        'score' => 'decimal:2',
        'is_absent' => 'boolean',
        'recorded_at' => 'datetime',
        'needs_check' => 'boolean',
        'pending_score' => 'decimal:2',
        'pending_is_absent' => 'boolean',
    ];

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<ExamRoundSubject, $this> */
    public function subject()
    {
        return $this->belongsTo(ExamRoundSubject::class, 'exam_round_subject_id');
    }
}
