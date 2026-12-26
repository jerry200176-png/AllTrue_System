<?php

namespace App\Http\Controllers;

use App\Services\DataChecks;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** #6627: every data check with the rows behind its number, for one campus. Ids only, read-only. */
class DataChecksController extends Controller
{
    public function index(Request $request, DataChecks $checks)
    {
        $input = $request->validate([
            'campus_id' => ['required', 'integer', 'min:1'],
            'rule' => ['sometimes', 'string', Rule::in(array_keys(DataChecks::labels()))],
            'severity' => ['sometimes', Rule::in([DataChecks::SEVERITY_ACTION, DataChecks::SEVERITY_INFO])],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:' . DataChecks::MAX_LIMIT],
        ]);
        $campusId = (int) $input['campus_id'];
        $allowed = array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
        if ($request->attributes->get('auth_role') !== 'super_admin' && !in_array($campusId, $allowed, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        // A campus that does not exist must not read as a campus with nothing wrong.
        $request->validate(['campus_id' => ['exists:Campus,id']]);

        return response()->json(['data' => $checks->run($campusId, $input['rule'] ?? null, (int) ($input['limit'] ?? DataChecks::DEFAULT_LIMIT), $input['severity'] ?? null)]);
    }
}
