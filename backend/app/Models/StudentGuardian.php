<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int|null $id
 * @property int $student_id
 * @property int $guardian_id
 * @property int|null $campus_id
 * @property string $role
 * @property bool $is_primary
 * @property string $status
 * @property bool $notify_learning_feedback
 * @property bool $notify_tuition
 * @property string $source
 * @property int|null $student_line_binding_id
 * @property \Illuminate\Support\Carbon|null $revoked_at
 * @property-read Guardian|null $guardian
 * @property-read Student|null $student
 * @method static \Illuminate\Database\Eloquent\Builder|StudentGuardian activeAccess()
 * @method static \Illuminate\Database\Eloquent\Builder|StudentGuardian notRevoked()
 * @method static \Illuminate\Database\Eloquent\Builder|StudentGuardian contactProven()
 */
class StudentGuardian extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_READ_ONLY = 'read_only';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_REVOKED = 'revoked';

    public const ROLE_FATHER = 'father';
    public const ROLE_MOTHER = 'mother';
    public const ROLE_GUARDIAN = 'guardian';
    public const ROLE_OTHER = 'other';

    public const SOURCE_STAFF = 'staff';
    public const SOURCE_LEGACY_PHONE = 'legacy_phone';
    public const SOURCE_LINE_BINDING = 'line_binding';
    public const SOURCE_IMPORT = 'import';
    public const SOURCE_PAIRING_QR = 'pairing_qr';

    protected $table = 'student_guardians';

    protected $fillable = [
        'student_id',
        'guardian_id',
        'campus_id',
        'role',
        'is_primary',
        'status',
        'notify_learning_feedback',
        'notify_tuition',
        'source',
        'student_line_binding_id',
        'revoked_at',
    ];

    protected $casts = [
        'is_primary' => 'boolean',
        'notify_learning_feedback' => 'boolean',
        'notify_tuition' => 'boolean',
        'revoked_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updated(static function (self $link): void {
            // All writers, including LINE and staff edits, invalidate the last offer
            // while holding the link. Timestamps alone cannot distinguish two changes.
            if ($link->wasChanged(['status', 'revoked_at', 'guardian_id', 'student_id', 'campus_id'])) {
                \Illuminate\Support\Facades\Cache::forget('guardian-readd:'.$link->getKey());
            }
        });
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function guardian(): BelongsTo
    {
        return $this->belongsTo(Guardian::class, 'guardian_id');
    }

    public function scopeNotRevoked($query)
    {
        return $query->where('status', '!=', self::STATUS_REVOKED);
    }

    public function scopeActiveAccess($query)
    {
        return $query->whereIn('status', [self::STATUS_ACTIVE, self::STATUS_READ_ONLY]);
    }

    /**
     * #1441: a QR link gives one LINE account one student and proves nothing about a phone. Every rule that starts from a
     * phone (login, siblings, primary contact) must skip it, or scanning two QRs would join two families.
     */
    public function scopeContactProven($query)
    {
        return $query->where('source', '!=', self::SOURCE_PAIRING_QR);
    }

    public function isAccessGranted(): bool
    {
        return in_array((string) $this->status, [self::STATUS_ACTIVE, self::STATUS_READ_ONLY], true);
    }
}
