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
 * @property \Illuminate\Support\Carbon|null $handled_at
 * @property int|null $handled_by
 * @property string|null $handled_as
 * @property string|null $reply_body
 */
class LineParentMessage extends Model
{
    /** handled_as: the draft went out as it was, was changed first, was written from nothing, or no reply from here; SENDING: on its way, or LINE never said. */
    public const SENT = 'sent';
    public const EDITED = 'edited';
    public const TYPED = 'typed';
    public const CLOSED = 'closed';
    public const PREPARING = 'preparing';
    public const SENDING = 'sending';

    protected $table = 'line_parent_messages';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'campus_id' => 'integer',
        'student_ids' => 'array',
        'sent_at' => 'datetime',
        'erased_at' => 'datetime',
        'created_at' => 'datetime',
        'handled_at' => 'datetime',
    ];
}
