<?php

namespace App\Support;

final class SessionStatus
{
    public const CANCELLED = 'cancelled';
    public const VOIDED = 'voided';
    public const SCHEDULED = 'scheduled';
    public const RESCHEDULED = 'rescheduled';
    public const LEAVE_REQUESTED = 'leave_requested';
    public const LEAVE = 'leave';
    public const LEAVE_ADJUSTED = 'leave_adjusted';
    public const EXCUSED = 'excused';

    public const PLANNED_STATUSES = [self::SCHEDULED, self::RESCHEDULED, self::LEAVE_REQUESTED];

    /** @return array<int, string> */
    public static function leaveFamily(): array
    {
        return [self::LEAVE, self::LEAVE_REQUESTED, self::LEAVE_ADJUSTED, self::EXCUSED];
    }

    /** @return array<int, string> */
    public static function futureReservationExclusionStatuses(): array
    {
        return [self::CANCELLED, self::VOIDED, ...self::confirmedLeaveStatuses()];
    }

    /** Pending leave still reserves a lesson. @return list<string> */
    public static function confirmedLeaveStatuses(): array
    {
        return [self::LEAVE, self::LEAVE_ADJUSTED, self::EXCUSED];
    }

    public static function isLeaveLike(?string $status): bool
    {
        return in_array(strtolower(trim((string) $status)), self::leaveFamily(), true);
    }

    public static function isPendingLeave(?string $status): bool
    {
        return strtolower(trim((string) $status)) === self::LEAVE_REQUESTED;
    }
}
