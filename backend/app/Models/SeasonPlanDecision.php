<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 寒假加課: the director's decision on one suggestion. It books nothing and sends nothing.
 *
 * @property int $id
 * @property int $campus_id
 * @property string $season_key
 * @property int $student_id
 * @property int $student_class_id
 * @property string|null $decision
 * @property string|null $parent_answer
 * @property list<array{date:string,start_time:string,end_time:string,shared:bool}>|null $slots dates at approval
 * @property int $decided_by
 */
class SeasonPlanDecision extends Model
{
    public const APPROVED = 'approved';
    public const SKIPPED = 'skipped';

    protected $guarded = ['id'];

    protected $casts = ['campus_id' => 'integer', 'student_id' => 'integer', 'student_class_id' => 'integer', 'slots' => 'array'];
}
