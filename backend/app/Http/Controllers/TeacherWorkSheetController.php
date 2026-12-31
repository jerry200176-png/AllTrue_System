<?php

namespace App\Http\Controllers;

use App\Models\Campus;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** #6831. Each save is a complete review copy. Nothing here posts attendance or pays hours. */
class TeacherWorkSheetController extends Controller
{
    public function staff(Request $request): JsonResponse
    {
        [$month, $name] = $this->scope($request, false);
        $versions = DB::table('teacher_work_sheets')->where($month)
            ->selectRaw('teacher_id, MAX(version) AS version')->groupBy('teacher_id');
        $staff = $this->members($month['campus_id'])
            ->leftJoinSub($versions, 'v', 'v.teacher_id', '=', 'u.id')
            ->orderBy('u.Name')->orderBy('u.id')
            ->get(['u.id', 'u.Name', 'v.version'])
            ->map(fn ($row) => ['teacher_id' => (int) $row->id, 'name' => $row->Name, 'version' => (int) $row->version]);

        return response()->json($month + ['campus_name' => $name, 'staff' => $staff])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request): JsonResponse
    {
        [$scope] = $this->scope($request);
        $data = $request->validate(['version' => 'sometimes|integer|min:1']);
        abort_unless($this->members($scope['campus_id'])->where('u.id', $scope['teacher_id'])->exists(), 404);

        return $this->sheet($scope, isset($data['version']) ? (int) $data['version'] : null);
    }

    public function store(Request $request): JsonResponse
    {
        [$scope] = $this->scope($request);
        $data = $request->validate([
            'base_version' => 'required|integer|min:0',
            'entries' => 'required|array|list|min:1|max:124',
            'entries.*' => 'required|array:date,start,end,reason,note',
            'entries.*.date' => 'required|date_format:Y-m-d',
            'entries.*.start' => 'required|date_format:H:i',
            'entries.*.end' => 'required|date_format:H:i',
            'entries.*.reason' => 'required|string|max:500',
            'entries.*.note' => 'nullable|string|max:500',
        ]);
        $entries = $this->rows($data['entries'], $scope['year_month']);
        $base = (int) $data['base_version'];
        $actor = (int) $request->attributes->get('auth_user')->id;

        return DB::transaction(function () use ($scope, $base, $entries, $actor) {
            // Serialize even two first submissions, when there is no worksheet row yet.
            $member = $this->members($scope['campus_id'])->where('u.id', $scope['teacher_id'])
                ->lockForUpdate()->first(['u.id']);
            abort_if($member === null, 404);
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

        return [$scope, $name];
    }

    /** Use the branch's approved employee roster, including those with zero punches that month. */
    private function members(int $campus): Builder
    {
        return DB::table('User as u')->whereIn('u.type', ['T', 'D'])
            ->whereIn('u.id', DB::table('UserCampus')->select('UserID')->where('CampusID', $campus)
                ->where(fn ($q) => $q->where('Approved', true)->orWhereNull('Approved')));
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

    private function sheet(array $scope, ?int $version = null, int $status = 200): JsonResponse
    {
        $rows = DB::table('teacher_work_sheets')->where($scope);
        $latest = (int) (clone $rows)->max('version');
        $v = $version ?? $latest;
        $sheet = null;
        if ($v > 0) {
            $row = $rows->leftJoin('User as author', 'author.id', '=', 'teacher_work_sheets.saved_by')
                ->where('version', $v)->first(['version', 'entries', 'saved_at', 'author.Name as author_name']);
            abort_if($row === null, 404);
            $sheet = [
                'version' => (int) $row->version, 'saved_by' => $row->author_name, 'saved_at' => $row->saved_at,
                'entries' => json_decode($row->entries, true, 512, JSON_THROW_ON_ERROR),
            ];
        }

        return response()->json($scope + ['latest_version' => $latest, 'sheet' => $sheet], $status)
            ->header('Cache-Control', 'private, no-store');
    }
}
