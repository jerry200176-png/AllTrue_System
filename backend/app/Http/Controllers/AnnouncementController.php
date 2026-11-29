<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\Campus;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\User;
use App\Support\Utf8mb3SearchSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 公告發布 (#3922 item 5, slice 1): director / super_admin write the rows the parent portal already reads
 * (ParentPortalController::dashboard). No hard delete: 停用 sets IsActive=false so the record stays.
 * Campus scope: a director writes only BranchID inside their own campuses (never null = all campuses);
 * super_admin may use null. A TargetStudentID must belong to a campus the actor may write.
 * Routes: role director,super_admin + require_campus (routes/api.php).
 */
class AnnouncementController extends Controller
{
    // Announcements.Title is varchar(100); no migration in this slice, so the cap is 100 not 120.
    private const TITLE_MAX = 100;
    private const CONTENT_MAX = 2000;

    public function index(Request $request): JsonResponse
    {
        $ids = $this->managedCampusIds($request);
        $scoped = fn () => Announcement::query()
            ->when($ids !== [], fn ($q) => $q->whereIn('BranchID', $ids)) // a director never lists all-campus rows
            ->orderByDesc('created_at')->orderByDesc('id');
        // Every active row (what parents see is never hidden) plus the latest 50 stopped ones.
        $rows = $scoped()->where('IsActive', true)->get()
            ->concat($scoped()->where('IsActive', false)->limit(50)->get());

        return response()->json(['data' => $this->present($rows)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        if ($error = $this->scopeError($request, $data)) {
            return $error;
        }
        $row = Announcement::create($data + ['IsActive' => true]);
        $this->audit($request, 'announcement.created', $row);

        return response()->json(['data' => $this->present(collect([$row]))[0]], 201);
    }

    public function update(Request $request, int $announcement): JsonResponse
    {
        $row = $this->findManaged($request, $announcement);
        if (!$row) {
            return response()->json(['message' => '找不到這則公告。'], 404);
        }
        $data = $this->validated($request);
        if ($error = $this->scopeError($request, $data)) {
            return $error;
        }
        $row->update($data);
        $this->audit($request, 'announcement.updated', $row);

        return response()->json(['data' => $this->present(collect([$row->fresh()]))[0]]);
    }

    public function deactivate(Request $request, int $announcement): JsonResponse
    {
        return $this->setActive($request, $announcement, false);
    }

    public function activate(Request $request, int $announcement): JsonResponse
    {
        return $this->setActive($request, $announcement, true);
    }

    private function setActive(Request $request, int $announcement, bool $active): JsonResponse
    {
        $row = $this->findManaged($request, $announcement);
        if (!$row) {
            return response()->json(['message' => '找不到這則公告。'], 404);
        }
        $row->update(['IsActive' => $active]);
        $this->audit($request, $active ? 'announcement.activated' : 'announcement.deactivated', $row);

        return response()->json(['data' => $this->present(collect([$row->fresh()]))[0]]);
    }

    /** Name search for the optional single student, limited to campuses the actor may write. */
    public function students(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 1) {
            return response()->json(['data' => []]);
        }
        $ids = $this->managedCampusIds($request);
        $query = Student::query()->when($ids !== [], fn ($s) => $s->whereIn('CampusID', $ids));
        if ($request->filled('campus_id')) {
            $query->where('CampusID', (int) $request->query('campus_id'));
        }
        // Literal match: % and _ in the typed name are not wildcards ('!' is the escape char; works on MySQL and SQLite).
        $term = Utf8mb3SearchSanitizer::forLike($q);
        if ($term === '') {
            return response()->json(['data' => []]);
        }
        $query->whereRaw("name LIKE ? ESCAPE '!'", ['%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%']);
        $rows = $query->orderBy('name')->limit(10)->get(['id', 'name', 'CampusID']);

        return response()->json(['data' => $rows->map(fn ($s) => [
            'id' => (int) $s->id, 'name' => (string) $s->name, 'campus_id' => (int) $s->CampusID,
        ])->values()]);
    }

    /** @return array{Title:string,Content:string,BranchID:?int,TargetStudentID:?int} */
    private function validated(Request $request): array
    {
        // Plain trimmed text. Both pages render with {{ }} (escaped), so tags are not stripped: 「成績 <80 分」 must survive.
        $request->merge([
            'title' => trim((string) $request->input('title', '')),
            'content' => trim((string) $request->input('content', '')),
        ]);
        $d = $request->validate([
            'title' => 'required|string|max:' . self::TITLE_MAX,
            'content' => 'required|string|max:' . self::CONTENT_MAX,
            'campus_id' => 'nullable|integer|min:1',
            'student_id' => 'nullable|integer|min:1',
        ], [
            'title.required' => '請填標題。', 'title.max' => '標題最多 ' . self::TITLE_MAX . ' 字。',
            'content.required' => '請填內容。', 'content.max' => '內容最多 ' . self::CONTENT_MAX . ' 字。',
        ]);

        return [
            'Title' => $d['title'],
            'Content' => $d['content'],
            'BranchID' => isset($d['campus_id']) ? (int) $d['campus_id'] : null,
            'TargetStudentID' => isset($d['student_id']) ? (int) $d['student_id'] : null,
        ];
    }

    /** The one place the campus rule lives; used by store and update. */
    private function scopeError(Request $request, array $data): ?JsonResponse
    {
        $ids = $this->managedCampusIds($request);
        $branch = $data['BranchID'];
        if ($ids !== []) { // director
            if ($branch === null) {
                return response()->json(['message' => '請選擇分校。只有總部可以發給所有分校。'], 422);
            }
            if (!in_array($branch, $ids, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        } elseif ($branch !== null && !Campus::query()->whereKey($branch)->exists()) {
            return response()->json(['message' => '找不到這個分校。'], 422);
        }
        if ($data['TargetStudentID'] !== null) {
            $campusId = Student::query()->whereKey($data['TargetStudentID'])->value('CampusID');
            $allowed = $campusId !== null && ($ids === [] || in_array((int) $campusId, $ids, true));
            if (!$allowed) {
                return response()->json(['message' => '找不到這位學生，或不在你的分校。'], 422);
            }
            if ($branch !== null && (int) $campusId !== $branch) {
                return response()->json(['message' => '這位學生不屬於所選分校。'], 422);
            }
        }

        return null;
    }

    private function findManaged(Request $request, int $id): ?Announcement
    {
        $ids = $this->managedCampusIds($request);

        return Announcement::query()->whereKey($id)
            ->when($ids !== [], fn ($q) => $q->whereIn('BranchID', $ids))->first();
    }

    /** @return int[] empty = every campus (super_admin) */
    private function managedCampusIds(Request $request): array
    {
        if ($request->attributes->get('auth_role') === 'super_admin') {
            return [];
        }
        $ids = array_values(array_map('intval', (array) $request->attributes->get('auth_campus_ids', [])));

        return $ids === [] ? [-1] : $ids; // an empty list grants no campus, never "all"
    }

    private function audit(Request $request, string $event, Announcement $row): void
    {
        $actor = $request->attributes->get('auth_user');
        SecurityAuditEvent::append($event, 'success', [
            'campus_id' => $row->BranchID, 'actor_type' => 'user',
            'actor_id' => $actor instanceof User ? $actor->id : null,
            'subject_type' => 'announcement', 'subject_id' => $row->id,
        ]);
    }

    private function present($rows): array
    {
        $campuses = Campus::query()->whereIn('id', $rows->pluck('BranchID')->filter()->unique())->pluck('name', 'id');
        $students = Student::query()->whereIn('id', $rows->pluck('TargetStudentID')->filter()->unique())->pluck('name', 'id');

        return $rows->map(fn ($r) => [
            'id' => (int) $r->id,
            'title' => (string) $r->Title,
            'content' => (string) $r->Content,
            'campus_id' => $r->BranchID !== null ? (int) $r->BranchID : null,
            'campus_name' => $r->BranchID !== null ? ($campuses[$r->BranchID] ?? null) : null,
            'student_id' => $r->TargetStudentID !== null ? (int) $r->TargetStudentID : null,
            'student_name' => $r->TargetStudentID !== null ? ($students[$r->TargetStudentID] ?? null) : null,
            'is_active' => (bool) $r->IsActive,
            'created_at' => optional($r->created_at)->toIso8601String(),
        ])->values()->all();
    }
}
