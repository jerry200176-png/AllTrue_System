<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ChecksCampusAccess;
use App\Models\CurriculumTemplate;
use App\Models\CurriculumTemplateUnit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** 教材範本庫 (#4970 step 2). Reads: director+teacher; writes: director. Campus-scoped; archive, never delete. */
class CurriculumTemplateController extends Controller
{
    use ChecksCampusAccess;

    private const GRADES = ['P1', 'P2', 'P3', 'P4', 'P5', 'P6', 'J1', 'J2', 'J3', 'H1', 'H2', 'H3'];

    public function index(Request $request): JsonResponse
    {
        $campusId = (int) $request->input('campus_id');
        if (!$this->campusAllowed($request, $campusId)) {
            return $this->forbidden();
        }
        $q = CurriculumTemplate::query()->where('campus_id', $campusId)->withCount('units');
        // Archived templates only show when asked for explicitly.
        if ($request->filled('status')) {
            $request->validate(['status' => [Rule::in(CurriculumTemplate::STATUSES)]]);
            $q->where('status', (string) $request->input('status'));
        } else {
            $q->whereIn('status', ['draft', 'active']);
        }
        foreach (['subject', 'grade'] as $f) {
            if ($request->filled($f)) {
                $q->where($f, (string) $request->input($f));
            }
        }

        return response()->json([
            'data' => $q->orderBy('subject')->orderBy('grade')->orderByDesc('id')->get(),
            'can_create_with_units' => $this->isDirector($request),
        ]);
    }

    public function show(Request $request, CurriculumTemplate $template): JsonResponse
    {
        if (!$this->campusAllowed($request, (int) $template->campus_id)) {
            return $this->forbidden();
        }

        $template->load('units');

        return response()->json(['data' => $template] + ($this->isDirector($request)
            ? ['edit_revision' => $this->editRevision($template)] : []));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->createTemplate($request, false);
    }

    public function storeOutline(Request $request): JsonResponse
    {
        return $this->createTemplate($request, true);
    }

    private function createTemplate(Request $request, bool $outline): JsonResponse
    {
        if (!$this->isDirector($request)) {
            return $this->forbidden();
        }
        $data = $this->validated($request, true);
        if (!$this->campusAllowed($request, (int) $data['campus_id'])) {
            return $this->forbidden();
        }
        $data['created_by'] = (int) ($request->attributes->get('auth_user')->id ?? 0);

        // Older clients create metadata first. An inline creation must never publish a partial template.
        if (!$outline) {
            $request->validate(['units' => ['missing'], 'edit_revision' => ['missing']]);

            return response()->json(['data' => CurriculumTemplate::create($data)], 201);
        }
        $units = $this->validatedUnits($request, ($data['status'] ?? 'draft') === 'active');
        $template = DB::transaction(function () use ($data, $units) {
            $template = CurriculumTemplate::create($data);
            $this->insertUnits($template, $units);

            return $template->load('units');
        });

        return response()->json(['data' => $template], 201);
    }

    public function update(Request $request, CurriculumTemplate $template): JsonResponse
    {
        return $this->editTemplate($request, $template, false);
    }

    public function updateOutline(Request $request, CurriculumTemplate $template): JsonResponse
    {
        return $this->editTemplate($request, $template, true);
    }

    private function editTemplate(Request $request, CurriculumTemplate $template, bool $outline): JsonResponse
    {
        if (!$this->isDirector($request) || !$this->campusAllowed($request, (int) $template->campus_id)) {
            return $this->forbidden();
        }
        $data = $this->validated($request, false);
        if (!$outline) {
            $request->validate(['units' => ['missing'], 'edit_revision' => ['missing']]);
            $template->update($data);

            return response()->json(['data' => $template->fresh()]);
        }
        $edit = $request->validate([
            'edit_revision' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'status' => ['required', Rule::in(CurriculumTemplate::STATUSES)],
        ]);
        // An archived rename retains its original units. Check that state again under lock.
        $units = $edit['status'] === 'archived' && !$request->exists('units')
            ? null : $this->validatedUnits($request, $edit['status'] === 'active');

        // A status transition and its outline are a single edit. The revision also
        // covers unit-only edits made by older clients in the same clock second.
        return DB::transaction(function () use ($request, $template, $data, $edit, $units): JsonResponse {
            $current = CurriculumTemplate::query()->whereKey($template->id)->lockForUpdate()->firstOrFail();
            if (!$this->campusAllowed($request, (int) $current->campus_id)) {
                return $this->forbidden();
            }
            $current->load('units');
            if (!hash_equals($this->editRevision($current), $edit['edit_revision'])) {
                return response()->json(['message' => '範本已變動，請重新載入後核對'], 409);
            }
            $preserve = $current->status === 'archived' && $edit['status'] === 'archived';
            if ($preserve !== ($units === null)) {
                return response()->json(['message' => $preserve ? '已封存的範本不能改單元，請先改回草稿或使用中' : '請提供完整單元'], 422);
            }
            $current->update($data);
            if ($units !== null) {
                $this->replaceLockedUnits($current, $units);
            }

            return response()->json(['data' => $current->fresh()->load('units')]);
        });
    }

    /** Replace every unit in one call; the array order is the sort order. All or nothing. */
    public function replaceUnits(Request $request, CurriculumTemplate $template): JsonResponse
    {
        if (!$this->isDirector($request) || !$this->campusAllowed($request, (int) $template->campus_id)) {
            return $this->forbidden();
        }
        $units = $this->validatedUnits($request);

        $blocked = false;
        DB::transaction(function () use ($template, $units, &$blocked) {
            // Lock the template row so concurrent saves serialize and archive state is read fresh.
            $locked = CurriculumTemplate::query()->whereKey($template->id)->lockForUpdate()->first();
            if ($locked === null || $locked->status === 'archived') {
                $blocked = true;

                return;
            }
            $this->replaceLockedUnits($locked, $units);
        });

        if ($blocked) {
            return response()->json(['message' => '已封存的範本不能再改單元，請先改回草稿或使用中'], 422);
        }

        return response()->json(['data' => $template->fresh()->load('units')]);
    }

    public function archive(Request $request, CurriculumTemplate $template): JsonResponse
    {
        if (!$this->isDirector($request) || !$this->campusAllowed($request, (int) $template->campus_id)) {
            return $this->forbidden();
        }
        $template->update(['status' => 'archived']);

        return response()->json(['data' => $template->fresh()]);
    }

    private function validatedUnits(Request $request, bool $requireUnits = false): array
    {
        $units = $request->validate([
            'units' => ['present', 'array', $requireUnits ? 'min:1' : 'min:0', 'max:80'],
            'units.*.title' => ['required', 'string', 'max:120'],
            'units.*.note' => ['nullable', 'string', 'max:255'],
            'units.*.exam_sequence' => ['nullable', 'integer', 'between:1,3'],
        ])['units'];
        foreach ($units as $u) {
            if (trim((string) $u['title']) === '') {
                throw ValidationException::withMessages(['units' => '單元名稱不能空白']);
            }
        }

        return $units;
    }

    /** Called with the template row locked by both the editor and legacy unit-only PUT. */
    private function replaceLockedUnits(CurriculumTemplate $template, array $units): void
    {
        CurriculumTemplateUnit::query()->where('template_id', $template->id)->delete();
        $this->insertUnits($template, $units);
        $template->touch();
    }

    /** Fingerprint the loaded template and its ordered units, never a permission check. */
    private function editRevision(CurriculumTemplate $template): string
    {
        return hash('sha256', $template->toJson(JSON_THROW_ON_ERROR));
    }

    private function insertUnits(CurriculumTemplate $template, array $units): void
    {
        foreach (array_values($units) as $i => $u) {
            $note = trim((string) ($u['note'] ?? ''));
            CurriculumTemplateUnit::create([
                'template_id' => $template->id,
                'sort_order' => $i + 1,
                'title' => trim((string) $u['title']),
                'note' => $note === '' ? null : $note,
                'exam_sequence' => $u['exam_sequence'] ?? null,
            ]);
        }
    }

    private function validated(Request $request, bool $full): array
    {
        $req = $full ? 'required' : 'sometimes';

        return $request->validate([
            'campus_id' => $full ? ['required', 'integer', 'min:1'] : ['prohibited'],
            'subject' => [$req, 'string', 'max:40'],
            'grade' => [$req, Rule::in(self::GRADES)],
            'publisher' => ['nullable', 'string', 'max:40'],
            'academic_year' => ['nullable', 'integer', 'between:100,200'],
            'semester' => ['nullable', Rule::in([1, 2])],
            'title' => [$req, 'string', 'min:1', 'max:120'],
            // A new template starts as draft/active; archiving goes through archive() (update may restore).
            'status' => ['sometimes', Rule::in($full ? ['draft', 'active'] : CurriculumTemplate::STATUSES)],
        ]);
    }

}
