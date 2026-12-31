<?php

namespace App\Models;

use App\Models\Scopes\OperationalTenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $name
 * @property int $CampusID
 * @property int $id
 * @property int $ClassID
 * @property string|null $SchoolName
 * @property string|null $RFID
 * @property string|null $LineID
 * @property string $TelegramID
 * @property string|null $TelegramID1
 * @property string|null $TelegramID2
 * @property int $enable
 * @property string $MDT
 * @property string $Notify_Token
 * @property string|null $Phone
 * @property string|null $parent_name
 * @property string|null $parent_phone
 * @property string|null $notes
 * @property string|null $status
 */
class Student extends Model
{
    use HasFactory;

    protected $table = 'Student';

    protected $fillable = [
        'name',
        'CampusID',
        'ClassID',
        'SchoolName',
        'RFID',
        'LineID',
        'TelegramID',
        'TelegramID1',
        'TelegramID2',
        'enable',
        'MDT',
        'Notify_Token',
        'Phone',
        'parent_name',
        'parent_phone',
        'notes',
        'status',
    ];

    // Legacy LINE Notify credential: never serialized into API responses.
    protected $hidden = ['Notify_Token'];

    public $timestamps = false;

    protected static function booted(): void
    {
        static::addGlobalScope(new OperationalTenantScope());
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<StudentClass, $this> */
    public function classes()
    {
        return $this->hasMany(StudentClass::class, 'StudentID', 'id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<StudentGuardian, $this> */
    /**
     * #6951: other students of the same campus with the same parent: a shared phone-proven guardian or the same parent phone.
     * Same rule as SiblingContractTransferService::hasFamilyLink(), which decides on its own (a test keeps the two in step).
     */
    public function scopeSiblingsOf($query, int $studentId)
    {
        $source = self::query()->whereKey($studentId)->first(['id', 'CampusID', 'parent_phone']);
        if (!$source) {
            return $query->whereRaw('1 = 0');
        }
        $phone = trim((string) ($source->parent_phone ?? ''));
        $links = fn () => StudentGuardian::notRevoked()->contactProven();

        return $query->where('CampusID', $source->CampusID)->where('id', '!=', $source->id)
            ->where(fn ($q) => $q
                ->whereIn('id', $links()->select('student_id')->whereIn('guardian_id', $links()->select('guardian_id')->where('student_id', $source->id)))
                ->when($phone !== '', fn ($q) => $q->orWhereRaw('TRIM(parent_phone) = ?', [$phone])));
    }

    public function studentGuardians()
    {
        return $this->hasMany(StudentGuardian::class, 'student_id');
    }
}
