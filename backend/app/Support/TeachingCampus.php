<?php

namespace App\Support;

use App\Models\Student;
use App\Models\StudentClass;
use App\Models\SystemSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * #5776 cross-campus teaching. A course is billed at the student's campus and may be taught at a partner campus
 * (StudentClass.teaching_campus_id; NULL = the student's campus). Partners are a super_admin setting in
 * SystemSetting (key campus_partners, JSON list of id pairs, symmetric). The pair is checked only when the column is
 * written; SQL never joins the setting. PR-A: validation and pickers only; the schedule guard does not read it yet.
 */
final class TeachingCampus
{
    public const SETTING_KEY = 'campus_partners';

    /** Founder 2026-11-29: start with campus 11 <-> 13. */
    public const DEFAULT_PAIRS = [[11, 13]];

    /** Roles that may set a teaching campus (the course's billing-campus staff). */
    private const WRITER_ROLES = ['director', 'super_admin'];

    /** @return array<int, array{0:int,1:int}> sorted, de-duplicated pairs; no setting row = DEFAULT_PAIRS */
    public static function pairs(bool $lock = false): array
    {
        $raw = $lock ? SystemSetting::query()->whereKey(self::SETTING_KEY)->sharedLock()->value('value')
            : SystemSetting::get(self::SETTING_KEY);
        $decoded = $raw === null ? self::DEFAULT_PAIRS : json_decode((string) $raw, true);

        return self::normalizePairs(is_array($decoded) ? $decoded : []) ?? [];
    }

    /**
     * @param  array<int, mixed>  $pairs
     * @return array<int, array{0:int,1:int}>|null null when any entry is not two distinct positive ids
     */
    public static function normalizePairs(array $pairs): ?array
    {
        $out = [];
        foreach ($pairs as $pair) {
            if (!is_array($pair) || count($pair) !== 2) {
                return null;
            }
            [$a, $b] = array_map(fn ($v) => filter_var($v, FILTER_VALIDATE_INT), array_values($pair));
            if (!is_int($a) || !is_int($b) || $a <= 0 || $b <= 0 || $a === $b) {
                return null;
            }
            $out[min($a, $b) . '-' . max($a, $b)] = [min($a, $b), max($a, $b)];
        }
        ksort($out);

        return array_values($out);
    }

    /**
     * $campusId plus the campuses that count as the same place for the cross-campus clash rule
     * (perfflags.clash_exempt_campus_pairs). Not the partner list: partners still clash, these do not.
     *
     * @return list<int>
     */
    public static function sameSiteIds(int $campusId): array
    {
        $ids = [$campusId];
        foreach (self::clashExemptPairs() as [$a, $b]) {
            if ($a === $campusId || $b === $campusId) {
                $ids[] = $a === $campusId ? $b : $a;
            }
        }

        $ids = array_values(array_unique($ids));
        sort($ids); // one order for every caller: the locked per-campus reads take their locks in the same order from both campuses

        return $ids;
    }

    /**
     * @param  array<int, int|string>  $campusIds
     * @return list<int> the campuses plus every campus on the same site as one of them
     */
    public static function withSameSite(array $campusIds): array
    {
        return array_values(array_unique(array_merge([], ...array_map(fn ($id) => self::sameSiteIds((int) $id), array_values($campusIds)))));
    }

    /**
     * #5855: the campus whose lists (calendar, course management) show a course with no teaching campus. A room decides it
     * (room-first rule), except a room at another campus of the student's own site: rooms are shared there, so the
     * course stays at the student's campus. Arguments are SQL column references (alias.column), never user input.
     */
    public static function listCampusSql(string $roomCampus, string $studentCampus): string
    {
        foreach ([$roomCampus, $studentCampus] as $column) {
            if (!preg_match('/^\w+\.\w+$/', $column)) {
                throw new \InvalidArgumentException('listCampusSql takes alias.column references only');
            }
        }
        $sameSite = array_map(
            fn (array $p): string => "({$roomCampus} IN ({$p[0]}, {$p[1]}) AND {$studentCampus} IN ({$p[0]}, {$p[1]}))",
            self::clashExemptPairs()
        );

        return "CASE WHEN {$roomCampus} IS NULL" . ($sameSite ? ' OR ' . implode(' OR ', $sameSite) : '')
            . " THEN {$studentCampus} ELSE {$roomCampus} END";
    }

    /** @return list<array{0:int,1:int}> perfflags.clash_exempt_campus_pairs ("11-13,2-5"); malformed entries are ignored */
    public static function clashExemptPairs(): array
    {
        $pairs = [];
        foreach (explode(',', (string) config('perfflags.clash_exempt_campus_pairs', '')) as $pair) {
            $p = array_map('intval', explode('-', trim($pair)));
            if (count($p) === 2 && $p[0] > 0 && $p[1] > 0 && $p[0] !== $p[1]) {
                $pairs[] = $p;
            }
        }

        return $pairs;
    }

    public static function arePartners(int $a, int $b, bool $lock = false): bool
    {
        return $a > 0 && $b > 0 && $a !== $b && in_array([min($a, $b), max($a, $b)], self::pairs($lock), true);
    }

    /** @return list<int> distinct partner campus IDs for $campusId */
    public static function partnerIds(int $campusId): array
    {
        if ($campusId <= 0) {
            return [];
        }
        $partners = [];
        foreach (self::pairs() as [$a, $b]) {
            if ($a === $campusId) {
                $partners[] = $b;
            } elseif ($b === $campusId) {
                $partners[] = $a;
            }
        }

        return array_values(array_unique($partners));
    }

    public static function effectiveCampusId(StudentClass $course, int $studentCampusId): int
    {
        $teaching = (int) ($course->getAttribute('teaching_campus_id') ?? 0);

        return $teaching > 0 ? $teaching : $studentCampusId;
    }

    /** Scope a StudentClass query to courses taught at $teachingCampusId for a student billed at $studentCampusId. */
    public static function scopeStudentCourseToCampus(mixed $query, int $studentCampusId, int $teachingCampusId): void
    {
        if ($studentCampusId === $teachingCampusId) {
            $query->where(fn ($loc) => $loc->whereNull('teaching_campus_id')->orWhere('teaching_campus_id', $teachingCampusId));
        } else {
            $query->where('teaching_campus_id', $teachingCampusId);
        }
    }

    /**
     * The teaching campus a write asks for, checked against the billing campus.
     *
     * @return array{0: ?int, 1: ?string} [value to store (NULL = the student's campus), refusal message]
     */
    public static function requested(mixed $raw, int $studentCampusId, ?string $role): array
    {
        if ($raw === null || $raw === '') {
            return [null, null];
        }
        $id = filter_var($raw, FILTER_VALIDATE_INT);
        if (!is_int($id) || $id <= 0) {
            return [null, '上課分校格式不正確。沒有變更任何資料。'];
        }
        if (in_array($id, self::sameSiteIds($studentCampusId), true)) {
            return [null, null]; // one fact, one form: the student's own campus (or its site, #5855) is stored as NULL
        }
        if (!in_array($role, self::WRITER_ROLES, true)) {
            return [null, '只有主任可以設定上課分校。沒有變更任何資料。'];
        }
        if (!self::arePartners($studentCampusId, $id)) {
            return [null, '這個分校不是學生所屬分校的合作分校，不能設為上課分校。沒有變更任何資料。'];
        }

        return [$id, null];
    }

    public static function partnerTeacherRefusal(int $teacherId, int $billingCampusId, int $teachingCampusId, bool $lock = false): ?string
    {
        return self::arePartners($billingCampusId, $teachingCampusId, $lock)
            ? self::teacherRefusal($teacherId, $teachingCampusId, $lock)
            : '這個上課分校已不是合作分校，請重新選擇上課分校。';
    }

    /** Same approval rule as UserCampus::isApproved, including legacy NULL links. */
    private static function approvedBindings(int $campusId): \Illuminate\Database\Query\Builder
    {
        return DB::table('UserCampus')->where('CampusID', $campusId)
            ->where(fn ($q) => $q->where('Approved', true)->orWhereNull('Approved'));
    }

    /** An active teacher (type T) bound to the teaching campus, else a refusal. */
    public static function teacherRefusal(int $teacherId, int $teachingCampusId, bool $lock = false): ?string
    {
        $active = $teacherId > 0 && DB::table('User')->where('id', $teacherId)->where('type', 'T')
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))
            ->when($lock, fn ($q) => $q->sharedLock())->exists();
        if (!$active) {
            return '請選擇在職老師。沒有變更任何資料。';
        }
        $bound = self::approvedBindings($teachingCampusId)->where('UserID', $teacherId)
            ->when($lock, fn ($q) => $q->sharedLock())->exists();

        return $bound ? null : '所選老師沒有綁定上課分校。沒有變更任何資料。';
    }

    /**
     * A successor of $source (renewal, next tutoring period) keeps its teaching campus only while the partner pair and
     * the teacher's binding still hold; the refusal message otherwise. NULL source: nothing to check.
     */
    public static function successorRefusal(StudentClass $source): ?string
    {
        $teachingCampusId = (int) ($source->getAttribute('teaching_campus_id') ?? 0);
        if ($teachingCampusId <= 0) {
            return null;
        }
        $billingCampusId = (int) (DB::table('Student')->where('id', (int) $source->getAttribute('StudentID'))->value('CampusID') ?? 0);

        return !self::arePartners($billingCampusId, $teachingCampusId)
            ? '上課分校已不是學生所屬分校的合作分校，不能延續到下一期；請先改上課分校。沒有變更任何資料。'
            : self::teacherRefusal((int) ($source->getAttribute('TeacherID') ?? 0), $teachingCampusId);
    }

    /** Copy the teaching campus onto a successor (not in $fillable, so payload copies drop it). Call successorRefusal() first. */
    public static function carry(StudentClass $source, StudentClass $successor): void
    {
        $teachingCampusId = (int) ($source->getAttribute('teaching_campus_id') ?? 0);
        if ($teachingCampusId > 0) {
            $successor->forceFill(['teaching_campus_id' => $teachingCampusId])->save();
        }
    }

    /** Courses whose stored teaching campus is not (any longer) a partner of the student's campus. */
    public static function unpartneredCourseCount(): int
    {
        $count = 0;
        $rows = DB::table('StudentClass as sc')->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->whereNotNull('sc.teaching_campus_id')
            ->groupBy('st.CampusID', 'sc.teaching_campus_id')
            ->get(['st.CampusID as billing', 'sc.teaching_campus_id as teaching', DB::raw('COUNT(*) as n')]);
        foreach ($rows as $row) {
            if (!self::arePartners((int) $row->billing, (int) $row->teaching)) {
                $count += (int) $row->n;
            }
        }

        return $count;
    }

    public static function roomRefusal(?int $roomId, int $teachingCampusId): ?string
    {
        if (!$roomId) {
            return null;
        }
        $roomCampusId = DB::table('rooms')->where('id', $roomId)->value('campus_id');

        return $roomCampusId !== null && !in_array((int) $roomCampusId, self::sameSiteIds($teachingCampusId), true) // #5855: one site shares rooms
            ? '所選教室不在上課分校。沒有變更任何資料。'
            : null;
    }

    /**
     * Picker widening: the partner campus a teacher/room picker may list for ?teaching_campus_id=&student_id=, or null
     * when the caller may not (no writer role, student outside the caller's campuses, or not a partner). The student's
     * campus is re-derived here; the client's word for it is never used.
     */
    public static function pickerCampus(Request $request): ?int
    {
        $role = $request->attributes->get('auth_role');
        $campusId = filter_var($request->input('teaching_campus_id'), FILTER_VALIDATE_INT);
        $studentId = filter_var($request->input('student_id'), FILTER_VALIDATE_INT);
        if (!in_array($role, self::WRITER_ROLES, true) || !is_int($campusId) || !is_int($studentId) || $studentId <= 0) {
            return null;
        }
        $studentCampusId = (int) (Student::where('id', $studentId)->value('CampusID') ?? 0);
        $callerCampusIds = array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
        if ($studentCampusId <= 0 || ($role !== 'super_admin' && !in_array($studentCampusId, $callerCampusIds, true))) {
            return null;
        }

        return $campusId === $studentCampusId || self::arePartners($studentCampusId, $campusId) ? $campusId : null;
    }

    /** @return array<int, array{id:int, name:string}> active teachers bound to the campus; id and name only */
    public static function teacherOptions(int $campusId): array
    {
        return DB::table('User')->where('type', 'T')
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))
            ->whereIn('id', self::approvedBindings($campusId)->select('UserID'))
            ->orderBy('Name')->get(['id', 'Name'])
            ->map(fn ($t) => ['id' => (int) $t->id, 'name' => (string) $t->Name])->all();
    }

    /** @return array<int, array{id:int, name:string, capacity:int}> active rooms of the campus */
    public static function roomOptions(int $campusId): array
    {
        return DB::table('rooms')->where('campus_id', $campusId)->where('is_active', true)
            ->orderBy('name')->get(['id', 'name', 'capacity'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'name' => (string) $r->name, 'capacity' => (int) $r->capacity])->all();
    }
}
