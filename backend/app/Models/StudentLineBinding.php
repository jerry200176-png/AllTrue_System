<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int|string|null $cnt Optional projection/aggregate attribute; no schema change.
 * @property int|string|null $binding_count Optional projection/aggregate attribute; no schema change.
 */
class StudentLineBinding extends Model
{
    protected $table = 'student_line_bindings';

    public $timestamps = false;

    protected $fillable = [
        'student_id',
        'line_user_id',
        'campus_id',
        'bound_at',
        'verified_at',
        'verification_method',
        'notify_learning_feedback',
    ];

    protected $casts = [
        'bound_at' => 'datetime',
        'verified_at' => 'datetime',
        'notify_learning_feedback' => 'boolean',
    ];

    public function scopeVerified($query)
    {
        return $query->whereNotNull('verified_at');
    }

    /** Same rule as StudentGuardian::scopeContactProven(), for the lookups that still read bindings directly. */
    public function scopeContactProven($query)
    {
        return $query->where(fn ($q) => $q->whereNull('verification_method')->orWhere('verification_method', '!=', 'pairing_code'));
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<Student, $this> */
    public function student()
    {
        return $this->belongsTo(Student::class, 'student_id');
    }
}
