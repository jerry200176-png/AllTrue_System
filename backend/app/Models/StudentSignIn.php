<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property int|numeric-string|null $CampusID Nullable persisted campus ID added by attendance schema migrations.
 * @property int $id
 * @property int|null $StudentClassID
 * @property int $StudentID
 * @property int|null $TeacherID
 * @property int|null $RecordedByUserID
 * @property int|null $GradeID
 * @property int|null $SubjectID
 * @property int|null $Get1byID
 * @property int|null $Hours
 * @property string|null $Memo
 * @property string $SignInDT
 * @property string|null $SignOutDT
 * @property string $MDT
 * @property \Carbon\CarbonInterface|null $RecordedAt When a person made this mark; set once on insert, never mass-assignable.
 * @property int|null $ClassSessionID
 * @property string $Status
 * @property bool $SessionDeducted
 * @property \Carbon\CarbonInterface|null $VoidedAt
 * @property int|null $VoidedByUserID
 * @property string|null $VoidReason
 * @property string $PersonType
 * @property string|null $status_label Optional projection/aggregate attribute; no schema change.
 * @property bool|null $is_late Optional projection/aggregate attribute; no schema change.
 * @property string|null $date Optional projection/aggregate attribute; no schema change.
 * @property string|null $time Optional projection/aggregate attribute; no schema change.
 * @property string|null $subject Optional projection/aggregate attribute; no schema change.
 * @property int|null $campus_id Optional projection/aggregate attribute; no schema change.
 * @property string|null $campus_name Optional projection/aggregate attribute; no schema change.
 * @property string|null $teacher_name Optional projection/aggregate attribute; no schema change.
 */
class StudentSignIn extends Model
{
    protected $table = 'StudentSingIn';
    public $timestamps = false;

    protected $fillable = [
        'StudentClassID',
        'StudentID',
        'TeacherID',
        'RecordedByUserID',
        'GradeID',
        'SubjectID',
        'Get1byID',
        'Hours',
        'Memo',
        'SignInDT',
        'SignOutDT',
        'MDT',
        'ClassSessionID',
        'Status',
        'PersonType',
        'CampusID',
        'SessionDeducted',
        'VoidedAt',
        'VoidedByUserID',
        'VoidReason',
    ];

    protected $casts = [
        'SessionDeducted' => 'boolean',
        'VoidedAt'        => 'datetime',
        'RecordedAt'      => 'datetime',
    ];

    protected static function booted(): void
    {
        // The moment a person made the mark. Not fillable and only written here, so no request can move it.
        static::creating(fn (StudentSignIn $signIn) => $signIn->stampRecordedAt());

        static::saving(function (StudentSignIn $signIn): void {
            $isActiveLeave = strtolower(trim((string) $signIn->getAttribute('Status'))) === 'leave'
                && $signIn->getAttribute('VoidedAt') === null;

            if ($isActiveLeave && $signIn->getAttribute('SignOutDT') === null) {
                throw new LogicException('Active leave attendance rows require SignOutDT.');
            }
        });
    }

    /**
     * Stamp the moment a person made this mark. Call only for a new marking event: insert, or a voided row brought
     * back as a new mark. Ordinary edits must not call it.
     */
    public function stampRecordedAt(): static
    {
        // Code can go live a moment before the additive migration; never fail a mark over the missing column.
        static $hasColumn = null;
        $hasColumn ??= \Illuminate\Support\Facades\Schema::hasColumn($this->getTable(), 'RecordedAt');
        if ($hasColumn) {
            $this->setAttribute('RecordedAt', $this->getAttribute('RecordedByUserID') ? now() : null);
        }

        return $this;
    }

    public function scopeActive($query)
    {
        return $query->whereNull('VoidedAt');
    }

    public function scopeVoided($query)
    {
        return $query->whereNotNull('VoidedAt');
    }

    public function isVoided(): bool
    {
        return $this->VoidedAt !== null;
    }
}
