<?php

namespace App\Services\Billing;

use App\Http\Controllers\AlertController;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * #6679, #6797: the 未繳 and 待確認入帳 counts, and the 續課待處理 rows, of 帳務中心 (app_page=tuition-collect), for readers that are not that screen.
 * No rule of its own: the rows are the ones /alerts/tuition returns, sorted into kinds by BillRowText, the tested PHP
 * twin of the screen's billRows.js. Read-only; the caller has already checked access to the campus.
 */
final class TuitionListCounts
{
    public function __construct(private readonly AlertController $alerts)
    {
    }

    /** @return array{unpaid: int, awaiting_confirmation: int} null = every campus */
    public function forCampus(?int $campusId): array
    {
        $kinds = array_count_values(array_column($this->described($campusId), 'kind'));

        return ['unpaid' => $kinds['owing'] ?? 0, 'awaiting_confirmation' => $kinds['confirm'] ?? 0];
    }

    /**
     * The rows that screen labels 續課待處理: paid, few lessons left, not renewed yet. The threshold is the server's
     * renew_needed (ContractMoneyState, and AlertController for shared plans). A shared plan is one row.
     *
     * @return list<array<string, mixed>> raw /alerts/tuition rows
     */
    public function renewals(int $campusId): array
    {
        return array_values(array_map(static fn (array $entry): array => $entry['row'], array_filter(
            $this->described($campusId),
            static fn (array $entry): bool => $entry['kind'] === 'issue' && ($entry['row']['payment_status'] ?? null) === 'renew_needed'
        )));
    }

    /** @return list<array{kind: string, row: array<string, mixed>}> */
    private function described(?int $campusId): array
    {
        $request = Request::create('/', 'GET', $campusId === null ? [] : ['branch_id' => $campusId]);
        // One campus is read with that campus's own scope, never a wider one.
        $request->attributes->replace($campusId === null
            ? ['auth_role' => 'super_admin', 'auth_campus_ids' => []]
            : ['auth_role' => 'director', 'auth_campus_ids' => [$campusId]]);
        $response = $this->alerts->tuition($request);
        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('Tuition list unavailable'); // never report a failed read as 0
        }

        $today = now('Asia/Taipei')->toDateString();
        return array_map(
            static fn (array $row): array => ['kind' => BillRowText::describe($row, $today)['kind'], 'row' => $row],
            array_values($response->getData(true))
        );
    }
}
