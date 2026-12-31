<?php

namespace App\Services;

use App\Models\AdmissionInquiry;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class AdmissionInquiryService
{
    public static function enabled(): bool
    {
        return (bool) config('perfflags.admissions_funnel_v1', false);
    }

    /**
     * The caller has already scoped this queue to the reader, campus and inquiry stage.
     * Keep the two shortcuts stable while changing the view. An inquiry can satisfy both.
     *
     * @param Builder<AdmissionInquiry> $queue
     * @return array{rows: Builder<AdmissionInquiry>, total: int, due: int, unclaimed: int}
     */
    public function worklist(Builder $queue, Carbon $now, string $work): array
    {
        $closed = [AdmissionInquiry::STATUS_ENROLLED, AdmissionInquiry::STATUS_LOST];
        $conditions = [
            'due' => ['status NOT IN (?, ?) AND follow_up_at < ?', [...$closed, $now->copy()->addDay()->startOfDay()]],
            'unclaimed' => ['status NOT IN (?, ?) AND assigned_to IS NULL', $closed],
        ];
        abort_unless($work === '' || isset($conditions[$work]), 422, '待辦篩選無效。');

        $counts = (clone $queue)->reorder()->toBase()->selectRaw('COUNT(*) AS row_count');
        foreach ($conditions as $key => [$condition, $bindings]) {
            $counts->selectRaw("COUNT(CASE WHEN {$condition} THEN 1 END) AS {$key}", $bindings);
        }
        $totals = $counts->first();
        $rows = clone $queue;
        if ($work !== '') {
            [$condition, $bindings] = $conditions[$work];
            $rows->whereRaw($condition, $bindings);
        }

        return [
            'rows' => $rows,
            'total' => (int) ($work === '' ? $totals->row_count : $totals->$work),
            'due' => (int) $totals->due,
            'unclaimed' => (int) $totals->unclaimed,
        ];
    }

    public static function normalizePhone(string $phone): string
    {
        return preg_replace('/\D+/', '', trim($phone)) ?: '';
    }

    public static function identityHash(int $campusId, string $value, string $kind): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new \RuntimeException('Application key is required for inquiry identity hashing.');
        }
        return hash_hmac('sha256', "admission-v1|{$kind}|{$campusId}|{$value}", $key);
    }

    /** @return array{inquiry: AdmissionInquiry, duplicate: bool, reopened: bool} */
    public function submit(array $data): array
    {
        $campusId = (int) $data['campus_id'];
        $phone = self::normalizePhone((string) $data['parent_phone']);
        $name = mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $data['student_name'])) ?: '');
        $phoneHash = self::identityHash($campusId, $phone, 'phone');
        $nameHash = self::identityHash($campusId, $name, 'student');

        $request = [
            'parent_name' => trim((string) $data['parent_name']),
            'grade' => $data['grade'],
            'school_name' => $data['school_name'] ?? null,
            'subject' => trim((string) $data['subject']),
            'preferred_slots' => $data['preferred_slots'] ?? [],
            'public_notes' => $data['public_notes'] ?? null,
            'consent_at' => now(),
        ];

        try {
            return DB::transaction(function () use ($request, $data, $campusId, $phone, $phoneHash, $nameHash) {
                $inquiry = AdmissionInquiry::query()
                    ->where('campus_id', $campusId)
                    ->where('parent_phone_hash', $phoneHash)
                    ->where('student_name_hash', $nameHash)
                    ->lockForUpdate()
                    ->first();

                if ($inquiry) {
                    // #6951: the parent is told 已收到, so a closed inquiry must come back to the staff list.
                    $closed = $inquiry->status === AdmissionInquiry::STATUS_LOST;
                    if ($closed) {
                        $inquiry->fill(array_filter($request)); // what the parent asks for now; a blank keeps the old answer
                        $inquiry->reopen($inquiry->isDirty('subject'));
                    }

                    return ['inquiry' => $inquiry, 'duplicate' => true, 'reopened' => $closed];
                }

                $inquiry = AdmissionInquiry::create([
                    'campus_id' => $campusId,
                    'status' => AdmissionInquiry::STATUS_NEW,
                    'parent_phone' => $phone,
                    'parent_phone_hash' => $phoneHash,
                    'student_name' => trim((string) $data['student_name']),
                    'student_name_hash' => $nameHash,
                    ...$request,
                ]);

                return ['inquiry' => $inquiry, 'duplicate' => false, 'reopened' => false];
            });
        } catch (\Illuminate\Database\QueryException $exception) {
            // A unique-key race can happen when two public submissions arrive together.
            // Treat only that race as an idempotent duplicate; preserve all other failures.
            if ($exception->getCode() !== '23000') {
                throw $exception;
            }

            $identityKey = AdmissionInquiry::query()
                ->where('campus_id', $campusId)
                ->where('parent_phone_hash', $phoneHash)
                ->where('student_name_hash', $nameHash)
                ->value('id');
            $inquiry = AdmissionInquiry::findOrFail($identityKey);

            return ['inquiry' => $inquiry, 'duplicate' => true, 'reopened' => false];
        }
    }
}
