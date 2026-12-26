<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * #6440: what a person wrote to a campus LINE account, kept 90 days. Never edited; an unsent message or a deleted student's keeps only its id.
 *
 * @property int $id
 * @property int $campus_id
 * @property string $message_id
 * @property string|null $line_user_id
 * @property list<int>|null $student_ids
 * @property string|null $body
 * @property \Illuminate\Support\Carbon $sent_at
 * @property \Illuminate\Support\Carbon|null $erased_at
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class LineParentMessage extends Model
{
    protected $table = 'line_parent_messages';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'campus_id' => 'integer',
        'student_ids' => 'array',
        'sent_at' => 'datetime',
        'erased_at' => 'datetime',
        'created_at' => 'datetime',
    ];
}
