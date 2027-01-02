<?php

namespace App\Http\Controllers;

use App\Operations\PendingCaseApproval;
use App\Operations\PopOperationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** Control-plane request/approval API; it deliberately has no execute endpoint. */
final class PopOperationController extends Controller
{
    public function previewPaidInvoiceAlignment(Request $request, PopOperationService $service)
    {
        $validated = $request->validate(['parameters' => ['required', 'array']]);
        $user = $request->attributes->get('auth_user');
        if (!$user) return response()->json(['message' => 'Unauthenticated'], 401);
        try {
            return response()->json(['data' => $service->previewPaidInvoiceAlignment($validated['parameters'],
                (string) $request->attributes->get('auth_role'), (array) $request->attributes->get('auth_campus_ids', []), (int) $user->id)]);
        } catch (RuntimeException $e) {
            Log::warning('POP paid invoice preview refused', ['actor_user_id' => (int) $user->id,
                'reason_code' => str_starts_with($e->getMessage(), 'invoice_alignment:') ? $e->getMessage() : 'preview_precondition_failed']);
            return response()->json(['message' => 'POP preview rejected', 'reason_code' => $e->getMessage()], $this->errorStatus($e));
        }
    }

    /** A director of the student's campus, or headquarters: the numbers of the one settled-receipt case and the state hash to authorize. Writes nothing. */
    public function previewSettledReceiptCorrection(Request $request, PopOperationService $service)
    {
        $validated = $request->validate(['parameters' => ['required', 'array']]);
        $user = $request->attributes->get('auth_user');
        if (!$user) return response()->json(['message' => 'Unauthenticated'], 401);
        try {
            return response()->json(['data' => $service->previewSettledReceiptCorrection($validated['parameters'],
                (string) $request->attributes->get('auth_role'), (array) $request->attributes->get('auth_campus_ids', []), (int) $user->id)]);
        } catch (RuntimeException $e) {
            Log::warning('POP settled receipt preview refused', ['actor_user_id' => (int) $user->id, 'reason_code' => 'preview_precondition_failed']);
            $body = ['message' => 'POP preview rejected', 'reason_code' => 'preview_precondition_failed'];
            // Headquarters sees which evidence check refused (a source line, no data); a director does not.
            if ($request->attributes->get('auth_role') === 'super_admin' && is_int($e->getCode()) && $e->getCode() > 0) {
                $body['check'] = $e->getCode();
                try {
                    $body['checks'] = $service->settledReceiptRefusingChecks($validated['parameters'], 'super_admin');
                } catch (\Throwable) {
                    // The single check above is already the answer; the full list is a convenience.
                }
            }
            return response()->json($body, $this->errorStatus($e));
        }
    }

    public function previewSettledPackageRetirement(Request $request, \App\Operations\Strategies\SettledPackageRetirementStrategy $strategy)
    {
        if (!$request->attributes->get('auth_user') || $request->attributes->get('auth_role') !== 'super_admin') {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $preview = $strategy->preview();

        return response()->json(['data' => $preview], $preview['ok'] ? 200 : 409);
    }

    public function pendingLoggedReview(Request $request, int $bugId, PopOperationService $service, PendingCaseApproval $cases)
    {
        $declinesOnly = !$request->routeIs('pop.logged-review');
        $reviewer = [(int) $request->attributes->get('auth_user')?->id,
            (string) $request->attributes->get('auth_role'), (array) $request->attributes->get('auth_campus_ids', [])];
        try {
            $draft = $service->pendingLoggedReview($bugId, ...$reviewer, declinesOnly: $declinesOnly);
            // A report that is still open can wait for an approval of its own case (#6913).
            if ($draft === null && !$declinesOnly) $draft = $cases->forReport($bugId, ...$reviewer);
        } catch (RuntimeException $e) {
            return response()->json(['message' => '目前無法核對待審草稿。'], 409);
        }

        return response()->json(['data' => $draft])->header('Cache-Control', 'private, no-store');
    }

    public function approveLoggedReview(Request $request, int $bugId, PopOperationService $service)
    {
        $input = $request->validate([
            'request_id' => ['required', 'uuid'],
            'answer_review_proof' => ['sometimes', 'string', 'max:2048'],
            'commit_sha' => ['required', 'string', 'regex:/^[0-9a-f]{40}$/D'],
            'approval_reference' => ['required', 'string', 'max:128', 'regex:/^founder-go-[A-Za-z0-9_.:#\/-]+$/D'],
        ]);
        try {
            $result = $service->approveLoggedReview($bugId, $input, (int) $request->attributes->get('auth_user')?->id,
                (string) $request->attributes->get('auth_role'), (array) $request->attributes->get('auth_campus_ids', []),
                declinesOnly: !$request->routeIs('pop.logged-approval'));
        } catch (RuntimeException $e) {
            return response()->json(['message' => '未核准。請重新開啟回報核對草稿。'], 409);
        }

        return response()->json(['data' => $result]);
    }

    public function status(Request $request, string $requestId, PopOperationService $service)
    {
        if (!$request->attributes->get('auth_user')) return response()->json(['message' => 'Unauthenticated'], 401);
        try {
            return response()->json(['data' => $service->statusForActor($requestId,
                (string) $request->attributes->get('auth_role'), (array) $request->attributes->get('auth_campus_ids', []))]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => 'POP status unavailable'], $this->errorStatus($e));
        }
    }

    public function storeDraft(Request $request, string $operationId, PopOperationService $service)
    {
        $validated = $request->validate([
            'parameters' => ['required', 'array'],
            'idempotency_key' => ['required', 'string', 'max:128', 'regex:/^[A-Za-z0-9:_-]{1,128}$/'],
            'context' => ['sometimes', 'nullable', 'array'],
        ]);
        $user = $request->attributes->get('auth_user');
        if (!$user) return response()->json(['message' => 'Unauthenticated'], 401);

        try {
            $draft = $service->createDraft(
                $operationId,
                $validated['parameters'],
                $validated['idempotency_key'],
                'user:' . (int) $user->id,
                (string) $request->attributes->get('auth_role'),
                (array) $request->attributes->get('auth_campus_ids', []),
                (int) $user->id,
                $validated['context'] ?? null
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => 'POP draft rejected', 'reason_code' => $e->getMessage()], $this->errorStatus($e));
        }

        return response()->json(['data' => $draft], 201);
    }

    public function storeMachineDraft(Request $request, string $operationId, PopOperationService $service)
    {
        $validated = $request->validate([
            'parameters' => ['required', 'array'],
            'idempotency_key' => ['required', 'string', 'max:128', 'regex:/^[A-Za-z0-9:_-]{1,128}$/'],
            'context' => ['sometimes', 'nullable', 'array'],
        ]);
        if ($request->attributes->get('auth_principal_type') !== 'machine') {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        try {
            $draft = $service->createDraft(
                $operationId,
                $validated['parameters'],
                $validated['idempotency_key'],
                (string) $request->attributes->get('auth_actor'),
                'pop_machine',
                (array) $request->attributes->get('auth_campus_ids', []),
                (int) $request->attributes->get('api_client_id'),
                $validated['context'] ?? null
            );
            // A global idempotency key can match a human's or another machine's draft.
            if ((string) ($draft['actor'] ?? '') !== (string) $request->attributes->get('auth_actor')) {
                Log::warning('POP machine draft requester mismatch', ['api_client_id' => (int) $request->attributes->get('api_client_id'), 'operation_id' => $operationId]);
                throw new RuntimeException('POP idempotency key is already bound to another requester.');
            }
        } catch (RuntimeException $e) {
            return response()->json(['message' => 'POP draft rejected', 'reason_code' => $e->getMessage()], $this->errorStatus($e));
        }

        return response()->json(['data' => $draft], 201);
    }

    public function approve(Request $request, string $requestId, PopOperationService $service)
    {
        $validated = $request->validate([
            'approval_reference' => ['required', 'string', 'max:128', 'regex:/^[A-Za-z0-9_.:#\/-]{3,128}$/'],
            'commit_sha' => ['required', 'string', 'size:40', 'regex:/^[0-9a-fA-F]{40}$/'],
            'ttl_minutes' => ['sometimes', 'integer', 'min:1', 'max:60'],
        ]);
        $user = $request->attributes->get('auth_user');
        if (!$user) return response()->json(['message' => 'Unauthenticated'], 401);

        try {
            $approval = $service->approve(
                $requestId,
                $validated['approval_reference'],
                'user:' . (int) $user->id,
                (string) $request->attributes->get('auth_role'),
                $validated['commit_sha'],
                (int) $user->id,
                (array) $request->attributes->get('auth_campus_ids', []),
                (int) ($validated['ttl_minutes'] ?? 15)
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => 'POP approval rejected', 'reason_code' => $e->getMessage()], $this->errorStatus($e));
        }

        return response()->json(['data' => $approval], $approval['ready'] ? 200 : 202);
    }

    public function dryRun(Request $request, string $requestId, PopOperationService $service)
    {
        $validated = $request->validate([
            'context' => ['sometimes', 'nullable', 'array'],
        ]);
        $user = $request->attributes->get('auth_user');
        if (!$user) return response()->json(['message' => 'Unauthenticated'], 401);

        try {
            $result = $service->runDryRun(
                $requestId,
                'user:' . (int) $user->id,
                (int) $user->id,
                (string) $request->attributes->get('auth_role'),
                (array) $request->attributes->get('auth_campus_ids', []),
                $validated['context'] ?? null
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => 'POP dry-run rejected', 'reason_code' => $e->getMessage()], $this->errorStatus($e));
        }

        return response()->json(['data' => $result], ($result['result'] ?? null) === 'succeeded' ? 200 : 422);
    }

    public function machineDryRun(Request $request, string $requestId, PopOperationService $service)
    {
        $validated = $request->validate([
            'context' => ['sometimes', 'nullable', 'array'],
        ]);
        if ($request->attributes->get('auth_principal_type') !== 'machine') {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        try {
            $result = $service->runDryRun(
                $requestId,
                (string) $request->attributes->get('auth_actor'),
                (int) $request->attributes->get('api_client_id'),
                'pop_machine',
                (array) $request->attributes->get('auth_campus_ids', []),
                $validated['context'] ?? null
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => 'POP dry-run rejected', 'reason_code' => $e->getMessage()], $this->errorStatus($e));
        }

        return response()->json(['data' => $result], ($result['result'] ?? null) === 'succeeded' ? 200 : 422);
    }

    public function machineWithdraw(Request $request, string $requestId, PopOperationService $service)
    {
        if ($request->attributes->get('auth_principal_type') !== 'machine') {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        try {
            $result = $service->withdrawOwnRequest($requestId, (string) $request->attributes->get('auth_actor'), (int) $request->attributes->get('api_client_id'));
        } catch (RuntimeException $e) {
            return response()->json(['message' => 'POP withdrawal rejected', 'reason_code' => $e->getMessage()], $this->errorStatus($e));
        }

        return response()->json(['data' => $result]);
    }

    private function errorStatus(RuntimeException $error): int
    {
        $reason = $error->getMessage();
        if (str_contains($reason, 'outside the actor scope')) return 403;
        if (str_contains($reason, 'not active') || str_contains($reason, 'already') || str_contains($reason, 'requires')) return 409;

        return 422;
    }
}
