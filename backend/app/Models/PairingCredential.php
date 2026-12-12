<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * PB-05 (#1441): one-time LINE pairing code. Only the sha256 of the code is stored.
 *
 * @property int $id
 * @property int $student_id
 * @property int $campus_id
 * @property string $token_hash
 * @property \Illuminate\Support\Carbon|null $expires_at
 * @property int|null $created_by
 * @property \Illuminate\Support\Carbon|null $used_at
 * @property int|null $binding_id
 * @property \Illuminate\Support\Carbon|null $revoked_at
 * @property int|null $revoked_by
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class PairingCredential extends Model
{
    protected $table = 'pairing_credentials';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
        'revoked_at' => 'datetime',
        'created_at' => 'datetime',
    ];
}
