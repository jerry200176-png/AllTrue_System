<?php

namespace App\Http\Controllers;

use App\Models\Campus;
use App\Support\TeachingCampus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class CampusController extends Controller
{
    public function index(Request $request)
    {
        $role = $request->attributes->get('auth_role');
        $campusIds = $request->attributes->get('auth_campus_ids', []);

        // Keep the controller fail-closed too, even though the route currently
        // requires a campus. This prevents a future route move from exposing
        // every active campus to an empty authorization scope.
        if ($role !== 'super_admin' && empty($campusIds)) {
            return response()->json([]);
        }

        $hasActive = Schema::hasColumn('Campus', 'active');
        $query = Campus::query()->select(['id', 'name', 'code']);

        // Filter by active flag when column exists
        if ($hasActive) {
            $query->where('active', true);
        }

        // Super admin sees all active branches; others see only their assigned ones
        if ($role !== 'super_admin') {
            $query->whereIn('id', $campusIds);
        }

        $campuses = $query->orderBy('id', 'asc')->get();
        $pairs = $campuses->isEmpty() ? [] : TeachingCampus::pairs();
        $campusIdSet = [];
        foreach ($campuses as $campus) {
            $campusIdSet[(int) $campus->id] = true;
        }
        $partnersByCampus = [];
        $allPartnerIds = [];
        foreach ($pairs as [$a, $b]) {
            if (in_array($b, TeachingCampus::sameSiteIds($a), true)) {
                continue; // #5855: one site needs no 上課分校 choice; its rooms and teachers are already shared
            }
            if (isset($campusIdSet[$a])) {
                $partnersByCampus[$a][] = $b;
                $allPartnerIds[$b] = true;
            }
            if (isset($campusIdSet[$b])) {
                $partnersByCampus[$b][] = $a;
                $allPartnerIds[$a] = true;
            }
        }
        $partnerNames = $allPartnerIds === []
            ? []
            : Campus::query()
                ->whereIn('id', array_keys($allPartnerIds))
                ->when($hasActive, fn ($q) => $q->where('active', true))
                ->pluck('name', 'id')
                ->all();

        return response()->json($campuses->map(function (Campus $campus) use ($partnersByCampus, $partnerNames) {
            $partners = [];
            foreach ($partnersByCampus[(int) $campus->id] ?? [] as $pid) {
                if (isset($partnerNames[$pid])) {
                    $partners[] = ['id' => (int) $pid, 'name' => (string) $partnerNames[$pid]];
                }
            }
            return array_merge($campus->toArray(), ['partner_campuses' => $partners]);
        })->values());
    }

    /**
     * GET /api/v1/branches (public, no auth required)
     * Returns all active campuses for director registration / branch selector.
     */
    public function listPublic()
    {
        try {
            $columns = ['id', 'name'];
            if (Schema::hasColumn('Campus', 'code')) {
                $columns[] = 'code';
            }

            $query = Campus::query()->select($columns);
            if (Schema::hasColumn('Campus', 'active')) {
                $query->where('active', true);
            }

            return response()->json($query->orderBy('id', 'asc')->get());
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('[CampusController::listPublic] ' . $e->getMessage());
            return response()->json([]);
        }
    }
}
