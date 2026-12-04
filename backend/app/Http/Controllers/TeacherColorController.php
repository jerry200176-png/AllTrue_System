<?php

namespace App\Http\Controllers;

use App\Models\SystemSetting;
use App\Services\StaffCapabilityAuthorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Founder 2026-12-04: a director picks the calendar colour of a teacher. One colour per teacher, seen by everyone;
 * a teacher with no choice keeps the automatic colour. Stored as one JSON map in system_settings (no migration).
 */
class TeacherColorController extends Controller
{
    private const KEY = 'calendar.teacher_colors';

    public function index(Request $request): JsonResponse
    {
        return response()->json(['colors' => (object) $this->visible($request, $this->saved())]);
    }

    public function update(Request $request, int $teacherId): JsonResponse
    {
        $data = $request->validate(['color' => ['present', 'nullable', 'regex:/^#[0-9a-fA-F]{6}$/']]);
        // A director changes only teachers with an approved link to one of their campuses; super_admin any teacher.
        if (!$this->mayTouch($request, $teacherId)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $colors = DB::transaction(function () use ($teacherId, $data) {
            SystemSetting::query()->whereKey(self::KEY)->lockForUpdate()->first();
            $colors = $this->saved();
            if ($data['color'] === null) {
                unset($colors[$teacherId]);
            } else {
                $colors[$teacherId] = strtoupper($data['color']);
            }
            SystemSetting::set(self::KEY, json_encode((object) $colors));

            return $colors;
        });

        return response()->json(['colors' => (object) $this->visible($request, $colors)]);
    }

    private function mayTouch(Request $request, int $teacherId): bool
    {
        return $request->attributes->get('auth_role') === 'super_admin' || app(StaffCapabilityAuthorizer::class)
            ->hasApprovedCampusLink($teacherId, array_map('intval', (array) $request->attributes->get('auth_campus_ids', [])));
    }

    /**
     * Only the colours of teachers of the caller's campuses leave the server.
     * ponytail: one link check per saved colour (tens of rows); batch the lookup if the map grows past a few hundred.
     *
     * @param  array<int|string, string>  $colors
     * @return array<int|string, string>
     */
    private function visible(Request $request, array $colors): array
    {
        return array_filter($colors, fn ($id) => $this->mayTouch($request, (int) $id), ARRAY_FILTER_USE_KEY);
    }

    /** @return array<int|string, string> */
    private function saved(): array
    {
        $saved = json_decode((string) SystemSetting::get(self::KEY, '{}'), true);

        return is_array($saved) ? $saved : [];
    }
}
