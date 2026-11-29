<?php

namespace App\Http\Controllers;

use App\Models\SecurityAuditEvent;
use App\Models\SystemSetting;
use App\Support\TeachingCampus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * #5776: which campuses are partners (a course billed at one may be taught at the other). super_admin only, like the
 * other global settings (SubstituteController::setUndoSetting); every change leaves a security audit event.
 */
class CampusPartnerSettingController extends Controller
{
    /** GET /api/v1/system/settings/campus-partners */
    public function show(Request $request)
    {
        if ($request->attributes->get('auth_role') !== 'super_admin') {
            return response()->json(['message' => 'Forbidden — 僅 super_admin 可查看全域設定'], 403);
        }

        return response()->json(['pairs' => TeachingCampus::pairs(), 'default' => TeachingCampus::DEFAULT_PAIRS]);
    }

    /** PUT /api/v1/system/settings/campus-partners {pairs: [[a, b], ...]} (an empty list = no partners) */
    public function update(Request $request)
    {
        if ($request->attributes->get('auth_role') !== 'super_admin') {
            return response()->json(['message' => 'Forbidden — 僅 super_admin 可調整全域設定'], 403);
        }
        $data = $request->validate([
            'pairs' => 'present|array|max:50',
            'pairs.*' => 'array|size:2',
            'pairs.*.*' => 'integer|min:1|exists:Campus,id',
        ]);
        $pairs = TeachingCampus::normalizePairs($data['pairs']);
        if ($pairs === null) {
            return response()->json(['message' => '每一組合作分校必須是兩個不同的分校。沒有變更任何資料。',
                'errors' => ['pairs' => ['每一組必須是兩個不同的分校。']]], 422);
        }

        $operator = $request->attributes->get('auth_user');
        DB::transaction(function () use ($pairs, $operator) {
            SystemSetting::set(TeachingCampus::SETTING_KEY, json_encode($pairs));
            SecurityAuditEvent::append('settings.campus_partners_changed', 'success', [
                'actor_type' => 'user', 'actor_id' => $operator->id ?? null,
                'subject_type' => 'system_setting', 'subject_id' => TeachingCampus::SETTING_KEY,
            ], [
                'row_count' => count($pairs),
                'campus_scope' => implode(',', array_map(fn ($p) => $p[0] . '-' . $p[1], $pairs)),
            ], true); // required: a partner change with no evidence is rolled back
        });

        // Rows are never rewritten here; this says how many courses now sit on a removed pair (super_admin: all campuses).
        return response()->json(['message' => '已更新合作分校', 'pairs' => $pairs,
            'affected_courses' => TeachingCampus::unpartneredCourseCount()]);
    }
}
