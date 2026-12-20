<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class UserCapabilityGrant extends Model
{
    protected $table = 'user_capability_grants';

    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'capability',
        'campus_id',
        'granted_by',
        'granted_at',
        'revoked_at',
    ];

    protected $casts = [
        'granted_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    /**
     * An admin replaced this account's password: whoever knew the old one may have joined a teacher account with it (#2908).
     * Undo every join this account made or received and sign the teacher account out.
     */
    public static function undoJoinsOf(int $userId): void
    {
        $rows = self::query()->whereNull('revoked_at')->whereNotNull('granted_by')
            ->where(fn ($q) => $q->where('granted_by', $userId)->orWhere('user_id', $userId))->get(['id', 'user_id']);
        self::query()->whereKey($rows->modelKeys())->update(['revoked_at' => now()]);
        $rows->pluck('user_id')->unique()->each(fn ($teacherId) => AuthToken::revokeAllForUser((int) $teacherId));
    }

    /**
     * Grants that count now. A grant a director gave to their own teacher account (granted_by = that director, #2908) lives
     * only while the director account is in use and approved on the same campus: remove, suspend or move the director and
     * the teacher account loses it at once, with nothing to clean up.
     *
     * @param Builder<UserCapabilityGrant> $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('user_capability_grants.revoked_at')->where(function ($q) {
            $q->whereNull('user_capability_grants.granted_by')
                ->orWhereExists(fn ($sub) => $sub->select(DB::raw(1))->from('User as granter')
                    ->whereColumn('granter.id', 'user_capability_grants.granted_by')
                    ->where(fn ($w) => $w->where('granter.type', 'S')->orWhere(fn ($d) => $d->where('granter.type', 'D')
                        ->where(fn ($s) => $s->whereNull('granter.status')->orWhereNotIn('granter.status', ['inactive', 'suspended']))
                        ->whereExists(fn ($c) => $c->select(DB::raw(1))->from('UserCampus')
                            ->whereColumn('UserCampus.UserID', 'granter.id')
                            ->whereColumn('UserCampus.CampusID', 'user_capability_grants.campus_id')
                            ->where(fn ($a) => $a->where('UserCampus.Approved', 1)->orWhereNull('UserCampus.Approved'))))));
        });
    }
}
