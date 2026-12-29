<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ChecksCampusAccess;
use App\Models\TempRfid;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TempRfidController extends Controller
{
    use ChecksCampusAccess;

    /**
     * GET /api/v1/temp-rfid?campus_id=1 或 ?branch_id=1
     * 回傳該分校最近 5 分鐘內的暫存 RFID
     */
    public function show(Request $request)
    {
        $campusId = $this->selectedCampus($request);
        if ($campusId instanceof JsonResponse) {
            return $campusId;
        }

        $row = TempRfid::where('CampusID', $campusId)->first();
        if (!$row) {
            return response()->json(['data' => null, 'error' => null]);
        }

        $createdAt = Carbon::parse($row->created_at);
        $expiresAt = $createdAt->copy()->addMinutes(TempRfid::VALID_MINUTES);
        if (now()->greaterThan($expiresAt)) {
            $row->delete();
            return response()->json(['data' => null, 'error' => null]);
        }

        return response()->json([
            'data' => [
                'rfid' => $row->RFID,
                'expires_at' => $expiresAt->toIso8601String(),
            ],
            'error' => null,
        ]);
    }

    /**
     * POST /api/v1/temp-rfid/consume
     * 取用後清除暫存（選用）
     */
    public function consume(Request $request)
    {
        $campusId = $this->selectedCampus($request);
        if ($campusId instanceof JsonResponse) {
            return $campusId;
        }
        TempRfid::where('CampusID', $campusId)->delete();
        return response()->json(['data' => ['success' => true], 'error' => null]);
    }

    private function selectedCampus(Request $request): int|JsonResponse
    {
        $campusId = $request->input('campus_id') ?? $request->input('branch_id');
        if (!$campusId) {
            return response()->json(['data' => null, 'error' => ['message' => '缺少 campus_id 或 branch_id']], 400);
        }
        $request->validate(['campus_id' => 'nullable|integer', 'branch_id' => 'nullable|integer']);
        if ($request->filled('branch_id') && (int) $request->input('branch_id') !== (int) $campusId) {
            return response()->json(['data' => null, 'error' => ['message' => '分校不一致，請重新選擇']], 422);
        }
        if (!$this->campusAllowed($request, (int) $campusId)) {
            return $this->forbidden();
        }

        return (int) $campusId;
    }
}
