<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * #6558: a teacher's request to correct one of their own punches, decided by a director.
 *
 * @property int $id
 * @property int $teacher_signin_id
 * @property int $teacher_id
 * @property int $campus_id
 * @property string $original_signin_dt
 * @property string|null $original_signout_dt
 * @property string $requested_signin_dt
 * @property string|null $requested_signout_dt
 * @property string $reason
 * @property string $status pending|approved|rejected
 * @property int|null $decided_by_user_id
 * @property string|null $decided_at
 * @property string|null $decision_note
 * @property int|null $adjustment_id
 */
class TeacherSignInCorrectionRequest extends Model
{
    protected $table = 'teacher_signin_correction_requests';

    protected $guarded = [];
}
