<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** #6558: a teacher's request to correct one of their own punches (status pending|approved|rejected), decided by a director. */
class TeacherSignInCorrectionRequest extends Model
{
    protected $table = 'teacher_signin_correction_requests';

    protected $guarded = [];
}
