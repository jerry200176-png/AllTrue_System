<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * PB-06 (#1442): a parent's own request to be bound to a child, decided by the campus.
 *
 * @property int $id
 * @property int $campus_id
 * @property string $line_user_id
 * @property string $claimed_name
 * @property string $relationship
 * @property string|null $phone cleared once decided
 * @property string $status
 * @property int|null $student_id
 * @property int|null $binding_id
 * @property int $sent_at_ms
 * @property int|null $reviewed_by
 * @property \Illuminate\Support\Carbon|null $reviewed_at
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class BindingRequest extends Model
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const RETENTION_DAYS = 90;

    protected $table = 'binding_requests';

    protected $guarded = ['id'];

    protected $casts = [
        'campus_id' => 'integer',
        'student_id' => 'integer',
        'sent_at_ms' => 'integer',
        'reviewed_at' => 'datetime',
    ];
}
