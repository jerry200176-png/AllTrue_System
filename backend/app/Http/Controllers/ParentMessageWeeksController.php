<?php

namespace App\Http\Controllers;

use App\Services\Line\ParentMessageWeeks;
use Illuminate\Http\JsonResponse;

/** #6440 step 5: weekly numbers for headquarters. The route is super_admin only. */
class ParentMessageWeeksController extends Controller
{
    public function __invoke(ParentMessageWeeks $weeks): JsonResponse
    {
        return response()->json($weeks->summary());
    }
}
