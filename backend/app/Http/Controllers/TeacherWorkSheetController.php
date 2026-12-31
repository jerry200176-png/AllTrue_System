<?php

namespace App\Http\Controllers;

use App\Models\Campus;
use App\Services\StaffCapabilityAuthorizer;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** #6831. Each save is a complete review copy. Nothing here posts attendance or pays hours. */
class TeacherWorkSheetController extends Controller
{
    public function staff(Request $request): JsonResponse
    {
        [$month, $name] = $this->scope($request, false);
        $versions = DB::table('teacher_work_sheets')->where($month)
            ->selectRaw('teacher_id, MAX(version) AS version')->groupBy('teacher_id');
        [$hidden, $histories] = $this->aliases($month);
        $staff = $this->members($month['campus_id'])->whereNotIn('u.id', $hidden)
            ->leftJoinSub($versions, 'v', 'v.teacher_id', '=', 'u.id')
            ->orderBy('u.Name')->orderBy('u.id')
            ->get(['u.id', 'u.Name', 'v.version'])
            ->map(fn ($row) => [
                'teacher_id' => (int) $row->id, 'name' => $row->Name, 'version' => (int) $row->version,
                'has_director_history' => isset($histories[$row->id]),
            ]);

        return response()->json($month + ['campus_name' => $name, 'staff' => $staff])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request): JsonResponse
    {
        [$scope] = $this->scope($request);
        $data = $request->validate(['version' => 'sometimes|integer|min:1', 'director_history' => 'sometimes|boolean']);
        $director = $this->requireMember($scope);
        $history = $request->boolean('director_history');
        abort_if($history && $director === null, 404);

        return $this->sheet($scope, isset($data['version']) ? (int) $data['version'] : null,
            directorHistory: $history ? $director : null);
    }

    public function store(Request $request): JsonResponse
    {
        [$scope] = $this->scope($request);
        $data = $request->validate([
            'base_version' => 'required|integer|min:0',
            'director_history' => 'missing',
            'withdraw' => 'sometimes|boolean',
            'entries' => 'present|array|list|max:124',
            'entries.*' => 'required|array:date,start,end,reason,note',
            'entries.*.date' => 'required|date_format:Y-m-d',
            'entries.*.start' => 'required|date_format:H:i',
            'entries.*.end' => 'required|date_format:H:i',
            'entries.*.reason' => 'required|string|max:500',
            'entries.*.note' => 'nullable|string|max:500',
        ]);
        $entries = $this->rows($data['entries'], $scope['year_month']);
        $base = (int) $data['base_version'];
        $withdraw = ($data['withdraw'] ?? false) === true;
        if ($withdraw !== ($entries === []) || ($withdraw && $base < 1)) {
            throw ValidationException::withMessages(['entries' => '請填寫時段，只有確認撤回已儲存的版本時才能留空。']);
        }
        $actor = (int) $request->attributes->get('auth_user')->id;

        return DB::transaction(function () use ($scope, $base, $entries, $actor) {
            // Serialize even two first submissions, when there is no worksheet row yet.
            $this->requireMember($scope, true);
            $last = DB::table('teacher_work_sheets')->where($scope)->orderByDesc('version')->lockForUpdate()->first();
            $version = (int) ($last->version ?? 0);
            if ($last && in_array($base, [$version, $version - 1], true)
                && ($base === $version || (int) $last->saved_by === $actor)
                && $this->rows(json_decode($last->entries, true, 512, JSON_THROW_ON_ERROR), $scope['year_month']) === $entries) {
                return $this->sheet($scope);
            }
            if ($base !== $version) {
                return response()->json(['message' => '核對表已有新版，請先查看最新內容。', 'latest_version' => $version], 409);
            }

            DB::table('teacher_work_sheets')->insert($scope + [
                'version' => $version + 1, 'entries' => json_encode($entries, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'saved_by' => $actor, 'saved_at' => now(),
            ]);

            return $this->sheet($scope, null, 201);
        }, 3);
    }

    private function scope(Request $request, bool $withEmployee = true): array
    {
        $data = $request->validate([
            'campus_id' => 'required|integer|min:1',
            'year_month' => ['required', 'string', 'regex:/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D'],
        ] + ($withEmployee ? ['teacher_id' => 'required|integer|min:1'] : []));
        $campus = (int) $data['campus_id'];
        abort_unless($request->attributes->get('auth_role') === 'super_admin'
            || in_array($campus, $request->attributes->get('auth_campus_ids', []), true), 403);

        $scope = ['campus_id' => $campus, 'year_month' => $data['year_month']];
        if ($withEmployee) {
            $scope['teacher_id'] = (int) $data['teacher_id'];
        }

        $name = Campus::query()->whereKey($campus)->value('name');
        abort_if($name === null, 404);
        abort_unless(Schema::hasTable('teacher_work_sheets'), 503, '線上核對表暫時無法使用。');

        return [$scope, $name];
    }

    /** Use the branch's approved employee roster, including those with zero punches that month. */
    private function members(int $campus): Builder
    {
        return DB::table('User as u')->whereIn('u.type', ['T', 'D'])
            ->whereIn('u.id', DB::table('UserCampus')->select('UserID')->where('CampusID', $campus)
                ->where(fn ($q) => $q->where('Approved', true)->orWhereNull('Approved')));
    }

    /**
     * A director who linked their own teacher account (#2908) is one person.
     * Both accounts must already belong to this campus. Never infer identity
     * from a name, move an existing sheet or let a role grant add a member.
     */
    private function aliases(array $scope): array
    {
        $campus = $scope['campus_id'];
        $pairs = DB::table('user_capability_grants')->where('campus_id', $campus)
            ->where('capability', StaffCapabilityAuthorizer::CAP_DIRECTOR)->whereNull('revoked_at')
            ->whereIn('granted_by', $this->members($campus)->where('u.type', 'D')->select('u.id'))
            ->whereIn('user_id', $this->members($campus)->where('u.type', 'T')->select('u.id'))
            ->get(['user_id', 'granted_by']);
        if ($pairs->isEmpty()) {
            return [[], []];
        }

        $started = DB::table('teacher_work_sheets')->where('campus_id', $campus)->where('year_month', $scope['year_month'])
            ->distinct()->pluck('teacher_id')->flip();
        $hidden = $histories = [];
        foreach ($pairs as $pair) {
            $teacher = (int) $pair->user_id;
            $director = (int) $pair->granted_by;
            if ($started->has($director) && ! $started->has($teacher)) {
                $hidden[] = $teacher;
                continue;
            }
            $hidden[] = $director;
            if ($started->has($director)) {
                // Two sheets predate the link. Keep the director's sheet readable only through the teacher.
                $histories[$teacher] = $director;
            }
        }

        return [$hidden, $histories];
    }

    private function requireMember(array $scope, bool $lock = false): ?int
    {
        $member = $this->members($scope['campus_id'])->where('u.id', $scope['teacher_id']);
        if ($lock) {
            $member->lockForUpdate();
        }
        abort_if($member->first(['u.id']) === null, 404);
        [$hidden, $histories] = $this->aliases($scope);
        abort_if(in_array($scope['teacher_id'], $hidden, true), 404);

        return $histories[$scope['teacher_id']] ?? null;
    }

    private function rows(array $rows, string $month): array
    {
        $sorted = [];
        foreach ($rows as $row) {
            $sorted[] = [
                'date' => $row['date'], 'start' => $row['start'], 'end' => $row['end'],
                'reason' => trim($row['reason']), 'note' => trim($row['note'] ?? ''),
            ];
        }
        usort($sorted, fn ($a, $b) => [$a['date'], $a['start']] <=> [$b['date'], $b['start']]);
        $previous = null;
        foreach ($sorted as $row) {
            if (!str_starts_with($row['date'], $month.'-') || $row['start'] >= $row['end']
                || ($previous && $previous['date'] === $row['date'] && $previous['end'] > $row['start'])) {
                throw ValidationException::withMessages(['entries' => '請填當月日期、同日先上班再下班，時段不可重疊。']);
            }
            $previous = $row;
        }

        return $sorted;
    }

    private function sheet(array $scope, ?int $version = null, int $status = 200, ?int $directorHistory = null): JsonResponse
    {
        $source = $directorHistory === null ? $scope : ['teacher_id' => $directorHistory] + $scope;
        $rows = DB::table('teacher_work_sheets')->where($source);
        $latest = (int) (clone $rows)->max('version');
        $v = $version ?? $latest;
        $sheet = null;
        if ($v > 0) {
            $row = $rows->leftJoin('User as author', 'author.id', '=', 'teacher_work_sheets.saved_by')
                ->where('version', $v)->first(['version', 'entries', 'saved_at', 'author.Name as author_name']);
            abort_if($row === null, 404);
            $entries = json_decode($row->entries, true, 512, JSON_THROW_ON_ERROR);
            $sheet = [
                'version' => (int) $row->version, 'saved_by' => $row->author_name, 'saved_at' => $row->saved_at,
                'entries' => $entries, 'withdrawn' => $entries === [],
            ];
        }

        return response()->json($scope + [
            'latest_version' => $latest, 'sheet' => $sheet, 'director_history' => $directorHistory !== null,
        ], $status)
            ->header('Cache-Control', 'private, no-store');
    }
}
