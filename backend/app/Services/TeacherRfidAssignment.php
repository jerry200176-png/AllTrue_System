<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Serialize profile card changes, including cards not yet present in UserCampus (#6830). */
final class TeacherRfidAssignment
{
    private const DISABLED = ['suspended', 'inactive'];

    /** Read lock candidates before the transaction. A newly added link is detected after locking. */
    public static function campuses(User $user, array $input): array
    {
        if ($user->type !== 'T' || !array_intersect_key($input, array_flip(['rfid_by_branch', 'rfid', 'status', 'branch_id', 'multi_branches']))
            || !Schema::hasColumn('UserCampus', 'RFID')) {
            return [];
        }
        $linked = DB::table('UserCampus')->where('UserID', $user->id)->pluck('CampusID')->all();

        return array_unique(array_map('intval', array_merge($linked, [$input['branch_id'] ?? 0], $input['multi_branches'] ?? [])));
    }

    /** Lock campuses first, in the same order for transfers and card claims. Use current reads after a wait. */
    public static function lockCurrent(User $user, array $campuses): bool
    {
        DB::table('Campus')->whereIn('id', $campuses)->orderBy('id')->lockForUpdate()->get(['id']);
        $current = DB::table('User')->where('id', $user->id)->lockForUpdate()->first();
        if (!$current || $current->type !== 'T' || ($current->status ?? null) !== $user->getRawOriginal('status')) {
            return false;
        }
        $linked = DB::table('UserCampus')->where('UserID', $user->id)->lockForUpdate()->pluck('CampusID')->all();

        return !array_diff($linked, $campuses);
    }

    public static function disabled(User $user): bool
    {
        return in_array(strtolower(trim((string) $user->status)), self::DISABLED, true);
    }

    /** An absent user, a staff account and a pending teacher are never candidates for automatic release. */
    public static function available(int $campusId, string $rfid, int $excludeUserId): bool
    {
        $query = DB::table('UserCampus as uc')
            ->leftJoin('User as u', 'u.id', '=', 'uc.UserID')
            ->where('uc.CampusID', $campusId)
            ->where('uc.RFID', $rfid)
            ->where('uc.UserID', '!=', $excludeUserId);
        if (Schema::hasColumn('User', 'status')) {
            $query->where(function ($q) {
                $q->whereNull('u.type')->orWhere('u.type', '!=', 'T')
                    ->orWhereNull('u.status')->orWhereNotIn('u.status', self::DISABLED);
            });
        }

        return !$query->lockForUpdate()->exists();
    }

    /** Check all surviving links, even when the operator can edit cards at only one campus. Never alter the others. */
    public static function retainedCardsAvailable(User $user): bool
    {
        $cards = DB::table('UserCampus')->where('UserID', $user->id)
            ->whereNotNull('RFID')->where('RFID', '!=', '')->lockForUpdate()->pluck('RFID', 'CampusID');
        foreach ($cards as $campusId => $card) {
            if (!self::available((int) $campusId, $card, (int) $user->id)) {
                return false;
            }
        }

        return true;
    }

    /** Only a deliberate claim can release an old card. Re-check the campus and card during the write. */
    public static function releaseDisabled(int $campusId, string $rfid, int $excludeUserId): void
    {
        if (!Schema::hasColumn('User', 'status')) {
            return;
        }
        $staleIds = DB::table('UserCampus as uc')
            ->join('User as u', 'u.id', '=', 'uc.UserID')
            ->where('uc.CampusID', $campusId)
            ->where('uc.RFID', $rfid)
            ->where('uc.UserID', '!=', $excludeUserId)
            ->where('u.type', 'T')
            ->whereIn('u.status', self::DISABLED)
            ->lockForUpdate()->pluck('uc.UserID');
        if ($staleIds->isNotEmpty()) {
            DB::table('UserCampus')->where('CampusID', $campusId)
                ->where('RFID', $rfid)->whereIn('UserID', $staleIds)->update(['RFID' => null]);
        }
    }
}
