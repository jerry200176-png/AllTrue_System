<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int|string|null $net Optional projection/aggregate attribute; no schema change.
 * @property bool|null $is_makeup #3984: the deducted lesson was a makeup; null = written before the column (unknown)
 */
class SessionDeductionLedger extends Model
{
    protected $table = 'session_deduction_ledger';

    protected $casts = ['is_makeup' => 'boolean'];

    protected $fillable = [
        'student_class_id',
        'class_session_id',
        'event_type',
        'source',
        'minutes',
        'is_makeup',
        'created_by',
        'note',
    ];

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<StudentClass, $this> */
    public function studentClass()
    {
        return $this->belongsTo(StudentClass::class, 'student_class_id', 'ID');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<ClassSession, $this> */
    public function classSession()
    {
        return $this->belongsTo(ClassSession::class, 'class_session_id', 'id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<User, $this> */
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    /**
     * Net deduction count for a StudentClass: sum of deducts minus reverses.
     */
    public static function netCount(int $studentClassId): int
    {
        $counts = self::where('student_class_id', $studentClassId)
            ->selectRaw("SUM(CASE WHEN event_type = 'deduct' THEN 1 ELSE 0 END) as deducts")
            ->selectRaw("SUM(CASE WHEN event_type = 'reverse' THEN 1 ELSE 0 END) as reverses")
            ->first();

        return max(0, (int) ($counts->deducts ?? 0) - (int) ($counts->reverses ?? 0));
    }
}
