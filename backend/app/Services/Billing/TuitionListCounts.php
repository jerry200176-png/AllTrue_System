<?php

namespace App\Services\Billing;

use App\Http\Controllers\AlertController;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * #6679: the 未繳 and 待確認入帳 counts of 帳務中心 (app_page=tuition-collect), for readers that are not that screen.
 * No rule of its own: the rows are the ones /alerts/tuition returns, sorted into kinds by BillRowText, the tested PHP
 * twin of the screen's billRows.js. Read-only counts; the caller has already checked access to the campus.
 */
final class TuitionListCounts
{
    public function __construct(private readonly AlertController $alerts)
    {
    }

    /** @return array{unpaid: int, awaiting_confirmation: int} null = every campus */
    public function forCampus(?int $campusId): array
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
        $kinds = array_count_values(array_map(
            static fn (array $row): string => BillRowText::describe($row, $today)['kind'],
            $response->getData(true)
        ));

        return ['unpaid' => $kinds['owing'] ?? 0, 'awaiting_confirmation' => $kinds['confirm'] ?? 0];
    }
}
