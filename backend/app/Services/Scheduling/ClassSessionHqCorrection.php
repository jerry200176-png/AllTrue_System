<?php

namespace App\Services\Scheduling;

use App\Models\AccountingPeriod;
use App\Models\User;
use App\Support\FulltimePayrollLockStore;
use Illuminate\Support\Facades\DB;

/**
 * #6665: what the two head-office corrections of held lessons share (keep one of two lessons in a slot, move a lesson out of
 * a 確認不收 contract). Call everything here inside the correction's transaction, after its row locks.
 */
final class ClassSessionHqCorrection
{
    /** Who says how it really was. Both need a note; a director's statement also names the in-app report it was made in. */
    public const BASES = ['founder_ruling', 'director_statement'];

    /** The request passed the route's role check; the account must still be head office when the rows are written. */
    public static function assertHeadOffice(int $actorId): void
    {
        $actor = User::query()->whereKey($actorId)->where('type', 'S')->sharedLock()->first();
        if ($actor === null || in_array(strtolower(trim((string) $actor->getAttribute('status'))), ['inactive', 'suspended'], true)) {
            abort(response()->json(['message' => 'Forbidden'], 403));
        }
    }

    /**
     * Pay or accounts of the lesson's month are already settled in one of these campuses, or a settled pay run lists a lesson.
     *
     * @param list<int> $lessonIds
     * @param list<int> $campusIds
     */
    public static function monthLocked(array $lessonIds, array $campusIds, string $date): bool
    {
        $month = substr($date, 0, 7);
        if (DB::table('payroll_run_lines as l')->join('payroll_runs as r', 'r.id', '=', 'l.run_id')->whereIn('l.class_session_id', $lessonIds)
            ->whereIn('r.status', ['locked', 'paid'])->sharedLock()->exists()
            || DB::table('payroll_month_status')->whereIn('branch_id', $campusIds)->where('month', $month)->where('status', 'locked')->sharedLock()->exists()) {
            return true;
        }
        foreach (array_unique($campusIds) as $campusId) {
            if (FulltimePayrollLockStore::monthIsLocked($campusId, $month)
                || AccountingPeriod::isClosed($campusId, (int) substr($month, 0, 4), (int) substr($month, 5, 2))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The exact rows a preview was computed from, as one hash: any change to any of them makes the token stale.
     *
     * @param list<int> $lessonIds
     * @param list<int> $courseIds
     * @param list<int> $planIds
     */
    public static function version(array $lessonIds, array $courseIds, array $planIds): string
    {
        return self::hash(self::lessonRows($lessonIds) + [
            'LearningRecord' => self::rows('LearningRecord', 'ClassSessionID', $lessonIds),
            'StudentClass' => self::rows('StudentClass', 'ID', $courseIds, 'ID'),
            'course_packages' => self::rows('course_packages', 'id', $planIds),
        ]);
    }

    /** The lesson, its sign-ins and its debits: what an undo needs unchanged. Evaluations may be edited meanwhile; they move along. */
    public static function chargeState(int $lessonId): string
    {
        return self::hash(self::lessonRows([$lessonId]));
    }

    /** @param array<int|string, mixed> $parts */
    public static function token(string $operation, array $parts): string
    {
        return hash_hmac('sha256', $operation . json_encode($parts, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /**
     * Puts back the counts of every contract and plan whose counts nothing else changed since the correction.
     *
     * @param array<string, array<int, array<string, mixed>>> $before LessonBalance::stored() before the correction
     * @param array<string, array<int, array<string, mixed>>> $after stored() after it
     * @param array<string, array<int, array<string, mixed>>> $current stored() just before the undo
     */
    public static function putBackCounters(array $before, array $after, array $current): void
    {
        foreach (['StudentClass' => 'ID', 'course_packages' => 'id'] as $table => $key) {
            foreach ($before[$table] ?? [] as $id => $counts) {
                if (isset($current[$table][$id], $after[$table][$id]) && $current[$table][$id] == $after[$table][$id]) {
                    DB::table($table)->where($key, $id)->update($counts);
                }
            }
        }
    }

    /**
     * @param list<int> $lessonIds
     * @return array<string, list<array<string, mixed>>>
     */
    private static function lessonRows(array $lessonIds): array
    {
        return [
            'ClassSession' => self::rows('ClassSession', 'id', $lessonIds),
            'StudentSingIn' => self::rows('StudentSingIn', 'ClassSessionID', $lessonIds),
            'session_deduction_ledger' => self::rows('session_deduction_ledger', 'class_session_id', $lessonIds),
            'package_session_ledger' => self::rows('package_session_ledger', 'class_session_id', $lessonIds),
        ];
    }

    /**
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    private static function rows(string $table, string $column, array $ids, string $key = 'id'): array
    {
        return array_values(DB::table($table)->whereIn($column, $ids)->orderBy($key)->sharedLock()->get()->map(static fn (object $row): array => (array) $row)->all());
    }

    /** @param array<string, mixed> $rows */
    private static function hash(array $rows): string
    {
        return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    }
}
