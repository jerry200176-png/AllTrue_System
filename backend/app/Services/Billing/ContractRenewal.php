<?php

namespace App\Services\Billing;

use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\SiblingContractTransfer;
use App\Models\SubjectCreditTransfer;
use App\Services\ClassSessionMaterializationService;
use App\Services\LessonBalance;
use App\Services\MonthlyRenewalPeriodService;
use App\Services\ScheduleGuardService;
use App\Services\Scheduling\ContractSessionSchedule;
use App\Services\SessionDeductionService;
use App\Services\StaleScheduleExceptionFilter;
use App\Services\TransactionDiscountCalculator;
use App\Support\SessionStatus;
use App\Support\TeachingCampus;
use App\Services\StudentClassPricingService;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Renewal / purchase money rules, moved out of StudentClassController (ARCH2-C3).
 * Slices 1-2: duplicate finders, discount redaction and the renewal preview.
 * Methods take actor id / role explicitly so the module never reads the HTTP request.
 */
final class ContractRenewal
{
    /** #2567 (Founder 2026-10-13): renewing settles the prior term, so its fee must be on record first. */
    public const PRIOR_FEE_MISSING_MESSAGE = '前一期費用尚未登錄（單堂費用與應收金額都是 0，也沒有帳單）。請先在課程編輯填寫「單堂費用」，或在帳務登錄前一期帳單（免費課程請在登記收款勾選「免費／贈送」，登錄 NT$0 帳單），再辦理續課。';

    /**
     * Blocker when the source course has no fee on record: no per-session price, no charge and no
     * non-void bill of the course's own student (its own invoice or a line item on another invoice). A NT$0 bill
     * counts only when explicitly marked 免費／贈送 (#3991, Founder 2026-10-13: a missing or 0 fee is never free by
     * itself). Trial (converted, not renewed), tutoring (no payment obligation) and package members (fee lives on
     * the package) are exempt.
     *
     * @return array{code: string, message: string}|null
     */
    public function priorFeeBlocker(StudentClass $source): ?array
    {
        $type = strtolower(trim((string) ($source->getAttribute('ClassType') ?? '')));
        if (in_array($type, ['trial', 'tutoring'], true) || (int) ($source->getAttribute('PackageID') ?? 0) > 0) {
            return null;
        }
        if ((float) ($source->getAttribute('Rate') ?? 0) > 0 || (int) ($source->getAttribute('Charge') ?? 0) > 0) {
            return null;
        }
        $id = (int) $source->getAttribute('ID');
        // This course's own amount on each bill that lists it as a line item (#3991: a 0 item is not a fee).
        $itemAmounts = InvoiceItem::query()->where('StudentClassID', $id)->selectRaw('InvoiceID, SUM(Amount) AS amount')
            ->groupBy('InvoiceID')->pluck('amount', 'InvoiceID');
        $candidates = Invoice::query()->where('StudentClassID', $id)->pluck('id')->merge($itemAmounts->keys())
            ->map(fn ($v) => (int) $v)->unique()->values()->all();
        // Lock the evidence rows by primary key: voidInvoice() locks the same invoice row, so a concurrent void either
        // commits first (and is seen here) or waits until this renewal commits. Never accept evidence being voided.
        // #3991: evidence must be a bill of the course's own student.
        $billed = $candidates !== [] && Invoice::query()->whereKey($candidates)
            ->where('StudentID', (int) $source->getAttribute('StudentID'))
            ->where(fn ($q) => $q->whereNull('Status')->orWhere('Status', '!=', 'void'))->lockForUpdate()->get()
            ->contains(fn (Invoice $bill) => $bill->isMarkedFreeGift()
                || ((int) $bill->getAttribute('StudentClassID') === $id && (int) $bill->getAttribute('TotalAmount') > 0)
                || (int) ($itemAmounts[(int) $bill->getKey()] ?? 0) > 0);

        return $billed ? null : ['code' => 'prior_fee_missing', 'message' => self::PRIOR_FEE_MISSING_MESSAGE];
    }

    public function findDuplicatePurchaseBatch(StudentClass $studentClass, string $startDate, int $sessions): ?StudentClass
    {
        return StudentClass::query()->where('ID', '<>', $studentClass->ID)
            ->where('StudentID', $studentClass->StudentID)
            ->where('SubjectID', $studentClass->SubjectID)
            ->where('ScheduleMode', 'count')
            ->where('StartDate', $startDate)
            ->where('SessionCount', $sessions)
            ->where(function ($q) {
                $q->whereNull('Stop')->orWhere('Stop', 0);
            })
            ->orderBy('ID')
            ->first();
    }

    /**
     * Stable identity of a purchase-batch request (#4349): the source course, the start date the user asked for
     * (not the shifted start, which depends on mutable source lessons/cadence), the session count and the
     * purchase mode. Stored on the new course so a retry of the same request is recognised however the source
     * changes afterwards. preview and purchase share this helper so both see the same key.
     */
    private function purchaseRequestKey(StudentClass $source, string $requestedStart, int $sessions, string $mode): string
    {
        return hash('sha256', implode('|', [
            'purchase_batch.v1',
            (int) $source->getKey(),
            (string) ContractSessionSchedule::normalizeDateString($requestedStart),
            $sessions,
            $mode,
        ]));
    }

    /** The only purchase-batch mode purchaseBatch() accepts; renewal preview/confirm map purchase_batch to it. */
    private const PURCHASE_MODE_NEW = 'new_purchase';

    private static ?bool $hasPurchaseRequestKeyColumn = null;

    private static function hasPurchaseRequestKeyColumn(): bool
    {
        // Memoize only a present column (true or null): deploy.yml switches code before it migrates.
        return (bool) (self::$hasPurchaseRequestKeyColumn ??= Schema::hasColumn('StudentClass', 'purchase_request_key') ?: null);
    }

    /**
     * A batch is stored with its shifted start (in-app #422), so its StartDate cannot identify a retry. An open
     * count-mode course of the same student carrying the same purchase request key is the duplicate (#4349).
     * Batches created before the key existed (purchase_request_key IS NULL) keep the pre-#422 exact matches on
     * the requested and planned start.
     */
    private function findDuplicateShiftedBatch(StudentClass $studentClass, string $planStart, string $startDate, int $sessions, string $requestKey): ?StudentClass
    {
        $hasKey = self::hasPurchaseRequestKeyColumn();
        $open = fn () => StudentClass::query()->where('ID', '<>', $studentClass->ID)
            ->where('StudentID', $studentClass->StudentID)
            ->where('ScheduleMode', 'count')
            ->where(fn ($q) => $q->whereNull('Stop')->orWhere('Stop', 0))
            ->orderBy('ID');
        $keyed = $hasKey ? $open()->where('purchase_request_key', $requestKey)->first() : null;

        return $keyed ?? $open()
            ->where('SubjectID', $studentClass->SubjectID)
            ->where('SessionCount', $sessions)
            ->whereIn('StartDate', array_values(array_unique([$planStart, $startDate])))
            ->when($hasKey, fn ($q) => $q->whereNull('purchase_request_key'))
            ->first();
    }

    public function findDuplicateMonthlyRenewal(StudentClass $studentClass, string $startDate, string $endDate): ?StudentClass
    {
        return app(\App\Services\MonthlyRenewalPeriodService::class)->findDuplicate($studentClass, $startDate, $endDate);
    }

    public function redactRenewalDiscount(array $preview, bool $financial): array
    {
        if (!$financial) {
            unset($preview['billing']['discount'], $preview['payload']['discount']);
        }
        return $preview;
    }

    /**
     * Renewal preview for purchase_batch / renew_monthly: blockers, billing, schedule and the state hash
     * that renewalConfirm re-checks.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function preview(StudentClass $studentClass, array $data, int $actorId, string $role): array
    {
        $mode = (string) ($data['mode'] ?? '');
        $student = $studentClass->relationLoaded('student') ? $studentClass->student : Student::query()->find($studentClass->StudentID);
        $severity = 'ok';
        $warnings = [];
        $blockers = [];
        $proposedCourse = [];
        $billing = [];
        $discountSnapshot = null;
        $schedule = [
            'created_sessions' => 0,
            'first_session_date' => null,
            'last_session_date' => null,
        ];

        if (strtolower(trim((string) ($studentClass->ClassType ?? ''))) === 'tutoring') {
            $blockers[] = [
                'code' => 'tutoring_no_payment_obligation',
                'message' => '輔導課無須繳費，不能建立收費續報。請先檢查課程資料。',
            ];
        }

        if ((int) ($studentClass->Stop ?? 0) === 1) {
            $warnings[] = [
                'code' => 'source_paused',
                'message' => '來源課程目前為暫停狀態，確認前請確認是否仍要續報。',
            ];
        }

        if ($mode === 'purchase_batch') {
            $purchase = $this->previewPurchaseBatch($studentClass, $data, $actorId, $role);
            $blockers = array_merge($blockers, $purchase['blockers']);
            $proposedCourse = $purchase['proposed_course'];
            $billing = $purchase['billing'];
            $schedule = $purchase['schedule'];
            $discountSnapshot = $billing['discount'];
        } elseif ($mode === 'renew_monthly') {
            if ((string) ($studentClass->ScheduleMode ?? 'count') !== 'date') {
                $blockers[] = [
                    'code' => 'non_monthly_course',
                    'message' => '堂數制課程不可月結續報，請使用新增購買批次。',
                ];
            }

            $currentEnd = ContractSessionSchedule::normalizeDateString($studentClass->EndDate ?? null);
            $newEnd = ContractSessionSchedule::normalizeDateString($data['end_date'] ?? null);
            if (!$newEnd && !empty($data['months'])) {
                $base = $currentEnd ?: Carbon::today()->toDateString();
                $newEnd = Carbon::parse($base)->addMonths((int) $data['months'])->toDateString();
            }
            if (!$newEnd) {
                $blockers[] = [
                    'code' => 'end_date_required',
                    'message' => '請選擇新的月結結束日。',
                ];
            } else {
                if ($currentEnd && $newEnd <= $currentEnd) {
                    $blockers[] = [
                        'code' => 'end_date_not_extended',
                        'message' => '新的結束日必須晚於目前結束日，避免誤把課程縮短。',
                    ];
                }
                if ($newEnd <= Carbon::today()->toDateString()) {
                    $blockers[] = [
                        'code' => 'end_date_in_past',
                        'message' => '新的結束日必須晚於今天。',
                    ];
                }
            }

            $periodReview = app(\App\Services\MonthlyRenewalPeriodService::class)->inspect($studentClass, $newEnd);
            $blockers = array_merge($blockers, $periodReview['blockers']);
            $billingPeriod = $periodReview['billing_period'];
            $dueDate = $periodReview['due_date'];
            if ($periodReview['adoptable']) {
                $moveOnly = ($periodReview['adopt_mode'] ?? null) === 'move_only';
                $adoptCharge = $moveOnly
                    ? (int) $studentClass->Charge
                    : (int) $studentClass->Charge - (int) round((float) $studentClass->Rate * count($periodReview['adoptable']));
                $warnings[] = [
                    'code' => 'adopt_outside_lesson',
                    'message' => $moveOnly
                        ? '合約之外已上的課（舊期未計費）會一起移到新合約，舊期帳單維持 $' . number_format($adoptCharge) . ' 不變。'
                        : '合約之外已上的課會一起移到新合約，舊期帳單改為 $' . number_format($adoptCharge) . '。',
                    'adopted_session_ids' => $periodReview['adoptable'],
                    'source_new_charge' => $adoptCharge,
                    'adopt_mode' => $moveOnly ? 'move_only' : 'adjust_source',
                ];
            }
            $previewRate = (float) ($studentClass->Rate ?? 0);
            $previewRateUnit = strtolower(trim((string) ($studentClass->rate_unit ?? 'session')));
            if (!in_array($previewRateUnit, ['session', 'hour'], true)) {
                $previewRateUnit = 'session';
            }
            $previewSessionCount = max(0, (int) ($studentClass->monthly_sessions ?? 0));
            $previewTotalHours = (int) ($studentClass->TotalHours ?? 0);
            if ($newEnd) {
                $newStart = $currentEnd
                    ? Carbon::parse($currentEnd)->addDay()->toDateString()
                    : Carbon::today()->toDateString();
                $previewSlots = ContractSessionSchedule::resolveScheduleSlotsForRebuild($studentClass);
                $previewDur = max(30, (int) ($studentClass->SessionDuration ?? 120));
                $previewSessions = !empty($previewSlots)
                    ? ContractSessionSchedule::buildSessionsFromWeeklySchedule(
                        (int) $studentClass->getKey(),
                        $newStart,
                        $newEnd,
                        $previewSlots,
                        $previewDur
                    )
                    : [];
                if (!empty($previewSessions)) {
                    $previewSessionCount = count($previewSessions);
                    $previewTotalHours = (int) round(array_reduce($previewSessions, function ($carry, $session) {
                        $start = substr((string) ($session['StartTime'] ?? ''), 0, 5);
                        $end = substr((string) ($session['EndTime'] ?? ''), 0, 5);
                        if ($start === '' || $end === '') {
                            return $carry;
                        }
                        $startM = ((int) substr($start, 0, 2)) * 60 + (int) substr($start, 3, 2);
                        $endM = ((int) substr($end, 0, 2)) * 60 + (int) substr($end, 3, 2);
                        return $carry + max(0, $endM - $startM);
                    }, 0) / 60);
                }
            }
            $amount = \App\Services\MonthlyRenewalPeriodService::chargeFromRate(
                $previewRate,
                $previewRateUnit,
                $previewSessionCount,
                $previewTotalHours
            );
            if ($amount <= 0) {
                $amount = max(0, (int) ($studentClass->Charge ?? 0));
            }
            $discountSnapshot = app(TransactionDiscountCalculator::class)->calculate(
                max(0, $amount), $data['discount'] ?? null,
                $actorId, $role
            );

            $openExceptions = 0;
            if (Schema::hasColumn('ClassSession', 'IsContractException')) {
                $openExceptions = (int) ClassSession::query()
                    ->where('StudentClassID', $studentClass->getKey())
                    ->where('Status', 'scheduled')
                    ->where('IsContractException', 1)
                    ->whereDate('SessionDate', '>=', Carbon::today()->toDateString())
                    ->count();
            }
            if ($openExceptions > 0) {
                $warnings[] = [
                    'code' => 'open_contract_exceptions',
                    'message' => "本期尚有 {$openExceptions} 堂調課／例外排課；新期將依契約固定時段展開，這些單堂調整不會帶過去。若要整期改時段，請先編輯固定排課。",
                    'exception_count' => $openExceptions,
                ];
            }

            $proposedCourse = [
                'schedule_mode' => 'date',
                'start_date' => $periodReview['start_date'],
                'current_end_date' => $currentEnd,
                'end_date' => $newEnd,
                'paid' => 0,
            ];
            $billing = [
                'payment_status_after_confirm' => 'unpaid',
                'amount_basis' => 'planned_estimate',
                'confirmed_amount_due' => 0,
                'amount_due' => $discountSnapshot['final_amount'],
                'discount' => $discountSnapshot,
                'invoice' => [
                    'billing_period' => $billingPeriod,
                    'due_date' => $dueDate,
                    'total_amount' => $discountSnapshot['final_amount'],
                    'will_create' => (bool) $billingPeriod,
                ],
            ];
            $schedule = [
                'created_sessions' => null,
                'first_session_date' => null,
                'last_session_date' => $newEnd,
            ];
        } else {
            $blockers[] = [
                'code' => 'mode_required',
                'message' => '請選擇續報類型。',
            ];
        }

        if ($priorFee = $this->priorFeeBlocker($studentClass)) {
            $blockers[] = $priorFee;
        }

        if (!empty($blockers)) {
            $severity = 'blocked';
        } elseif (!empty($warnings)) {
            $severity = 'warning';
        }

        // The state hash describes the requested transaction and current source
        // state, not a newly generated audit timestamp or transaction identity.
        // Both values are intentionally fresh on each calculation; including
        // either would make an unchanged preview fail confirmation.
        $stateBilling = $billing;
        if (isset($stateBilling['discount'])) {
            unset($stateBilling['discount']['created_at'], $stateBilling['discount']['transaction_id']);
        }

        $stateSource = [
            'source' => [
                'id' => (int) $studentClass->ID,
                'student_id' => (int) $studentClass->StudentID,
                'subject_id' => (int) ($studentClass->SubjectID ?? 0),
                'teacher_id' => (int) ($studentClass->TeacherID ?? 0),
                'schedule_mode' => (string) ($studentClass->ScheduleMode ?? ''),
                'start_date' => ContractSessionSchedule::normalizeDateString($studentClass->StartDate ?? null),
                'end_date' => ContractSessionSchedule::normalizeDateString($studentClass->EndDate ?? null),
                'paid' => (int) ($studentClass->Paid ?? 0),
                'remaining_sessions' => (int) ($studentClass->RemainingSessions ?? 0),
                'session_count' => (int) ($studentClass->SessionCount ?? 0),
                'charge' => (int) ($studentClass->Charge ?? 0),
                'updated_at' => (string) ($studentClass->updated_at ?? ''),
            ],
            'mode' => $mode,
            'payload' => [
                'sessions' => $data['sessions'] ?? null,
                'start_date' => ContractSessionSchedule::normalizeDateString($data['start_date'] ?? null),
                'end_date' => ContractSessionSchedule::normalizeDateString($data['end_date'] ?? null),
                'months' => $data['months'] ?? null,
                'price_per_session' => isset($data['price_per_session']) ? (float) $data['price_per_session'] : null,
                ...(isset($data['teacher_id']) || !empty($data['day_time_slots']) ? [
                    'teacher_id' => (int) ($data['teacher_id'] ?? $studentClass->TeacherID),
                    'class_type' => (string) $studentClass->ClassType,
                    'billing_campus_id' => (int) $student?->CampusID, 'teaching_campus_id' => $studentClass->teachingCampusId(),
                    'room_id' => $studentClass->room_id,
                ] : []),
                ...(!empty($data['day_time_slots']) ? ['day_time_slots' => $this->purchaseSlots($studentClass, $data['day_time_slots'])] : []),
                // Hash the server-normalized discount snapshot so equivalent
                // inputs such as 12.5 and 12.50 confirm the same preview.
                'discount' => $stateBilling['discount'] ?? null,
            ],
            'billing' => $stateBilling,
            'schedule' => $schedule,
            'blockers' => $blockers,
            // An adoption moves sessions (and may adjust the old invoice), so a lesson newly attended after the preview must force a fresh preview.
            'adoption' => ($adopt = collect($warnings)->firstWhere('code', 'adopt_outside_lesson'))
                ? ['session_ids' => $adopt['adopted_session_ids'], 'source_new_charge' => $adopt['source_new_charge'], 'mode' => $adopt['adopt_mode'] ?? 'adjust_source'] : null,
        ];
        $stateJson = json_encode($stateSource, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $stateHash = hash('sha256', $stateJson ?: '');

        return [
            'preview_id' => substr(hash('sha256', 'renewal-preview|' . $stateHash), 0, 24),
            'state_hash' => $stateHash,
            'mode' => $mode,
            'severity' => $severity,
            'source_course' => [
                'id' => (int) $studentClass->ID,
                'student_id' => (int) $studentClass->StudentID,
                'student_name' => data_get($student, 'name'),
                'subject_id' => (int) ($studentClass->SubjectID ?? 0),
                'teacher_id' => (int) ($studentClass->TeacherID ?? 0),
                'schedule_mode' => (string) ($studentClass->ScheduleMode ?? ''),
                'start_date' => ContractSessionSchedule::normalizeDateString($studentClass->StartDate ?? null),
                'end_date' => ContractSessionSchedule::normalizeDateString($studentClass->EndDate ?? null),
                'paid' => (int) ($studentClass->Paid ?? 0),
                'remaining_sessions' => (int) ($studentClass->RemainingSessions ?? 0),
            ],
            'proposed_course' => $proposedCourse,
            'billing' => $billing,
            'schedule' => $schedule,
            'warnings' => $warnings,
            'blockers' => $blockers,
        ];
    }

    /**
     * purchase_batch branch of the renewal preview.
     *
     * @param array<string, mixed> $data
     * @return array{blockers: list<array<string, mixed>>, proposed_course: array<string, mixed>, billing: array<string, mixed>, schedule: array<string, mixed>}
     */
    public function previewPurchaseBatch(StudentClass $studentClass, array $data, int $actorId, string $role): array
    {
        $blockers = [];
        $schedule = [
            'created_sessions' => 0,
            'first_session_date' => null,
            'last_session_date' => null,
        ];
        if ((string) ($studentClass->ScheduleMode ?? 'count') !== 'count') {
            $blockers[] = [
                'code' => 'monthly_course_purchase_batch',
                'message' => '月結制課程不使用堂數續課，請使用月結續報。',
            ];
        }

        $sessions = (int) ($data['sessions'] ?? 0);
        $startDate = ContractSessionSchedule::normalizeDateString($data['start_date'] ?? null);
        if ($sessions < 1) {
            $blockers[] = [
                'code' => 'sessions_required',
                'message' => '請輸入本次新增堂數。',
            ];
        }
        if (!$startDate) {
            $blockers[] = [
                'code' => 'start_date_required',
                'message' => '請選擇新批次開課日。',
            ];
        }

        [$rate, $rateUnit] = $this->purchaseBatchRate($studentClass);
        if (isset($data['price_per_session'])) {
            $override = (float) $data['price_per_session'];
            if ($reason = $this->priceOverrideRefusal($studentClass, (string) $studentClass->ClassType, $rate, $rateUnit)) {
                $blockers[] = ['code' => 'invalid_session_price', 'message' => $reason];
            } else {
                $rate = $override;
            }
        }
        $globalDur = max(30, (int) ($studentClass->SessionDuration ?? 120));
        $edited = isset($data['teacher_id']) || !empty($data['day_time_slots']);
        $slots = $this->purchaseSlots($studentClass, $data['day_time_slots'] ?? [], $edited);
        $assignment = $this->purchaseAssignment($studentClass, $slots,
            isset($data['teacher_id']) ? (int) $data['teacher_id'] : null, !empty($data['day_time_slots']));
        $totalHours = 0;
        $charge = 0;
        $plan = ($startDate && $sessions > 0) ? $this->batchStartAfterSource($studentClass, $startDate, $slots, $edited) : null;
        if ($sessions > 0) {
            if ($rateUnit === 'hour') {
                // Billed hours = the lessons the batch will actually create (#4344), planned from the real start; until a
                // start date is chosen (a blocker anyway) the hours stay 0.
                $totalHours = $plan !== null ? $this->plannedBatchHours($studentClass, (string) $plan['start'], $sessions, $slots, $globalDur) : 0;
                $charge = round($rate * $totalHours);
            } else {
                $totalHours = $edited && $plan
                    ? $this->plannedBatchHours($studentClass, $plan['start'], $sessions, $slots, $globalDur)
                    : (int) round(($sessions * $globalDur) / 60);
                $charge = round($rate * $sessions);
            }
        }

        if ($charge > 2147483647) {
            $blockers[] = ['code' => 'charge_overflow', 'message' => '續課總額超出可儲存的金額。'];
            $charge = 0;
        }

        // Same start purchaseBatch() writes as the new course's StartDate.
        $planStart = $startDate;
        if ($plan !== null) {
            $planStart = $plan['start'];
            $schedule['source_live_until'] = $plan['source_live_until'];
        }
        if ($planStart && $sessions > 0 && !empty($slots)) {
            $sessionsPreview = ContractSessionSchedule::buildSessionsForCount((int) $studentClass->ID, $planStart, $sessions, $slots, $globalDur);
            if ($edited) {
                $schedule['day_time_slots'] = array_map(static fn (array $slot) => [
                    'day' => $slot['weekday'], 'start_time' => $slot['time'],
                    'duration_minutes' => $slot['duration_minutes'] ?? $globalDur,
                ], $slots);
                foreach ($this->requestedSlotConflicts($assignment, $sessionsPreview, (string) $studentClass->ClassType, false) as $conflict) {
                    $blockers[] = ['code' => 'renewal_slot_conflict', 'message' => $conflict['message'], 'date' => $conflict['date']];
                }
            }
            // The plan depends on live occupancy, so the state hash covers every planned occurrence.
            $schedule['plan_fingerprint'] = $this->planFingerprint($sessionsPreview);
            $schedule['created_sessions'] = count($sessionsPreview);
            $schedule['first_session_date'] = isset($sessionsPreview[0])
                ? ContractSessionSchedule::normalizeDateString($sessionsPreview[0]['SessionDate'])
                : null;
            $lastSession = !empty($sessionsPreview) ? $sessionsPreview[count($sessionsPreview) - 1] : null;
            $schedule['last_session_date'] = $lastSession
                ? ContractSessionSchedule::normalizeDateString($lastSession['SessionDate'])
                : null;
        }

        $duplicate = ($startDate && $sessions > 0)
            ? $this->findDuplicateShiftedBatch($studentClass, (string) $planStart, $startDate, $sessions,
                $this->purchaseRequestKey($studentClass, $startDate, $sessions, self::PURCHASE_MODE_NEW))
            : null;
        if ($duplicate !== null) {
            $blockers[] = [
                'code' => 'possible_duplicate_batch',
                'message' => '系統偵測到相同學生、科目、開課日與堂數的既有批次，請先確認是否已續報過。',
                'duplicate_course_id' => (int) $duplicate->ID,
            ];
        }

        $proposedCourse = [
            'schedule_mode' => 'count',
            'teacher_id' => (int) $assignment->TeacherID,
            'sessions' => $sessions,
            'start_date' => $planStart,
            'end_date' => $schedule['last_session_date'],
            'charge' => ($discountSnapshot = app(TransactionDiscountCalculator::class)->calculate(
                max(0, (int) $charge), $data['discount'] ?? null,
                $actorId, $role
            ))['final_amount'],
            'paid' => 0,
            'total_hours' => $totalHours,
        ];
        $billing = [
            'payment_status_after_confirm' => 'unpaid',
            'amount_due' => $discountSnapshot['final_amount'],
            'discount' => $discountSnapshot,
        ];

        return [
            'blockers' => $blockers,
            'proposed_course' => $proposedCourse,
            'billing' => $billing,
            'schedule' => $schedule,
        ];
    }

    private function priceOverrideRefusal(StudentClass $course, string $classType, float $rate, string $unit): ?string
    {
        if ($unit !== 'session' || $rate <= 0 || $course->PackageID || $classType === 'tutoring') {
            return '這門課目前不能在續課時更改單堂費用。';
        }
        return null;
    }

    private function requestedSlotConflicts(StudentClass $source, array $sessions, string $classType, bool $lock): array
    {
        $occurrences = array_map(static fn (array $row) => [
            'date' => (string) $row['SessionDate'], 'start_time' => $row['StartTime'], 'end_time' => $row['EndTime'],
        ], $sessions);
        $guard = app(ScheduleGuardService::class);
        $materializer = app(ClassSessionMaterializationService::class);
        // The batch is active even when its source was settled. Keep the source ID so its own rows
        // are excluded from occupancy. The proposed course is used only for these reads.
        $batch = clone $source;
        $batch->Stop = 0;
        $batch->ClassType = $classType;
        $conflicts = $guard->validateOccurrences([
            'teacher_id' => (int) $source->TeacherID, 'room_id' => $source->room_id,
            'branch_id' => $source->teachingCampusId(), 'class_type' => $classType,
            'exclude_course_id' => (int) $source->ID,
        ], $occurrences, true, $lock);
        foreach ($occurrences as $slot) {
            $date = $slot['date'];
            $start = $slot['start_time'];
            $end = $slot['end_time'];
            $studentConflict = $materializer->findStudentSlotConflict($batch, $date, $start, $end, lock: $lock);
            if ($studentConflict) {
                $conflicts[] = ['date' => $date, 'message' => $studentConflict->getMessage()];
            }
        }
        return $conflicts;
    }

    /** Use the same teacher for eligibility, occupancy and the new contract. Never edit the source. */
    private function purchaseAssignment(StudentClass $source, array $slots, ?int $teacherId, bool $timeEdited, bool $lock = false): StudentClass
    {
        if ($teacherId === null && !$timeEdited) {
            return $source;
        }
        $teacherId ??= (int) $source->TeacherID;
        if ($source->PackageID || (string) $source->ScheduleMode !== 'count'
            || in_array(strtolower((string) $source->ClassType), ['trial', 'tutoring'], true)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['teacher_id' => '僅限單科堂數制新批次更換老師。']);
        }
        if (!$slots) {
            throw \Illuminate\Validation\ValidationException::withMessages(['day_time_slots' => '更換老師時請選擇上課時段。']);
        }

        // Pin the student's current campus, partner agreement and teacher binding until commit.
        $billingCampusId = (int) Student::whereKey($source->StudentID)
            ->when($lock, fn ($query) => $query->sharedLock())->value('CampusID');
        if (!$billingCampusId) {
            throw new HttpResponseException(response()->json(['message' => 'Forbidden'], 403));
        }
        $assignment = clone $source;
        $assignment->TeacherID = $teacherId;
        $refusal = $source->teaching_campus_id
            ? TeachingCampus::partnerTeacherRefusal($teacherId, $billingCampusId, (int) $source->teaching_campus_id, $lock)
            : TeachingCampus::teacherRefusal($teacherId, $billingCampusId, $lock);
        if ($refusal !== null) {
            throw \Illuminate\Validation\ValidationException::withMessages(['teacher_id' => '請選擇上課分校可指派的在職老師。']);
        }

        return $assignment;
    }

    private function planFingerprint(array $sessions): string
    {
        return hash('sha256', implode('|', array_map(
            static fn (array $row) => ContractSessionSchedule::normalizeDateString($row['SessionDate']) . ' ' . $row['StartTime'] . '-' . $row['EndTime'],
            $sessions
        )));
    }

    private function refusePlanDrift(): never
    {
        throw new HttpResponseException(response()->json(['message' => '排課或金額與預覽不同，未建立新批次。請重新核對。'], 409));
    }

    private function purchaseSlots(StudentClass $source, array $requested, bool $edited = false): array
    {
        if ($requested && $source->PackageID) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'day_time_slots' => '共用方案請從方案課程調整時段。',
            ]);
        }
        $provided = array_map(static fn (array $slot) => [
            'weekday' => $slot['day'], 'time' => $slot['start_time'], 'duration_minutes' => $slot['duration_minutes'],
        ], $requested);
        $slots = ContractSessionSchedule::resolveScheduleSlotsForRebuild($source, $provided);
        if ($edited || $requested) {
            $ends = [];
            foreach ($slots as $slot) {
                [$hour, $minute] = array_map('intval', explode(':', $slot['time']));
                $start = 60 * $hour + $minute;
                $minutes = (int) ($slot['duration_minutes'] ?? $source->SessionDuration);
                $end = $start + $minutes;
                if ($minutes < 30 || $minutes > 480 || $start < ($ends[$slot['weekday']] ?? 0) || $end >= 1440) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'day_time_slots' => '請調整時段，每堂 30 至 480 分鐘，不可重疊或跨日。',
                    ]);
                }
                $ends[$slot['weekday']] = $end;
            }
        }
        return $slots;
    }

    /** @return array{float, string, bool} */
    private function purchaseBatchRate(StudentClass $course): array
    {
        $unit = (string) ($course->rate_unit ?? 'session');
        if ($course->PackageID || in_array($course->ClassType, ['trial', 'tutoring'], true)) {
            return [(float) $course->Rate, $unit, false];
        }

        $price = app(StudentClassPricingService::class)->forDate($course, now('Asia/Taipei'));
        if ($price['source'] === 'pricing_amendment') {
            return [(float) $price['rate'], $price['rate_unit'], true];
        }

        $agreedRate = $unit === 'session' ? $course->agreed_renewal_price : null;
        return [(float) ($agreedRate ?? $course->Rate), $unit, $agreedRate !== null];
    }

    /**
     * in-app #422: a purchase batch continues its source course on the same fixed slots. When the source still
     * holds pre-created future lessons, the batch's first occurrences landed on exactly those lessons and the
     * student-overlap guard refused the whole purchase ("已有其他「科目」課程") although the blocker was the
     * course being extended. The batch now starts on the first configured slot day after the source's last live
     * lesson on or after the requested start, so the two contracts never interleave and every slot type is kept.
     * Any other course that holds a slot in the shifted plan is still rejected by upsertSlot()'s write-time guard.
     * With no live source lesson the requested start is used unchanged. Which source lessons count mirrors
     * ClassSessionMaterializationService::assertStudentSlotAvailable(): only future dates, only inside the
     * source's StartDate/EndDate, and never a trial or stopped source (a converting trial does not block).
     *
     * @param  array<int, array<string, mixed>>  $slots
     * @return array{start: string, source_live_until: string|null}
     */
    private function batchStartAfterSource(StudentClass $source, string $startDate, array $slots, bool $alignToSlot = false): array
    {
        $sourceId = (int) $source->getKey();
        $firstDate = $alignToSlot
            ? self::nextSlotDayAfter(Carbon::parse($startDate)->subDay()->toDateString(), $slots, (int) Carbon::parse($startDate)->dayOfWeekIso)
            : $startDate;
        $unchanged = ['start' => $firstDate, 'source_live_until' => null];
        if (strtolower(trim((string) $source->getAttribute('ClassType'))) === 'trial'
            || (int) $source->getAttribute('Stop') === 1) {
            return $unchanged;
        }
        // purchaseBatch() settles (stops, EndDate=today) a paid count source with no remaining sessions in the
        // same transaction, after which its future rows no longer block; they must not shift the batch either.
        if ((string) ($source->getAttribute('ScheduleMode') ?? '') === 'count'
            && (int) $source->getAttribute('Paid') === 1
            && (int) $source->getAttribute('RemainingSessions') <= 0) {
            return $unchanged;
        }
        // Past dates never block (the write guard skips them), so a backdated batch keeps its requested start.
        $from = max($startDate, Carbon::today()->toDateString());
        $sourceStart = ContractSessionSchedule::normalizeDateString($source->getAttribute('StartDate'));
        if ($sourceStart !== null && $sourceStart > $from) {
            $from = $sourceStart;
        }
        $sourceEnd = ContractSessionSchedule::normalizeDateString($source->getAttribute('EndDate'));
        if ($sourceEnd !== null && $sourceEnd < $from) {
            return $unchanged;
        }
        $lastLesson = ClassSession::query()
            ->where('StudentClassID', $sourceId)
            ->whereDate('SessionDate', '>=', $from)
            ->when($sourceEnd !== null, fn ($q) => $q->whereDate('SessionDate', '<=', $sourceEnd))
            ->whereNotIn('Status', SessionStatus::futureReservationExclusionStatuses())
            ->max('SessionDate');
        // A schedule can exist before its ClassSession is materialized. Substitute/reschedule anchors
        // (original_schedule_id) and projections of cancelled/leave lessons are not live, as in the
        // student-slot guard.
        $scheduleRows = DB::table('schedules')
            ->where('student_course_id', $sourceId)
            ->whereDate('schedule_date', '>=', $from)
            ->when($sourceEnd !== null, fn ($q) => $q->whereDate('schedule_date', '<=', $sourceEnd))
            ->where('status', 'scheduled')
            ->whereNull('original_schedule_id')
            ->get(['schedule_date', 'student_course_id', 'start_time']);
        $byDate = [];
        foreach ($scheduleRows as $row) {
            $ymd = ContractSessionSchedule::normalizeDateString($row->schedule_date);
            if ($ymd !== null) {
                $byDate[$ymd][] = $row;
            }
        }
        $liveScheduleDates = array_keys(array_filter(app(StaleScheduleExceptionFilter::class)->rejectStaleBatch($byDate)));
        $liveDates = array_filter([ContractSessionSchedule::normalizeDateString($lastLesson), ...$liveScheduleDates]);
        $liveUntil = $liveDates === [] ? null : max($liveDates);
        if ($liveUntil === null) {
            return $unchanged;
        }

        return ['start' => self::nextSlotDayAfter($liveUntil, $slots, (int) Carbon::parse($startDate)->dayOfWeekIso),
            'source_live_until' => $liveUntil];
    }

    /**
     * buildSessionsForCount() always books its start date, so a shifted batch begins on the first configured
     * slot weekday after $date. A course without fixed slots keeps the requested start's weekday, which
     * purchaseBatch() turns into its fallback weekly slot.
     *
     * @param  array<int, array<string, mixed>>  $slots
     */
    private static function nextSlotDayAfter(string $date, array $slots, int $fallbackWeekday): string
    {
        $weekdays = array_filter(array_map(fn ($slot) => (int) ($slot['weekday'] ?? 0), $slots), fn ($wd) => $wd >= 1 && $wd <= 7);
        if ($weekdays === []) {
            $weekdays = [$fallbackWeekday];
        }
        $next = Carbon::parse($date)->addDay();
        for ($i = 0; $i < 7 && !in_array($next->dayOfWeekIso, $weekdays, true); $i++) {
            $next->addDay();
        }

        return $next->toDateString();
    }

    // Course lifecycle helpers shared with StudentClassController (togglePause, store, split, trial conversion).

    public function createCourseRecord(array $payload): StudentClass
    {
        $attempts = 0;
        while ($attempts < 8) {
            try {
                return $this->saveNewCourse($payload);
            } catch (\Illuminate\Database\QueryException $e) {
                if (!str_contains($e->getMessage(), 'Unknown column')) {
                    throw $e;
                }
                if (!preg_match("/Unknown column '([^']+)'/", $e->getMessage(), $m)) {
                    throw $e;
                }
                $badColumn = $m[1];
                if (!$badColumn || !array_key_exists($badColumn, $payload)) {
                    throw $e;
                }
                unset($payload[$badColumn]);
                $attempts++;
            }
        }

        return $this->saveNewCourse($payload);
    }

    public function courseNeedsPaymentReconciliation(StudentClass $studentClass): bool
    {
        // F7 S6 (B8): the resolver decides. Fail closed (resolver failure = needs reconciliation).
        try {
            $id = (int) $studentClass->getAttribute('ID');
            $row = app(\App\Services\BillingPayableResolver::class)->courseStatusesByStudentClassIds([$id], [$studentClass])[$id] ?? null;
        } catch (\Throwable) {
            return true;
        }
        $status = $row['status'] ?? null;
        if ($status === null) {
            return true;
        }
        if ($status === 'free') {
            return false;
        }
        if (($row['source'] ?? '') !== 'invoice') {
            // No non-void invoice: the legacy Paid flag / paid package decides (also for an unattributed month).
            return $status === 'review_required'
                ? (int) ($studentClass->getAttribute('Charge') ?? 0) > 0 && !$studentClass->isEffectivelyPaid()
                : $status !== 'paid';
        }
        // Invoiced: any unattributed period, or any open invoice not covered by legacy stored PaidAmount
        // (an invoice with PaidAmount but no Payment rows counts as received, as before S6), is open debt.
        $periods = collect($row['periods'] ?? []);
        // #6456: a month still open (#6452) owes its held lessons at month end, so ending the course leaves it to collect.
        if ($periods->contains(fn ($period) => in_array($period['status'] ?? '', ['review_required', 'month_open'], true))) {
            return true;
        }
        $openIds = $periods->flatMap(fn ($period) => $period['open_invoice_ids'] ?? [])->all();
        if ($openIds === []) {
            return false;
        }
        $legacyCovered = Invoice::query()->with('payments')->whereIn('id', $openIds)->get()
            ->filter(fn (Invoice $invoice) => $invoice->getRelationValue('payments')->isEmpty()
                && (int) $invoice->getAttribute('PaidAmount') >= (int) $invoice->getAttribute('TotalAmount'))
            ->count();

        return count($openIds) > $legacyCovered;
    }

    public function cancelFutureScheduledSessions(StudentClass $studentClass, ?string $reason): int
    {
        $today = Carbon::today()->toDateString();
        $noteTag = match ($reason) {
            'settled' => '[結案取消]',
            'trial_conversion' => '[試聽轉正式]',
            default => '[暫停取消]',
        };

        return ClassSession::query()->where('StudentClassID', $studentClass->getAttribute('ID'))
            ->where('SessionDate', '>=', $today)
            ->where('Status', 'scheduled')
            ->update([
                'Status' => 'cancelled',
                'Note' => DB::raw("CONCAT(COALESCE(Note,''), ' {$noteTag}')"),
                'updated_at' => now(),
            ]);
    }

    /**
     * Undo exactly what cancelFutureScheduledSessions() (or the FixOrphanScheduledSessions companion job, tag [孤兒停用取消])
     * did on pause: restore the sessions it cancelled back to scheduled, scoped to our own note tags so a director's unrelated
     * manual cancellation is never touched (in-app #219: resume only reset Stop/closed_reason, never the sessions the pause
     * itself cancelled, so they silently stayed invisible on the calendar).
     *
     * #6778/#6779: this bulk update skips the ClassSession booking guard, so once lessons moved to another subject or a sibling it may restore only
     * as many as the source still has: lessons whose attendance is still unknown, then the nearest upcoming. The rest keep their tag: undoing the transfer lifts the cap.
     * Caller holds the course row lock. Reads here are current (locking) reads.
     *
     * @return array{restored: int, withheld: int}
     */
    public function restorePauseCancelledSessions(StudentClass $studentClass): array
    {
        $id = (int) $studentClass->getKey();
        $today = Carbon::today()->toDateString();
        // #6779: resume only brings back lessons that can still be taught (not yet ended) or that the pause cancelled after they started (#6778);
        // a lesson that ended unstarted would become an overdue unmarked lesson and block refund / transfer.
        $candidates = ClassSession::query()->where('StudentClassID', $id)
            ->where('Status', 'cancelled')
            ->where(fn ($q) => collect(ClassSession::PAUSE_CANCEL_TAGS)->each(fn (string $tag) => $q->orWhere('Note', 'like', "%{$tag}%")))
            ->orderBy('SessionDate')->orderBy('StartTime')->orderBy('id')->lockForUpdate()->get()
            ->reject(fn (ClassSession $s) => !$s->pausedAfterItStarted() && ($d = substr((string) $s->SessionDate, 0, 10)) <= $today
                && ($d < $today || (!empty($s->EndTime) && ContractSessionSchedule::sessionEndedByEndTime($d, (string) $s->EndTime))));
        $withheld = 0;
        $ids = $candidates->pluck('id');
        // #6779: a sibling transfer takes lessons away just like a subject transfer does.
        if (SubjectCreditTransfer::hasLiveTransferFrom($id)
            || SiblingContractTransfer::query()->where('source_student_class_id', $id)->whereNull('reversed_at')->lockForUpdate()->first(['id']) !== null) {
            $holding = ClassSession::query()->where('StudentClassID', $id)->lockForUpdate()->get(['id', 'SessionDate', 'Status'])
                ->filter(fn (ClassSession $s) => !in_array(strtolower((string) $s->Status), SessionStatus::futureReservationExclusionStatuses(), true)
                    // A lesson already taught is counted as used, not as remaining.
                    && (!in_array(strtolower((string) $s->Status), ClassSession::HELD_STATUSES, true) || substr((string) $s->SessionDate, 0, 10) > $today))
                ->count();
            $ids = $candidates->sortBy(fn (ClassSession $s) => $s->pausedAfterItStarted() ? 0 : (substr((string) $s->SessionDate, 0, 10) >= $today ? 1 : 2))->pluck('id');
            // An unknown count restores nothing.
            $keep = $ids->take(max(0, (LessonBalance::lockedContractCounts($id)['remaining'] ?? 0) - $holding));
            $withheld = $ids->count() - $keep->count();
            $ids = $keep;
        }
        $cancelled = ClassSession::query()->whereIn('id', $ids->all());
        $restored = $cancelled->update([
            'Status' => 'scheduled',
            'Note' => DB::raw("TRIM(REPLACE(REPLACE(REPLACE(COALESCE(Note,''), ' [暫停取消]', ''), ' [結案取消]', ''), ' [孤兒停用取消]', ''))"),
            'updated_at' => now(),
        ]);

        return ['restored' => $restored, 'withheld' => $withheld];
    }

    /**
     * Hours of the lessons a purchase batch will create, from the same plan purchaseBatch() materializes.
     * Preview, purchase and unused-course edits share this quantity and existing whole-hour rounding.
     *
     * @param list<array<string, mixed>> $slots
     */
    public function plannedBatchHours(StudentClass $course, string $planStart, int $sessions, array $slots, int $globalDur): int
    {
        $built = ContractSessionSchedule::buildSessionsForCount((int) $course->ID, $planStart, $sessions, $slots, $globalDur);
        if ($built === []) {
            return (int) round(($sessions * $globalDur) / 60); // no slots: purchase falls back to one global-length slot
        }
        $minutes = 0;
        foreach ($built as $sess) {
            $start = Carbon::parse($sess['StartTime']);
            $end = Carbon::parse($sess['EndTime']);
            if ($end->lessThanOrEqualTo($start)) {
                $end->addDay(); // a lesson past midnight (23:00–01:00) is times only
            }
            $minutes += (int) $start->diffInMinutes($end);
        }
        // A plan cut at the scheduler's 2-year horizon still bills every bought lesson, at the plan's average length.
        $minutes = $minutes * $sessions / count($built);

        return (int) round($minutes / 60);
    }

    /**
     * purchase_batch money transaction: lock the source, create the separate unpaid batch course and its sessions.
     * Returns the HTTP status and JSON body for the controller to send.
     *
     * @param array<string, mixed>|null $discountInput
     * @return array{status: int, body: array<string, mixed>}
     */
    public function purchaseBatch(StudentClass $studentClass, int $sessions, string $startDate, string $mode, string $newClassType, ?array $discountInput, int $actorId, string $actorRole, ?float $pricePerSession = null, array $requestedSlots = [], ?int $requestedTeacherId = null, ?array $actorCampusIds = null): array
    {
        return DB::transaction(function () use ($studentClass, $sessions, $startDate, $mode, $newClassType, $discountInput, $actorId, $actorRole, $pricePerSession, $requestedSlots, $requestedTeacherId, $actorCampusIds) {
            $studentClass = $this->lockPurchaseSource($studentClass, $requestedTeacherId,
                $actorRole === 'super_admin' ? null : ($actorCampusIds ?? ($requestedSlots || $requestedTeacherId !== null ? [] : null)));
            // Fail closed until the key migration has run: an unkeyed batch could be duplicated by a later retry.
            if (! self::hasPurchaseRequestKeyColumn()) {
                return $this->reply(['message' => '系統更新中，請稍後再試續報。', 'errors' => ['maintenance' => ['續報功能正在更新，請稍後再試。']]], 503);
            }

            if (($requestedTeacherId !== null || $requestedSlots) && $newClassType === 'tutoring') {
                throw \Illuminate\Validation\ValidationException::withMessages(['teacher_id' => '單科續課不能改為輔導課。']);
            }
            $edited = $requestedTeacherId !== null || $requestedSlots !== [];
            $slots = $this->purchaseSlots($studentClass, $requestedSlots, $edited);
            $assignment = $this->purchaseAssignment($studentClass, $slots, $requestedTeacherId, (bool) $requestedSlots, true);
            $planStart = $this->batchStartAfterSource(
                $studentClass, $startDate, $slots, $edited
            )['start'];
            $requestKey = $this->purchaseRequestKey($studentClass, $startDate, $sessions, $mode);
            $duplicate = $this->findDuplicateShiftedBatch($studentClass, $planStart, $startDate, $sessions, $requestKey);
            if ($duplicate !== null) {
                return $this->reply([
                    'message' => '偵測到相同學生、科目、開課日與堂數的既有批次，請先確認是否已續報過。',
                    'errors' => [
                        'duplicate' => ['已存在相同條件的續報批次。'],
                    ],
                    'duplicate_course' => [
                        'id' => (int) $duplicate->ID,
                        'start_date' => ContractSessionSchedule::normalizeDateString($duplicate->StartDate),
                        'end_date' => ContractSessionSchedule::normalizeDateString($duplicate->EndDate),
                        'session_count' => (int) ($duplicate->SessionCount ?? 0),
                        'remaining_sessions' => (int) ($duplicate->RemainingSessions ?? 0),
                        'paid' => (int) ($duplicate->Paid ?? 0),
                    ],
                ], 409);
            }

            if ($priorFee = $this->priorFeeBlocker($studentClass)) {
                return $this->reply($this->priorFeeRefusal($priorFee), 422);
            }

            [$rate, $rateUnit, $agreedRate] = $this->purchaseBatchRate($studentClass);
            $globalDur = (int) ($studentClass->SessionDuration ?? 120);

            if ($pricePerSession !== null) {
                if ($reason = $this->priceOverrideRefusal($studentClass, $newClassType, $rate, $rateUnit)) {
                    return $this->reply(['message' => $reason], 422);
                }
                $rate = $pricePerSession;
            }

            $totalHours = 0;
            $charge = 0;
            if ($rateUnit === 'hour') {
                $totalHours = $this->plannedBatchHours(
                    $studentClass, $planStart, $sessions, $slots, $globalDur
                );
                $charge = round($rate * $totalHours);
            } else {
                $totalHours = $edited
                    ? $this->plannedBatchHours($studentClass, $planStart, $sessions, $slots, $globalDur)
                    : (int) ($studentClass->SessionDuration ? round(($sessions * $globalDur) / 60) : ($studentClass->TotalHours ?? 0));
                $charge = round($rate * $sessions);
            }

            if ($charge > 2147483647) {
                return $this->reply(['message' => '續課總額超出可儲存的金額。'], 422);
            }

            $discountSnapshot = app(TransactionDiscountCalculator::class)->calculate(
                max(0, (int) $charge), $discountInput, $actorId, $actorRole
            );
            if ($rateUnit === 'session' && ($agreedRate || $pricePerSession !== null)) {
                $discountSnapshot['agreed_session_rate'] = $rate;
            }
            $newPayload = [
                'StudentID' => (int) $studentClass->StudentID,
                'GradeID' => (int) ($studentClass->GradeID ?? 1),
                'SubjectID' => (int) ($studentClass->SubjectID ?? 1),
                'TeacherID' => (int) $assignment->TeacherID,
                'by1' => (int) ($studentClass->by1 ?? 1),
                'Period' => (int) ($studentClass->Period ?? 4),
                'StartDate' => $planStart,
                'EndDate' => null,
                'week' => $studentClass->week,
                'time' => $studentClass->time,
                'week1' => $studentClass->week1,
                'time1' => $studentClass->time1,
                'week2' => $studentClass->week2,
                'time2' => $studentClass->time2,
                'week3' => $studentClass->week3,
                'time3' => $studentClass->time3,
                'week4' => $studentClass->week4,
                'time4' => $studentClass->time4,
                'week5' => $studentClass->week5,
                'time5' => $studentClass->time5,
                'week6' => $studentClass->week6,
                'time6' => $studentClass->time6,
                'duration1' => $studentClass->duration1,
                'duration2' => $studentClass->duration2,
                'duration3' => $studentClass->duration3,
                'duration4' => $studentClass->duration4,
                'duration5' => $studentClass->duration5,
                'duration6' => $studentClass->duration6,
                'TotalHours' => $totalHours,
                'Memo' => $studentClass->Memo,
                'Charge' => $discountSnapshot['final_amount'],
                'Pay' => 0,
                'PayDate' => null,
                'Paid' => 0,
                'Disconunt' => null,
                'Rate' => $rate,
                'rate_unit' => $rateUnit,
                'LearnTimeID' => $studentClass->LearnTimeID,
                'room_id' => $studentClass->room_id,
                'settlement_day' => $studentClass->settlement_day,
                'monthly_sessions' => $studentClass->monthly_sessions,
                'MDate' => now(),
                'Stop' => 0,
                'ScheduleMode' => 'count',
                'SessionCount' => $sessions,
                'SessionDuration' => $globalDur,
                'RemainingSessions' => $sessions,
                'ClassType' => $newClassType,
                'UsedSessions' => 0,
                'pricing_snapshot' => $discountSnapshot,
            ];
            if ($requestedSlots) {
                $newPayload = array_replace($newPayload, ContractSessionSchedule::fixedSlotColumns($slots));
                $newPayload['SessionDuration'] = $slots[0]['duration_minutes'];
            }
            $newPayload['purchase_request_key'] = $requestKey;

            if (!$requestedSlots && $requestedTeacherId === null && ($teachingRefusal = $this->teachingCampusRefusal($studentClass))) {
                return $teachingRefusal;
            }
            if ($edited) {
                $plannedSessions = ContractSessionSchedule::buildSessionsForCount(
                    (int) $studentClass->ID, $planStart, $sessions, $slots, $globalDur
                );
                $conflicts = $this->requestedSlotConflicts($assignment, $plannedSessions, $newClassType, true);
                if ($conflicts) {
                    throw new HttpResponseException(response()->json([
                        'message' => $conflicts[0]['message'], 'code' => 'renewal_slot_conflict', 'conflicts' => $conflicts,
                    ], 409));
                }
            }
            $newCourse = $this->createCourseRecord($newPayload);
            if (isset($discountSnapshot['agreed_session_rate'])) {
                $newCourse->agreed_renewal_price = $rate;
            }
            $newCourse->initializePricingSnapshot($discountSnapshot);
            $this->carryTeachingCampus($studentClass, $newCourse);

            // A paid count source with no sessions left is settled by this purchase. As in renewMonthly(), close
            // it and cancel its future scheduled rows BEFORE materializing the batch: while it is still open, the
            // student-slot guard sees those rows as another course and refuses the whole purchase (#4338).
            // batchStartAfterSource() does not shift past such a source for the same reason.
            $sourceClosed = false;
            $sourceCancelledSessions = 0;
            if (
                (string) ($studentClass->ScheduleMode ?? '') === 'count'
                && (int) ($studentClass->Paid ?? 0) === 1
                && (int) ($studentClass->RemainingSessions ?? 0) <= 0
            ) {
                $studentClass->setAttribute('Stop', 1);
                $studentClass->closed_reason = 'settled';
                $studentClass->EndDate = Carbon::today()->toDateString();
                $studentClass->save();
                $sourceCancelledSessions = $this->cancelFutureScheduledSessions($studentClass, 'settled');
                $sourceClosed = true;
            }

            // ── Build ClassSession rows for the new course ──
            $slots = ContractSessionSchedule::resolveScheduleSlotsForRebuild($newCourse);
            if (empty($slots)) {
                $isoDow = (int) Carbon::parse($planStart)->dayOfWeekIso;
                $fallbackTime = ContractSessionSchedule::normalizeSessionTime($newCourse->time ?? null, '16:00');
                $slots = [['weekday' => $isoDow, 'time' => substr($fallbackTime, 0, 5)]];
                if ($globalDur >= 30) {
                    $slots[0]['duration_minutes'] = $globalDur;
                }
            }
            $builtSessions = ContractSessionSchedule::buildSessionsForCount(
                (int) $newCourse->ID, $planStart, $sessions, $slots, $globalDur
            );

            $fingerprint = $this->planFingerprint($builtSessions);
            if (isset($plannedSessions) && $fingerprint !== $this->planFingerprint($plannedSessions)) {
                $this->refusePlanDrift();
            }
            $this->refuseCrossCampusClash($newCourse, $builtSessions);
            $createdSessions = 0;
            $lastSessionDate = null;
            foreach ($builtSessions as $sess) {
                $upsert = app(ClassSessionMaterializationService::class)->upsertSlot($sess);
                if ($upsert['created']) {
                    $createdSessions++;
                }
                $d = $sess['SessionDate'] ?? null;
                if ($d !== null && ($lastSessionDate === null || $d > $lastSessionDate)) {
                    $lastSessionDate = $d;
                }
            }

            if ($lastSessionDate) {
                $newCourse->EndDate = $lastSessionDate;
                $newCourse->save();
            }

            $firstSessionDate = null;
            if (!empty($builtSessions)) {
                $firstSessionDate = $builtSessions[0]['SessionDate'] ?? null;
            }

            SessionDeductionService::syncCounters($newCourse);
            $newCourse->refresh();

            return $this->reply([
                'message' => $sourceClosed
                    ? '已新增購買批次，舊批次已自動結案'
                    : '已新增購買批次',
                'mode' => $mode,
                'source_closed' => $sourceClosed,
                'source_cancelled_sessions' => $sourceCancelledSessions,
                'created_sessions' => $createdSessions,
                'source_course' => [
                    'id' => (int) $studentClass->ID,
                    'session_count' => (int) ($studentClass->SessionCount ?? 0),
                    'remaining_sessions' => (int) ($studentClass->RemainingSessions ?? 0),
                    'paid' => (int) ($studentClass->Paid ?? 0),
                    'stop' => (int) ($studentClass->Stop ?? 0),
                    'closed_reason' => $studentClass->closed_reason,
                    'end_date' => ContractSessionSchedule::normalizeDateString($studentClass->EndDate),
                ],
                'new_course' => [
                    'id' => (int) $newCourse->ID,
                    'teacher_id' => (int) $newCourse->TeacherID,
                    ...($edited ? ['plan_fingerprint' => $fingerprint] : []),
                    'charge' => (int) $newCourse->Charge,
                    'session_count' => (int) ($newCourse->SessionCount ?? 0),
                    'remaining_sessions' => (int) ($newCourse->RemainingSessions ?? 0),
                    'created_sessions' => $createdSessions,
                    'paid' => (int) ($newCourse->Paid ?? 0),
                    'start_date' => ContractSessionSchedule::normalizeDateString($newCourse->StartDate),
                    'end_date' => ContractSessionSchedule::normalizeDateString($newCourse->EndDate),
                    'first_session_date' => ContractSessionSchedule::normalizeDateString($firstSessionDate),
                    'last_session_date' => ContractSessionSchedule::normalizeDateString($lastSessionDate),
                ],
            ], 201);
        });
    }

    /**
     * Trial -> regular conversion transaction. Every error exit after the source mutation throws
     * HttpResponseException so the transaction rolls back. $detectTeacherConflicts is the controller's
     * shared conflict probe (same arguments as StudentClassController::detectTeacherConflicts);
     * $authorizeAccess re-runs the controller's campus/teacher scope check on the freshly locked course
     * (returns a deny response or null), right after the lock and before anything is read or mutated.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function convertTrial(StudentClass $studentClass, int $sessions, string $startDate, string $newClassType, int $actorId, string $actorRole, \Closure $detectTeacherConflicts, \Closure $authorizeAccess): array
    {
        return DB::transaction(function () use ($studentClass, $sessions, $startDate, $newClassType, $actorId, $actorRole, $detectTeacherConflicts, $authorizeAccess) {
            $source = $this->lockCourse((int) $studentClass->getAttribute('ID'));
            if ($deny = $authorizeAccess($source)) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException($deny);
            }

            if (strtolower((string) ($source->getAttribute('ClassType') ?? '')) !== 'trial') {
                return $this->reply(['message' => '來源課程已不是試聽課程，請重新整理後再試。'], 409);
            }
            if (!empty($source->getAttribute('trial_converted_to_id'))) {
                return $this->reply([
                    'message' => '這筆試聽已轉為正式課程，請直接開啟既有正式課程。',
                    'code' => 'trial_already_converted',
                    'new_course_id' => (int) $source->getAttribute('trial_converted_to_id'),
                ], 409);
            }
            // A payment may have arrived while conversion waited for the inquiry or course.
            if ((int) $source->getAttribute('Paid') === 1) {
                return $this->reply([
                    'message' => '試聽課程已有收款紀錄，請先由帳務流程處理後再轉正式。',
                    'code' => 'trial_payment_locked',
                ], 422);
            }

            $slots = ContractSessionSchedule::resolveScheduleSlotsForRebuild($source);
            if (empty($slots)) {
                $isoDow = (int) Carbon::parse($startDate)->dayOfWeekIso;
                $fallbackTime = ContractSessionSchedule::normalizeSessionTime($source->getAttribute('time') ?? null, '16:00');
                $slots = [['weekday' => $isoDow, 'time' => substr($fallbackTime, 0, 5)]];
            }
            $duration = max(30, (int) ($source->getAttribute('SessionDuration') ?? 120));
            $previewSessions = ContractSessionSchedule::buildSessionsForCount(0, $startDate, $sessions, $slots, $duration);
            if (count($previewSessions) !== $sessions) {
                return $this->reply([
                    'message' => '無法依目前固定時段排出完整正式課程，請先補齊試聽課程的星期與時段。',
                    'code' => 'trial_schedule_incomplete',
                ], 422);
            }

            // Remove the source trial from occupancy before checking the new
            // contract. Every error exit below throws HttpResponseException (a plain
            // return would COMMIT these mutations) so the transaction rolls back.
            $cancelledTrialSessions = $this->cancelFutureScheduledSessions($source, 'trial_conversion');
            $source->setAttribute('Stop', 1);
            $source->setAttribute('closed_reason', 'converted_trial');
            $source->save();

            $teachingCampusId = $source->teachingCampusId();
            $conflicts = $detectTeacherConflicts(
                (int) ($source->getAttribute('TeacherID') ?? 0),
                $previewSessions,
                $newClassType,
                $source->getAttribute('room_id') ? (int) $source->getAttribute('room_id') : null,
                $teachingCampusId,
                (int) ($source->getAttribute('ID') ?? 0) ?: null,
                (int) ($source->getAttribute('StudentID') ?? 0) ?: null
            );
            if (!empty($conflicts)) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'message' => $conflicts[0]['message'] ?? '正式課程的固定時段與其他課程衝堂，試聽紀錄未變更。',
                    'code' => 'trial_conversion_schedule_conflict',
                    'conflicts' => $conflicts,
                    'suggested_actions' => $conflicts[0]['suggested_actions'] ?? [],
                ], 409));
            }

            // Same guard the controller's purchaseBatch applied when convertTrial used to call it through the request.
            if ((string) ($source->ScheduleMode ?? 'count') !== 'count') {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'message' => '月結制課程請使用「月結續約」功能延長課程，不支援堂數續課。',
                    'errors'  => ['mode' => ['月結制課程不支援此操作，請使用 renew-monthly 端點。']],
                ], 422));
            }
            $response = $this->purchaseBatch($source, $sessions, $startDate, 'new_purchase', $newClassType, null, $actorId, $actorRole);
            if ($response['status'] >= 400) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json($response['body'], $response['status']));
            }

            $result = $response['body'];
            $newCourseId = (int) ($result['new_course']['id'] ?? 0);
            if ($newCourseId <= 0) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(
                    response()->json(['message' => '正式課程建立失敗，試聽紀錄未完成轉換。'], 500)
                );
            }

            $source->setAttribute('trial_converted_to_id', $newCourseId);
            $source->save();

            return $this->reply([
                'message' => '試聽已保留為歷史紀錄，正式課程已建立；未來試聽排課已取消，不需再轉移堂次。',
                'source_course' => [
                    'id' => (int) $source->getAttribute('ID'),
                    'closed_reason' => $source->getAttribute('closed_reason'),
                    'cancelled_future_sessions' => $cancelledTrialSessions,
                    'preserved_attended_sessions' => (int) ClassSession::query()->where('StudentClassID', $source->getAttribute('ID'))
                        ->whereIn('Status', ['attended', 'completed', 'late', 'absent'])
                        ->count(),
                ],
                'new_course' => $result['new_course'],
                'next_actions' => ['record_payment', 'open_new_course'],
            ], 201);
        });
    }

    /**
     * Re-compute the preview under a row lock, refuse when it drifted or is blocked, then run $execute
     * (the controller's purchase/renew endpoint, which keeps its own request guards) and build the receipt.
     * $execute(mode, payload, preview, lockedCourse) returns the endpoint's JsonResponse, passed through on error.
     */
    public function confirm(StudentClass $studentClass, array $data, int $actorId, string $role, bool $financial, \Closure $execute, array $actorCampusIds): \Illuminate\Http\JsonResponse
    {
        return DB::transaction(function () use ($studentClass, $data, $actorId, $role, $financial, $execute, $actorCampusIds) {
            $payload = array_merge($data['payload'], ['mode' => $data['mode']]);
            $lockedStudentClass = $data['mode'] === 'purchase_batch'
                ? $this->lockPurchaseSource($studentClass, isset($payload['teacher_id']) ? (int) $payload['teacher_id'] : null,
                    $role === 'super_admin' ? null : $actorCampusIds)
                : $this->lockCourse((int) $studentClass->ID);
            $preview = $this->preview($lockedStudentClass, $payload, $actorId, $role);

            if ($preview['state_hash'] !== $data['state_hash'] || $preview['preview_id'] !== $data['preview_id']) {
                return response()->json([
                    'message' => '課程狀態已變更，請重新預覽後再確認。',
                    'preview' => $this->redactRenewalDiscount($preview, $financial),
                ], 409);
            }

            if ($preview['severity'] === 'blocked') {
                return response()->json([
                    'message' => '此續報目前不可執行。',
                    'preview' => $this->redactRenewalDiscount($preview, $financial),
                ], 422);
            }

            $response = $execute($data['mode'], $payload, $preview, $lockedStudentClass);

            $status = $response->getStatusCode();
            $result = method_exists($response, 'getData') ? $response->getData(true) : [];
            if ($status >= 400) {
                return $response;
            }
            if ($data['mode'] === 'purchase_batch' && (isset($payload['teacher_id']) || !empty($payload['day_time_slots']))) {
                $course = $preview['proposed_course'];
                $expected = [
                    'teacher_id' => $course['teacher_id'], 'session_count' => $course['sessions'],
                    'start_date' => $course['start_date'], 'charge' => $course['charge'], 'paid' => 0,
                ] + array_intersect_key($preview['schedule'], array_flip([
                    'plan_fingerprint', 'created_sessions', 'first_session_date', 'last_session_date',
                ]));
                foreach ($expected as $key => $value) {
                    if (($result['new_course'][$key] ?? null) !== $value) {
                        $this->refusePlanDrift();
                    }
                }
            }

            return response()->json([
                'receipt_id' => substr(hash('sha256', ($preview['preview_id'] ?? '') . '|' . now()->timestamp), 0, 16),
                'message' => $result['message'] ?? '續報已完成',
                'mode' => $data['mode'],
                'preview_id' => $preview['preview_id'],
                'source_course' => $result['source_course'] ?? $preview['source_course'],
                'new_course' => $result['new_course'] ?? null,
                'invoice' => $data['mode'] === 'renew_monthly'
                    ? ($result['invoice'] ?? ($preview['billing']['invoice'] ?? null))
                    : null,
                'schedule' => [
                    'created_sessions' => $result['created_sessions'] ?? ($preview['schedule']['created_sessions'] ?? 0),
                    'first_session_date' => $result['new_course']['first_session_date'] ?? ($preview['schedule']['first_session_date'] ?? null),
                    'last_session_date' => $result['new_course']['last_session_date'] ?? ($preview['schedule']['last_session_date'] ?? null),
                ],
                'next_actions' => $data['mode'] === 'purchase_batch'
                    ? ['view_new_course', 'record_payment']
                    : ['view_invoices', 'record_payment'],
            ], $status);
        });
    }

    /** Serialize competing bookings before any consistent read, including confirm's outer preview.
     * Same key order as PackageSessionBatchService. Recheck the keys after locking the source.
     */
    private function lockPurchaseSource(StudentClass $initial, ?int $teacherId, ?array $campuses): StudentClass
    {
        DB::table('User')->where('id', $teacherId ?? $initial->TeacherID)->lockForUpdate()->value('id');
        if ($initial->room_id) {
            DB::table('rooms')->where('id', $initial->room_id)->lockForUpdate()->value('id');
        }
        $billingId = (int) Student::whereKey($initial->StudentID)->lockForUpdate()->value('CampusID');
        if ($campuses !== null && (!$billingId || !in_array($billingId, $campuses, true))) {
            throw new HttpResponseException(response()->json(['message' => 'Forbidden'], 403));
        }
        $source = $this->lockCourse((int) $initial->ID);
        foreach (['TeacherID', 'room_id', 'StudentID', 'teaching_campus_id', 'ClassType'] as $key) {
            if ($source->getAttribute($key) !== $initial->getAttribute($key)) {
                throw new HttpResponseException(response()->json(['message' => '課程已變更，請重新核對。'], 409));
            }
        }

        return $source;
    }

    /** SELECT ... FOR UPDATE on one course; 404 (ModelNotFound) when missing. */
    private function lockCourse(int $id): StudentClass
    {
        $query = StudentClass::query()->where('ID', $id);
        $query->lockForUpdate();
        /** @var \Illuminate\Database\Eloquent\Model $course Raw ORM boundary; keep the fail-closed concrete-model check. */
        $course = $query->firstOrFail();
        if (!$course instanceof StudentClass) {
            throw new \LogicException('StudentClass query returned a foreign model');
        }

        return $course;
    }

    /**
     * The renewed period's lessons must not land on a time the teacher already teaches at another campus (#5588).
     * Throws the shared 409; the caller's transaction rolls back the new course and its bill.
     *
     * @param  iterable<array{SessionDate: mixed, StartTime: mixed, EndTime: mixed}>  $sessions
     */
    private function refuseCrossCampusClash(StudentClass $course, iterable $sessions): void
    {
        $guard = app(ScheduleGuardService::class);
        foreach ($sessions as $sess) {
            if ($cross = $guard->crossCampusConflictForLesson($course, (string) $sess['SessionDate'], (string) $sess['StartTime'], (string) $sess['EndTime'])) {
                throw new HttpResponseException(ScheduleGuardService::crossCampusResponse($cross));
            }
        }
    }

    /**
     * #5776: a renewal keeps the source's teaching campus (it is not in $fillable, so the payload drops it). Refused,
     * never silently reset, when the partner pair or the teacher's binding no longer holds. NULL: nothing to check.
     *
     * @return array{status: int, body: array<string, mixed>}|null
     */
    private function teachingCampusRefusal(StudentClass $source): ?array
    {
        $message = TeachingCampus::successorRefusal($source);

        return $message === null ? null
            : $this->reply(['message' => $message, 'code' => 'teaching_campus_refused', 'errors' => ['teaching_campus_id' => [$message]]], 422);
    }

    private function carryTeachingCampus(StudentClass $source, StudentClass $newCourse): void
    {
        TeachingCampus::carry($source, $newCourse);
    }

    private function saveNewCourse(array $payload): StudentClass
    {
        $course = new StudentClass($payload);
        $course->save();

        return $course;
    }

    /**
     * renew_monthly money transaction: lock the source, create the next period course, close the old one,
     * issue the unpaid invoice. Returns the HTTP status and JSON body for the controller to send.
     *
     * @param array<string, mixed>|null $discountInput
     * @return array{status: int, body: array<string, mixed>}
     */
    public function renewMonthly(StudentClass $studentClass, string $newEndDate, ?array $discountInput, int $actorId, string $actorRole): array
    {
        return DB::transaction(function () use ($studentClass, $newEndDate, $discountInput, $actorId, $actorRole) {
            $studentClass = $this->lockCourse((int) $studentClass->ID);

            $periodReview = app(MonthlyRenewalPeriodService::class)->inspect($studentClass, $newEndDate);
            if ($periodReview['blockers']) return $this->reply(array_merge(['message' => $periodReview['blockers'][0]['message']], $periodReview['blockers'][0]), 422);
            $newStartDate = $periodReview['start_date'];

            if ($newEndDate < $newStartDate) {
                return $this->reply([
                    'message' => '新到期日必須晚於新一期開始日。',
                    'errors' => ['end_date' => ['新到期日不可早於舊課程結束後的下一天。']],
                ], 422);
            }

            $duplicate = $this->findDuplicateMonthlyRenewal($studentClass, $newStartDate, $newEndDate);
            if ($duplicate !== null) {
                return $this->reply([
                    'message' => '偵測到相同學生、科目與期間的月結續報課程，請先確認是否已續報過。',
                    'errors' => ['duplicate' => ['已存在相同期間的月結續報課程。']],
                    'duplicate_course' => [
                        'id' => (int) $duplicate->ID,
                        'start_date' => ContractSessionSchedule::normalizeDateString($duplicate->StartDate),
                        'end_date' => ContractSessionSchedule::normalizeDateString($duplicate->EndDate),
                        'paid' => (int) ($duplicate->Paid ?? 0),
                    ],
                ], 409);
            }

            if ($priorFee = $this->priorFeeBlocker($studentClass)) {
                return $this->reply($this->priorFeeRefusal($priorFee), 422);
            }

            $preview = app(MonthlyRenewalPeriodService::class)->previewPeriod($studentClass, $newStartDate, $newEndDate);
            $rate = $preview['rate'];
            $rateUnit = $preview['rate_unit'];
            $globalDur = $preview['session_duration'];
            $periodSessionCount = $preview['sessions'];
            $periodTotalHours = $preview['hours'];
            $periodCharge = $preview['charge'];

            $discountSnapshot = app(TransactionDiscountCalculator::class)->calculate(
                max(0, $periodCharge), $discountInput, $actorId, $actorRole
            );
            $newPayload = [
                'StudentID' => (int) $studentClass->StudentID,
                'GradeID' => (int) ($studentClass->GradeID ?? 1),
                'SubjectID' => (int) ($studentClass->SubjectID ?? 1),
                'TeacherID' => (int) ($studentClass->TeacherID ?? 0),
                'by1' => (int) ($studentClass->by1 ?? 1),
                'Period' => (int) ($studentClass->Period ?? 4),
                'StartDate' => $newStartDate,
                'EndDate' => $newEndDate,
                'week' => $studentClass->week,
                'time' => $studentClass->time,
                'week1' => $studentClass->week1,
                'time1' => $studentClass->time1,
                'week2' => $studentClass->week2,
                'time2' => $studentClass->time2,
                'week3' => $studentClass->week3,
                'time3' => $studentClass->time3,
                'week4' => $studentClass->week4,
                'time4' => $studentClass->time4,
                'week5' => $studentClass->week5,
                'time5' => $studentClass->time5,
                'week6' => $studentClass->week6,
                'time6' => $studentClass->time6,
                'duration1' => $studentClass->duration1,
                'duration2' => $studentClass->duration2,
                'duration3' => $studentClass->duration3,
                'duration4' => $studentClass->duration4,
                'duration5' => $studentClass->duration5,
                'duration6' => $studentClass->duration6,
                'TotalHours' => $periodTotalHours,
                'Memo' => $studentClass->Memo,
                'Charge' => $discountSnapshot['final_amount'],
                'Pay' => 0,
                'PayDate' => null,
                'Paid' => 0,
                'Disconunt' => null,
                'Rate' => $rate,
                'rate_unit' => $rateUnit,
                'LearnTimeID' => $studentClass->LearnTimeID,
                'room_id' => $studentClass->room_id,
                'settlement_day' => $studentClass->settlement_day,
                'monthly_sessions' => $studentClass->monthly_sessions,
                'MDate' => now(),
                'Stop' => 0,
                'ScheduleMode' => 'date',
                'SessionCount' => $periodSessionCount,
                'SessionDuration' => $globalDur,
                'RemainingSessions' => $periodSessionCount,
                'ClassType' => $studentClass->ClassType ?: 'one_on_one',
                'UsedSessions' => 0,
                'pricing_snapshot' => $discountSnapshot,
            ];

            if ($teachingRefusal = $this->teachingCampusRefusal($studentClass)) {
                return $teachingRefusal;
            }
            $newCourse = $this->createCourseRecord($newPayload);
            $newCourse->initializePricingSnapshot($discountSnapshot);
            $this->carryTeachingCampus($studentClass, $newCourse);
            $newCourse->refresh();
            $adopted = app(MonthlyRenewalPeriodService::class)->adopt($studentClass, $newCourse, $periodReview['adoptable'], $actorId, $newEndDate);
            $studentClass->refresh(); // recomputeCounters may have changed the source's Stop

            // Close and cancel the old period before materializing the new
            // period. A legacy source course may contain future rows beyond
            // EndDate; leaving it active during generation makes the new
            // renewal look like a real student overlap.
            $studentClass->setAttribute('Stop', 1);
            // An unpaid old period must stay in the accounting queue, not vanish as settled.
            $studentClass->closed_reason = $this->courseNeedsPaymentReconciliation($studentClass) ? 'settled_pending' : 'settled';
            $studentClass->save();
            // #6456: record the close as an end, so the old period is not resumed like an old monthly pause.
            \App\Models\SecurityAuditEvent::append('student_class.closed', 'success', [
                'actor_type' => 'user', 'actor_id' => $actorId > 0 ? $actorId : null,
                'subject_type' => 'student_class', 'subject_id' => $studentClass->getKey(),
                'campus_id' => (int) (optional($studentClass->student)->CampusID ?: 0) ?: null,
            ], ['reason_code' => (string) $studentClass->closed_reason, 'source' => StudentClass::END_SOURCE_RENEWAL], true);
            $cancelled = $this->cancelFutureScheduledSessions($studentClass, 'settled');
            $studentClass->refresh();

            $sessionSync = app(ContractSessionSchedule::class)->ensureMonthlyFutureScheduledSessions($newCourse);
            // Raw rows: model toArray() would serialize SessionDate as UTC ISO and can shift the day.
            $this->refuseCrossCampusClash($newCourse, DB::table('ClassSession')->where('StudentClassID', (int) $newCourse->ID)
                ->where('Status', 'scheduled')->get(['SessionDate', 'StartTime', 'EndTime'])->map(fn ($row) => (array) $row));

            $billingPeriod = $periodReview['billing_period'];
            $totalAmount = max(0, (int) ($newCourse->Charge ?? 0));
            $dueDate = $periodReview['due_date'];

            // in-app #514: the line names the billed (label) month, the one the slip and every report show, not the cycle start month
            $periodLabel = Carbon::createFromFormat('!Y-m', $billingPeriod ?: substr($newStartDate, 0, 7))->locale('zh_TW')->isoFormat('YYYY年M月');
            // #3991: an unpriced term gets no bill; staff record a price or mark the term 免費／贈送 (never an unmarked NT$0 bill).
            $invoice = $totalAmount <= 0 && (int) $discountSnapshot['original_amount'] <= 0 ? null : app(InvoiceIssuer::class)->issue([ // a fully discounted term keeps its NT$0 bill as discount evidence
                'StudentID'      => (int) $newCourse->StudentID,
                'StudentClassID' => (int) $newCourse->ID,
                'IssueDate'      => Carbon::today()->toDateString(),
                'DueDate'        => $totalAmount > 0 ? null : $dueDate, // an estimate has no due date; finalize sets issue date + 7 days
                'TotalAmount'    => $totalAmount,
                'ScheduleModeAtIssue' => $newCourse->ScheduleMode,
                'billing_period' => $billingPeriod,
            ] + ($totalAmount > 0 ? ['Status' => Invoice::STATUS_ESTIMATE] : []) // Founder 2026-12-06: 預估 until the month is held, then billing:finalize-monthly-estimates issues the formal bill
              + ($totalAmount <= 0 ? [ // #4018: a fully discounted term is settled; the discount's approver stays on the bill (reconciled_by) and the snapshot is the evidence
                'Status' => 'paid', 'zero_amount_reason' => Invoice::ZERO_REASON_FULL_DISCOUNT,
                'reconciled_at' => now(), 'reconciled_by' => $actorId > 0 ? $actorId : null, 'billing_snapshot' => $discountSnapshot,
            ] : []), [[
                'StudentClassID' => (int) $newCourse->ID,
                'Description' => '月結費用 ' . $periodLabel,
                'Amount'      => $totalAmount,
                'PeriodStart' => $newStartDate,
                'PeriodEnd'   => $newEndDate,
            ]]);

            return $this->reply([
                'message' => '已建立月結新一期課程，舊期已結算',
                'mode' => 'renew_monthly',
                'source_closed' => true,
                'cancelled_source_sessions' => $cancelled,
                'session_sync' => $sessionSync,
                'adopted_session_ids' => $adopted,
                'source_course' => [
                    'id' => (int) $studentClass->ID,
                    'start_date' => ContractSessionSchedule::normalizeDateString($studentClass->StartDate),
                    'end_date' => ContractSessionSchedule::normalizeDateString($studentClass->EndDate),
                    'paid' => (int) ($studentClass->Paid ?? 0),
                    'stop' => (int) ($studentClass->Stop ?? 0),
                    'closed_reason' => $studentClass->closed_reason,
                ],
                'new_course' => [
                    'id' => (int) $newCourse->ID,
                    'start_date' => ContractSessionSchedule::normalizeDateString($newCourse->StartDate),
                    'end_date' => ContractSessionSchedule::normalizeDateString($newCourse->EndDate),
                    'settlement_day' => $newCourse->settlement_day,
                    'monthly_sessions' => $newCourse->monthly_sessions,
                    'schedule_mode' => $newCourse->ScheduleMode,
                    'paid' => (int) ($newCourse->Paid ?? 0),
                ],
                'invoice' => $invoice === null ? null : [
                    'id' => (int) $invoice->id,
                    'billing_period' => $invoice->billing_period,
                    'status' => $invoice->Status,
                    'total_amount' => (int) $invoice->TotalAmount,
                    'due_date' => ContractSessionSchedule::normalizeDateString($invoice->DueDate),
                ],
            ], 201);
        });
    }

    /** @param array{code: string, message: string} $blocker @return array<string, mixed> */
    private function priorFeeRefusal(array $blocker): array
    {
        return $blocker + ['errors' => ['prior_fee' => [$blocker['message']]]];
    }

    /** @param array<string, mixed> $body @return array{status: int, body: array<string, mixed>} */
    private function reply(array $body, int $status = 200): array
    {
        return ['status' => $status, 'body' => $body];
    }
}
