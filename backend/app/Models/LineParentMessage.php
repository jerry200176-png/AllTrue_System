<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * #6440: what a person wrote to a campus LINE account. Append-only: later steps keep their own rows and point here.
 *
 * @property int $id
 * @property int $campus_id
 * @property string $event_id
 * @property string $line_user_id
 * @property list<int> $student_ids
 * @property string $body
 * @property \Illuminate\Support\Carbon $sent_at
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
        'created_at' => 'datetime',
    ];
}
