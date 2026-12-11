<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int|null $CampusID
 * @property string $Type
 * @property string $Severity
 * @property string $Title
 * @property string|null $Body
 * @property string|null $SourceType
 * @property string|null $SourceID
 * @property string $SourceKey
 * @property array<string, mixed>|null $Payload
 * @property \Illuminate\Support\Carbon|null $OccurredAt
 * @property \Illuminate\Support\Carbon|null $ResolvedAt
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class Notification extends Model
{
    protected $table = 'Notifications';

    protected $fillable = [
        'CampusID',
        'Type',
        'Severity',
        'Title',
        'Body',
        'SourceType',
        'SourceID',
        'SourceKey',
        'Payload',
        'OccurredAt',
        'ResolvedAt',
        'TargetUserID',
    ];

    /**
     * #6225: a notification with TargetUserID is for that one user; without it, everyone in its campus (as before).
     *
     * @param  \Illuminate\Database\Eloquent\Builder<self>  $query
     */
    public function scopeVisibleTo($query, int $userId)
    {
        return $query->where(fn ($q) => $q->whereNull('Notifications.TargetUserID')->orWhere('Notifications.TargetUserID', $userId));
    }

    protected $casts = [
        'Payload' => 'array',
        'OccurredAt' => 'datetime',
        'ResolvedAt' => 'datetime',
    ];

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<NotificationRead, $this> */
    public function reads()
    {
        return $this->hasMany(NotificationRead::class, 'NotificationID', 'id');
    }
}
