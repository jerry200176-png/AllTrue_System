<?php

namespace App\Services\StaffReads;

use App\Models\Campus;
use App\Models\ClassSession;
use App\Services\DirectorTodaySessions;
use App\Support\SessionStatus;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request;
use UnexpectedValueException;

/** Candidate only. The current three-read connector does not grant access to the director's day. */
final class DirectorDay implements ReadOperation
{
    public function __construct(private readonly DirectorTodaySessions $sessions)
    {
    }

    public function read(Request $actor, array $input): array
    {
        $branch = $input['branch_id'] ?? null;
        if (!is_int($branch) || $branch < 1 || !Campus::query()->whereKey($branch)->exists()) {
            throw new UnexpectedValueException('Unknown director day');
        }
        $snapshot = $this->sessions->snapshot($actor, $branch);
        if ($snapshot === null) {
            throw new UnexpectedValueException('Unknown director day');
        }

        return self::summarize($snapshot, $branch);
    }

    /** Same scope, completeness and denominator as the director home roll call. */
    public static function summarize(array $snapshot, int $branch): array
    {
        if (($snapshot['api_kind'] ?? null) !== 'director_today' || ($snapshot['completeness'] ?? null) !== 'full'
            || ($snapshot['branch_id'] ?? null) !== $branch || ($snapshot['date'] ?? null) !== Carbon::today('Asia/Taipei')->toDateString()
            || !is_array($snapshot['data'] ?? null) || !array_is_list($snapshot['data'])) {
            throw new UnexpectedValueException('Incomplete director day');
        }
        $counts = ['pending' => 0, 'settled' => 0, 'projected' => 0, 'leave_requested' => 0, 'rescheduled' => 0, 'suspended' => 0, 'ended_unmarked' => 0];
        // Activity or confirmed leave settles the roll call. Attendance is not a measure of charges.
        $settled = [
            ...ClassSession::HELD_STATUSES, ...SessionStatus::confirmedLeaveStatuses(),
            'absent', 'trial', 'trial_absent', 'tutoring_attend', 'tutoring_absent', 'duty',
        ];
        $seen = [];
        foreach ($snapshot['data'] as $row) {
            $status = $row['status'] ?? null;
            $preview = $status === 'projected';
            if (!self::validId($row['student_class_id'] ?? null) || !array_key_exists('id', $row)
                || ($preview ? $row['id'] !== null : !self::validId($row['id']))
                || !self::validClock($row['start_time'] ?? null) || !self::validClock($row['end_time'] ?? null)) {
                throw new UnexpectedValueException('Invalid director lesson');
            }
            $key = $preview ? 'preview-'.$row['student_class_id'].'-'.$row['start_time'] : 'lesson-'.$row['id'];
            if (isset($seen[$key])) {
                throw new UnexpectedValueException('Repeated director lesson');
            }
            $seen[$key] = true;
            $unmarked = $preview && !array_key_exists('ended_unmarked', $row) ? false : ($row['ended_unmarked'] ?? null);
            if (!is_bool($unmarked) || ($unmarked && !in_array($status, ClassSession::ENDED_UNMARKED_STATUSES, true))) {
                throw new UnexpectedValueException('Unverified director attendance');
            }
            if ($unmarked) {
                $counts['ended_unmarked']++;
            }
            $bucket = match (true) {
                $unmarked || $status === SessionStatus::SCHEDULED => 'pending',
                in_array($status, $settled, true) => 'settled',
                in_array($status, ['projected', SessionStatus::LEAVE_REQUESTED, 'rescheduled', 'suspended'], true) => $status,
                default => throw new UnexpectedValueException('Unknown director lesson status'),
            };
            $counts[$bucket]++;
        }

        return ['branch_id' => $branch, 'date' => $snapshot['date'], 'roll_call_total' => $counts['pending'] + $counts['settled']] + $counts;
    }

    private static function validId(mixed $id): bool
    {
        return is_int($id) && $id > 0 && $id <= 9007199254740991;
    }

    private static function validClock(mixed $time): bool
    {
        return is_string($time) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $time) === 1;
    }

    public function input(JsonSchema $schema): array
    {
        return ['branch_id' => $schema->integer()->min(1)->description('從 whoami 核對的單一分校編號')->required()];
    }

    public function output(JsonSchema $schema): array
    {
        return [
            'branch_id' => $schema->integer()->min(1)->required(),
            'date' => $schema->string()->description('台北日期')->required(),
            'roll_call_total' => $schema->integer()->min(0)->description('正式點名母數，等於待點名加已處理')->required(),
            'pending' => $schema->integer()->min(0)->description('待點名，含尚未上課和已結束待補登的堂次')->required(),
            'settled' => $schema->integer()->min(0)->description('已處理，含請假及缺席，不能當成出席人數')->required(),
            'projected' => $schema->integer()->min(0)->description('預排待核對，不列入正式點名')->required(),
            'leave_requested' => $schema->integer()->min(0)->description('請假申請中的堂次')->required(),
            'rescheduled' => $schema->integer()->min(0)->description('已改期')->required(),
            'suspended' => $schema->integer()->min(0)->description('停課')->required(),
            'ended_unmarked' => $schema->integer()->min(0)->description('當日已結束仍待補登，已含在 pending，不可再加一次')->required(),
        ];
    }
}
