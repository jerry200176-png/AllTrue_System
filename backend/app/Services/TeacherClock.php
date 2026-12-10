<?php

namespace App\Services;

use App\Models\TeacherSignIn;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

// ponytail: same rule as SwipeRfidController::handleTeacherSwipe, copied so the card readers stay untouched (Founder 2026-12-10); unify when the RFID path is next changed.

/**
 * 手機打卡的規則（與刷卡機 handleTeacherSwipe 同一套，刷卡機那份原封不動）。
 * 同日還開著的紀錄在他校 → 自動簽退（跨校）再開新的；60 秒內重複 → 忽略；有開著的 → 簽退；否則簽到。
 */
class TeacherClock
{
    public const DEBOUNCE_SECONDS = 60;

    /** 手機打卡開放的分校（perfflags.teacher_web_clock_campus_ids："*" 全部、"" 無；0 永遠不過） */
    public static function webCampusAllowed(int $campusId): bool
    {
        $raw = trim((string) config('perfflags.teacher_web_clock_campus_ids', ''));
        if ($campusId <= 0 || $raw === '') {
            return false;
        }

        return $raw === '*' || in_array($campusId, array_map('intval', array_filter(array_map('trim', explode(',', $raw)), 'ctype_digit')), true);
    }

    /** 今天還沒簽退的最新一筆（打卡規則與手機「意圖」判斷共用同一個查詢）。 */
    public static function openRecord(int $teacherId, Carbon $at): ?TeacherSignIn
    {
        return TeacherSignIn::where('TeacherID', $teacherId)
            ->whereDate('SignInDT', $at->toDateString())
            ->whereNull('SignOutDT')
            ->orderBy('id', 'desc')
            ->first();
    }

    /**
     * @param 'rfid'|'manual' $source
     * @return array{action: 'sign_in'|'sign_out'|'duplicate_ignored', record: TeacherSignIn}
     */
    public static function punch(int $teacherId, int $campusId, Carbon $at, string $source): array
    {
        $openRecord = self::openRecord($teacherId, $at);

        // 還沒簽退就到別間分校打卡：前一筆標「跨校自動簽退」（月表算異常讓主任確認），這裡開新的上班
        if ($openRecord && (int) $openRecord->CampusID !== $campusId) {
            $openRecord->SignOutDT = $at;
            $openRecord->Memo = TeacherAttendanceMonth::CROSS_CAMPUS_MEMO;
            $openRecord->MDT = $at;
            $openRecord->save();
            $openRecord = null;
        }

        if ($openRecord) {
            // NFR-003: RF bounce debounce — 60 秒內重複訊號直接忽略，不自動簽退
            if ((int) Carbon::parse($openRecord->SignInDT)->diffInSeconds($at, true) <= self::DEBOUNCE_SECONDS) {
                return ['action' => 'duplicate_ignored', 'record' => $openRecord];
            }

            $openRecord->SignOutDT = $at;
            $openRecord->MDT = $at;
            $openRecord->save();

            return ['action' => 'sign_out', 'record' => $openRecord->fresh()];
        }

        return ['action' => 'sign_in', 'record' => TeacherSignIn::create([
            'TeacherID' => $teacherId,
            'CampusID'  => $campusId,
            'SignInDT'  => $at,
            'SignOutDT' => null,
            'MDT'       => $at,
            'Source'    => $source,
            'Status'    => self::signInStatus($teacherId, $campusId, $at),
        ])];
    }

    /**
     * 計算老師簽到的異常狀態：只比「這間分校」今天第一堂，且只看今天第一次到這間分校（跑校不誤判）。
     * 月表／今日頁會用 TeacherAttendanceMonth 重算；這裡只是打卡當下的快照。
     * 失敗時 fallback 為 pending_review，不中斷打卡流程。
     */
    private static function signInStatus(int $teacherId, int $campusId, Carbon $at): string
    {
        try {
            $today = $at->toDateString();

            $classes = TeacherClassCalendar::load($today, $today, [$campusId], $teacherId)[$teacherId][$today] ?? [];
            if ($classes === []) {
                return 'source_only';
            }

            $arrivedEarlier = TeacherSignIn::query()->where('TeacherID', $teacherId)
                ->where('CampusID', $campusId)
                ->whereDate('SignInDT', $today)
                ->where('SignInDT', '<', $at)
                ->exists();
            if ($arrivedEarlier) {
                return 'normal';
            }

            $classStart = Carbon::parse("{$today} " . min(array_column($classes, 'start')));
            $threshold  = $classStart->copy()->addMinutes(TeacherAttendanceMonth::LATE_GRACE_MINUTES);

            return $at->lte($threshold) ? 'normal' : 'late';
        } catch (\Throwable $e) {
            Log::warning('resolveTeacherSignInStatus failed, fallback to pending_review', [
                'teacher_id' => $teacherId,
                'swipe_at'   => $at->toIso8601String(),
                'error'      => $e->getMessage(),
            ]);
            return 'pending_review';
        }
    }
}
