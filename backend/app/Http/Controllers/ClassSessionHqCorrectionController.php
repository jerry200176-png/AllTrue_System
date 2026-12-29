<?php

namespace App\Http\Controllers;

use App\Services\DuplicateSessionManualResolveService;
use App\Services\Scheduling\ClassSessionCancelledDebit;
use App\Services\Scheduling\ClassSessionHqCorrection;
use App\Services\Scheduling\ClassSessionWaivedMove;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** #6665: head-office corrections of held lessons, and of a debit a cancelled one kept (super_admin routes). Each is a preview unless dry_run is an explicit false. */
class ClassSessionHqCorrectionController extends Controller
{
    public function keepOne(Request $request, DuplicateSessionManualResolveService $resolver): JsonResponse
    {
        $input = $this->input($request, [
            'keep_class_session_id' => ['required', 'integer', 'min:1'],
            'drop_class_session_id' => ['required', 'integer', 'min:1', 'different:keep_class_session_id'],
        ] + $this->basisRules());

        return $this->answer($resolver->keepOne((int) $input['keep_class_session_id'], (int) $input['drop_class_session_id'], $this->basis($input), ...$this->run($request, $input)));
    }

    public function moveFromWaived(Request $request, int $id, ClassSessionWaivedMove $mover): JsonResponse
    {
        $input = $this->input($request, ['new_student_class_id' => ['required', 'integer', 'min:1']] + $this->basisRules());

        return $this->answer($mover->move($id, (int) $input['new_student_class_id'], $this->basis($input), ...$this->run($request, $input)));
    }

    public function undoMoveFromWaived(Request $request, int $id, ClassSessionWaivedMove $mover): JsonResponse
    {
        $input = $this->input($request, ['reassignment_id' => ['required', 'integer', 'min:1']] + $this->basisRules());

        return $this->answer($mover->undo($id, (int) $input['reassignment_id'], $this->basis($input), ...$this->run($request, $input)));
    }

    public function returnCancelledDebit(Request $request, int $id, ClassSessionCancelledDebit $debits): JsonResponse
    {
        $input = $this->input($request, $this->basisRules(true));

        return $this->answer($debits->giveBack($id, $this->reportedBasis($input), ...$this->run($request, $input)));
    }

    public function undoReturnCancelledDebit(Request $request, int $id, ClassSessionCancelledDebit $debits): JsonResponse
    {
        $input = $this->input($request, ['correlation_id' => ['required', 'uuid']] + $this->basisRules(true));

        return $this->answer($debits->undo($id, (string) $input['correlation_id'], $this->reportedBasis($input), ...$this->run($request, $input)));
    }

    /** @return array<string, list<mixed>> */
    private function basisRules(bool $reportRequired = false): array
    {
        return [
            'basis' => ['required', 'string', Rule::in(ClassSessionHqCorrection::BASES)],
            'basis_note' => ['required', 'string', 'max:180'],
            'bug_report_id' => [...($reportRequired ? ['required'] : ['nullable', 'required_if:basis,director_statement']), 'integer', Rule::exists('bug_reports', 'id')],
        ];
    }

    /**
     * @param array<string, list<mixed>> $rules
     * @return array<string, mixed>
     */
    private function input(Request $request, array $rules): array
    {
        return $request->validate($rules + ['dry_run' => ['sometimes', 'required', 'boolean'], 'preview_token' => ['nullable', 'string', 'size:64']]);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{basis: string, basis_note: string, bug_report_id: ?int}
     */
    private function basis(array $input): array
    {
        return ['basis' => (string) $input['basis'], 'basis_note' => trim((string) $input['basis_note']),
            'bug_report_id' => isset($input['bug_report_id']) ? (int) $input['bug_report_id'] : null];
    }

    /**
     * @param array<string, mixed> $input validated with basisRules(true)
     * @return array{basis: string, basis_note: string, bug_report_id: int}
     */
    private function reportedBasis(array $input): array
    {
        return ['bug_report_id' => (int) $input['bug_report_id']] + $this->basis($input);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{0: bool, 1: ?string, 2: int} dry run, preview token, actor
     */
    private function run(Request $request, array $input): array
    {
        return [!in_array($input['dry_run'] ?? true, [false, 0, '0'], true), $input['preview_token'] ?? null, (int) ($request->attributes->get('auth_user')->id ?? 0)];
    }

    /** @param array{status: int, body: array<string, mixed>} $result */
    private function answer(array $result): JsonResponse
    {
        return response()->json($result['body'], $result['status']);
    }
}
