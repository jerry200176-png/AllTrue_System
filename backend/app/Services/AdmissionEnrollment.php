<?php

namespace App\Services;

use App\Models\AdmissionInquiry;
use App\Models\SecurityAuditEvent;
use App\Models\StudentClass;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AdmissionEnrollment
{
    public static function authorize(Request $request, AdmissionInquiry $inquiry): void
    {
        if ($request->attributes->get('auth_role') === 'super_admin') {
            return;
        }
        $campuses = array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
        if (!in_array((int) $inquiry->campus_id, $campuses, true)) {
            throw new AuthorizationException('Forbidden');
        }
    }

    /**
     * Read the latest state under the same lock for both enrollment and competing staff actions.
     * As with trial scheduling (TD-094), take the inquiry first and retry the outer transaction.
     *
     * @template T
     * @param Closure(AdmissionInquiry): T $change
     * @return T
     */
    public static function change(Request $request, int $id, Closure $change)
    {
        abort_unless(AdmissionInquiryService::enabled(), 404);

        return DB::transaction(static function () use ($request, $id, $change) {
            $inquiry = AdmissionInquiry::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            self::authorize($request, $inquiry);

            return $change($inquiry);
        }, 3);
    }

    /**
     * @param Closure(): array{status: int, body: array<string, mixed>} $convert
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function convert(Request $request, int $id, StudentClass $trial, Closure $convert): array
    {
        return self::change($request, $id, static function (AdmissionInquiry $inquiry) use ($request, $trial, $convert) {
            self::assertAttended($inquiry);
            abort_unless((int) $inquiry->trial_student_class_id === (int) $trial->getKey()
                && (int) $inquiry->student_id === (int) $trial->StudentID, 422, '請核對原詢問的學生和試聽課程。');

            $result = $convert();
            if ($result['status'] !== 201) {
                throw new HttpResponseException(response()->json($result['body'], $result['status']));
            }

            self::link($request, $inquiry, (int) ($result['body']['new_course']['id'] ?? 0));
            $result['body']['admission_inquiry'] = [
                'id' => (int) $inquiry->id, 'status' => $inquiry->status,
                'student_class_id' => (int) $inquiry->enrolled_student_class_id,
            ];

            return $result;
        });
    }

    private static function assertAttended(AdmissionInquiry $inquiry): void
    {
        abort_unless($inquiry->status === AdmissionInquiry::STATUS_TRIAL_COMPLETED
            && $inquiry->trial_result === 'attended', 422, '請先記錄已出席的試聽結果。');
    }

    /** Called under the inquiry lock by both the old link request and the combined conversion. */
    public static function link(Request $request, AdmissionInquiry $inquiry, int $courseId): void
    {
        if ($inquiry->status === AdmissionInquiry::STATUS_ENROLLED && (int) $inquiry->enrolled_student_class_id === $courseId) {
            return;
        }

        self::assertAttended($inquiry);
        $trial = StudentClass::query()->whereKey($inquiry->trial_student_class_id)->lockForUpdate()->firstOrFail();
        $newCourse = StudentClass::query()->whereKey($courseId)->firstOrFail();
        abort_unless((int) $trial->StudentID === (int) $inquiry->student_id
            && (int) $newCourse->StudentID === (int) $inquiry->student_id, 422, '報名課程與詢問學生不一致。');
        abort_unless((int) $trial->trial_converted_to_id === $courseId, 422, '請先完成既有試聽轉正式流程。');
        $actor = $request->attributes->get('auth_user');
        $saved = $inquiry->update([
            'status' => AdmissionInquiry::STATUS_ENROLLED, 'enrolled_student_class_id' => $courseId,
            'enrolled_at' => now(), 'assigned_to' => $inquiry->assigned_to ?: $actor->id, 'follow_up_at' => null,
        ]);
        abort_unless($saved, 409, '未完成報名，請重新整理後核對。');
        self::audit($request, $inquiry, 'enrolled');
    }

    public static function audit(Request $request, AdmissionInquiry $inquiry, string $reason): void
    {
        $actor = $request->attributes->get('auth_user');
        SecurityAuditEvent::append('admission_inquiry.state_transition', 'success', [
            'campus_id' => $inquiry->campus_id, 'actor_type' => 'user', 'actor_id' => $actor->id ?? null,
            'subject_type' => 'admission_inquiry', 'subject_id' => $inquiry->id,
        ], ['reason_code' => $reason]);
    }
}
