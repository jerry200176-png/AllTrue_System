<?php

namespace App\Services\StaffReads;

use App\Models\User;
use App\Services\SubstituteService;
use App\Support\TeachingCampus;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * Director scheduling availability read (zero student PII): reuses SubstituteService's
 * cross-campus busy-slot & capacity engine to answer "什麼時候排課方便？".
 */
final class FindAvailableSlots implements ReadOperation
{
    private const DAY_START_MIN = 9 * 60;      // 09:00
    private const DAY_END_MIN = 21 * 60 + 30;  // 21:30
    private const MIN_FREE_WINDOW_MIN = 60;
    private const MAX_TEACHERS = 25;
    private const ALLOWED_CLASS_TYPES = ['one_on_one', 'one_on_two', 'one_on_three', 'group'];

    public function __construct(private readonly SubstituteService $substitutes) {}

    public function read(Request $actor, array $input): array
    {
        $branch = StaffCampusScope::assertBranchAccess($actor, $input['branch_id'] ?? null);
        $dateRaw = (string) ($input['date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateRaw)) {
            throw new UnexpectedValueException('Invalid date');
        }
        $parsed = Carbon::createFromFormat('Y-m-d', $dateRaw, 'Asia/Taipei');
        if ($parsed === null || $parsed->format('Y-m-d') !== $dateRaw) {
            throw new UnexpectedValueException('Invalid calendar date');
        }

        $classType = (string) ($input['class_type'] ?? 'one_on_one');
        if (!in_array($classType, self::ALLOWED_CLASS_TYPES, true)) {
            throw new UnexpectedValueException('Invalid class_type');
        }

        $startTime = isset($input['start_time']) ? (string) $input['start_time'] : null;
        $endTime = isset($input['end_time']) ? (string) $input['end_time'] : null;
        $reqStartMin = null;
        $reqEndMin = null;
        $requestedWindow = null;
        if ($startTime !== null || $endTime !== null) {
            if ($startTime === null || $endTime === null) {
                throw new UnexpectedValueException('Both start_time and end_time are required when filtering a window');
            }
            $reqStartMin = self::parseClock($startTime);
            $reqEndMin = self::parseClock($endTime);
            if ($reqStartMin === null || $reqEndMin === null || $reqStartMin >= $reqEndMin) {
                throw new UnexpectedValueException('Invalid time window');
            }
            $requestedWindow = "{$startTime}-{$endTime}";
        }

        $teacherName = isset($input['teacher_name']) ? trim((string) $input['teacher_name']) : '';
        $sameSiteIds = TeachingCampus::sameSiteIds($branch);

        $teacherQuery = User::query()
            ->join('UserCampus as uc', 'uc.UserID', '=', 'User.id')
            ->where('uc.CampusID', $branch)
            ->where('uc.Approved', 1)
            ->where(static function ($q): void {
                $q->where('User.type', 'T')
                    ->orWhereExists(static function ($sub): void {
                        $sub->select(DB::raw(1))
                            ->from('StudentClass')
                            ->whereColumn('StudentClass.TeacherID', 'User.id');
                    });
            })
            ->where(static function ($q): void {
                $q->whereNull('User.status')
                    ->orWhereNotIn(DB::raw('LOWER(User.status)'), ['inactive', 'suspended']);
            })
            ->when($teacherName !== '', static function ($q) use ($teacherName): void {
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $teacherName);
                $q->where('User.Name', 'like', '%' . $escaped . '%');
            })
            ->select(['User.id', 'User.Name'])
            ->distinct()
            ->orderBy('User.id');

        $rows = $teacherQuery->limit(self::MAX_TEACHERS + 1)->get();
        $truncated = $rows->count() > self::MAX_TEACHERS;
        $visible = $rows->take(self::MAX_TEACHERS);
        $busyByTeacher = $this->substitutes->busySlotsWithCapacityByTeacher($visible->pluck('id')->all(), $dateRaw);
        $teachers = [];

        foreach ($visible as $teacher) {
            $teacherId = (int) $teacher->id;
            $busyRaw = $busyByTeacher[$teacherId];

            $blockingIntervals = [];
            $busyOut = [];
            foreach ($busyRaw as $slot) {
                $sMin = self::parseClock($slot['start_time']);
                $eMin = self::parseClock($slot['end_time']);
                if ($sMin === null || $eMin === null || $sMin >= $eMin) {
                    continue;
                }
                $sameCampus = in_array($slot['campus_id'], $sameSiteIds, true);
                $slotType = $slot['class_type'];
                $remaining = max(0, $slot['remaining_capacity']);

                // Never reveal cross-campus IDs or student/course details (PRD §9 Info Disclosure).
                $busyOut[] = [
                    'start_time' => self::formatClock($sMin),
                    'end_time' => self::formatClock($eMin),
                    'same_campus' => $sameCampus,
                    'class_type' => $slotType,
                    'remaining_capacity' => $sameCampus ? $remaining : 0,
                ];

                $canShare = $sameCampus && $classType !== 'one_on_one' && $slotType === $classType && $remaining > 0;
                if (!$canShare) {
                    $blockingIntervals[] = [$sMin, $eMin];
                }
            }

            $freeWindows = self::computeFreeWindows($blockingIntervals);
            $windowAvailable = $reqStartMin !== null
                ? self::isWindowFree($reqStartMin, (int) $reqEndMin, $blockingIntervals)
                : ($freeWindows !== []);

            $teachers[] = [
                'teacher_id' => $teacherId,
                'teacher_name' => PersonNameMasker::teacher($teacher->Name, $teacherId),
                'window_available' => $windowAvailable,
                'free_windows' => $freeWindows,
                'busy_slots' => $busyOut,
            ];
        }

        // Put teachers available for the requested window first so directors immediately see best fits.
        usort($teachers, static fn (array $a, array $b): int => ($b['window_available'] <=> $a['window_available']) ?: ($a['teacher_id'] <=> $b['teacher_id']));

        return [
            'branch_id' => $branch,
            'date' => $dateRaw,
            'class_type' => $classType,
            'requested_window' => $requestedWindow,
            'truncated' => $truncated,
            'teachers' => $teachers,
            'calendar_link' => StaffCampusScope::appUrl('/calendar'),
        ];
    }

    /**
     * @param  list<array{0:int,1:int}>  $blocking
     * @return list<array{start_time:string,end_time:string}>
     */
    private static function computeFreeWindows(array $blocking): array
    {
        $clamped = [];
        foreach ($blocking as [$s, $e]) {
            $cs = max(self::DAY_START_MIN, $s);
            $ce = min(self::DAY_END_MIN, $e);
            if ($cs < $ce) {
                $clamped[] = [$cs, $ce];
            }
        }
        usort($clamped, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $merged = [];
        foreach ($clamped as [$s, $e]) {
            if ($merged === [] || $s > $merged[count($merged) - 1][1]) {
                $merged[] = [$s, $e];
            } else {
                $merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $e);
            }
        }

        $free = [];
        $cursor = self::DAY_START_MIN;
        foreach ($merged as [$s, $e]) {
            if ($s - $cursor >= self::MIN_FREE_WINDOW_MIN) {
                $free[] = ['start_time' => self::formatClock($cursor), 'end_time' => self::formatClock($s)];
            }
            $cursor = max($cursor, $e);
        }
        if (self::DAY_END_MIN - $cursor >= self::MIN_FREE_WINDOW_MIN) {
            $free[] = ['start_time' => self::formatClock($cursor), 'end_time' => self::formatClock(self::DAY_END_MIN)];
        }

        return $free;
    }

    /** @param list<array{0:int,1:int}> $blocking */
    private static function isWindowFree(int $reqStart, int $reqEnd, array $blocking): bool
    {
        foreach ($blocking as [$s, $e]) {
            if ($reqStart < $e && $s < $reqEnd) {
                return false;
            }
        }

        return true;
    }

    private static function parseClock(string $value): ?int
    {
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', trim($value), $m) !== 1) {
            return null;
        }

        return ((int) $m[1]) * 60 + ((int) $m[2]);
    }

    private static function formatClock(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    public function input(JsonSchema $schema): array
    {
        return [
            'branch_id' => $schema->integer()->min(1)->description('從 whoami 核對的單一分校編號')->required(),
            'date' => $schema->string()->description('欲查詢的台北日期，格式 YYYY-MM-DD')->required(),
            'teacher_name' => $schema->string()->min(1)->max(40)->description('選填，老師姓名關鍵字'),
            'start_time' => $schema->string()->description('選填，想確認的開始時間 HH:MM（需與 end_time 並用）'),
            'end_time' => $schema->string()->description('選填，想確認的結束時間 HH:MM（需與 start_time 並用）'),
            'class_type' => $schema->string()->enum(self::ALLOWED_CLASS_TYPES)->default('one_on_one')->description('班型：one_on_one、one_on_two、one_on_three 或 group'),
        ];
    }

    public function output(JsonSchema $schema): array
    {
        return [
            'branch_id' => $schema->integer()->min(1)->required(),
            'date' => $schema->string()->required(),
            'class_type' => $schema->string()->required(),
            'requested_window' => $schema->string()->nullable()->required(),
            'truncated' => $schema->boolean()->required(),
            'teachers' => $schema->array()->items($schema->object([
                'teacher_id' => $schema->integer()->required(),
                'teacher_name' => $schema->string()->required(),
                'window_available' => $schema->boolean()->required(),
                'free_windows' => $schema->array()->items($schema->object([
                    'start_time' => $schema->string()->required(),
                    'end_time' => $schema->string()->required(),
                ])->withoutAdditionalProperties())->required(),
                'busy_slots' => $schema->array()->items($schema->object([
                    'start_time' => $schema->string()->required(),
                    'end_time' => $schema->string()->required(),
                    'same_campus' => $schema->boolean()->required(),
                    'class_type' => $schema->string()->required(),
                    'remaining_capacity' => $schema->integer()->min(0)->required(),
                ])->withoutAdditionalProperties())->required(),
            ])->withoutAdditionalProperties())->required(),
            'calendar_link' => $schema->string()->required(),
        ];
    }
}
