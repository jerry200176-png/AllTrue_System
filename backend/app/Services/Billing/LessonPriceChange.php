<?php

namespace App\Services\Billing;

use App\Models\{ClassSession, Invoice, InvoiceItem, PaymentReport, SecurityAuditEvent, StudentClass};
use App\Services\ManualSessionBookingService;
use App\Services\Scheduling\ContractScheduleQuota;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** One change of tuition within a counted course. The price labels do not change scheduling or payroll. */
final class LessonPriceChange
{
    /** Called again with the course locked, even when a preview passed before the price change. */
    public static function hasSplit(StudentClass $course): bool
    {
        return \App\Models\StudentClassPricingAmendment::agreedLessonIds((int) $course->ID) !== [];
    }

    public static function requireSinglePrice(StudentClass $course): void
    {
        abort_if(self::hasSplit($course), 422, '這份合約有兩種單價，不能用單一價格重算，請先核對帳務。');
    }

    /** A memo/time edit may round-trip the original rate. Never replace the agreement with rate × count. */
    public static function preserveFee(StudentClass $course, array &$fields): void
    {
        if (!self::hasSplit($course)) {
            return;
        }
        foreach (['StudentID', 'StartDate', 'ClassType', 'Rate', 'rate_unit', 'SessionCount', 'ScheduleMode', 'deduction_basis',
            'Charge', 'Disconunt', 'PackageID', 'scheduling_policy', 'agreed_renewal_price'] as $key) {
            if (!array_key_exists($key, $fields)) {
                continue;
            }
            $old = $course->getAttribute($key);
            $sameNumber = is_numeric($old) && is_numeric($fields[$key]) && (float) $old === (float) $fields[$key];
            $sameDay = $key === 'StartDate' && substr((string) $fields[$key], 0, 10) === substr((string) $old, 0, 10);
            abort_unless($fields[$key] === $old || $sameNumber || $sameDay, 422,
                '已分段計價，不能直接更改開課日、班型、單價、堂數或計費方式。');
            unset($fields[$key]);
        }
    }

    /** A single bill for the agreed total, including when a stale client tries to bill an item only. */
    public static function guardInvoice(StudentClass $course, array $data, ?int $endedAmount): void
    {
        if (!self::hasSplit($course)) {
            return;
        }
        $id = (int) $course->ID;
        $items = $data['Items'] ?? [];
        $amount = $endedAmount ?? (int) $course->Charge;
        abort_if((int) ($data['StudentClassID'] ?? 0) !== $id || (int) $data['TotalAmount'] !== $amount
            || ($course->Stop && $course->closed_reason && $endedAmount === null)
            || !empty($data['MonthlySplit']) || count($items) > 1
            || ($items && ((int) ($items[0]['StudentClassID'] ?? $id) !== $id || (int) $items[0]['Amount'] !== $amount))
            || $course->Paid || $course->Pay || $course->PayDate
            || Invoice::query()->where('StudentClassID', $id)->notVoided()->exists()
            || Invoice::standaloneCountLineBills([$id])->exists()
            || PaymentReport::query()->where('StudentClassID', $id)->whereIn('status', ['pending', 'confirmed'])->exists(),
            422, '請重新核對帳務，分段計價的課程只能依應收總額開一張繳費單。');
    }

    public function options(StudentClass $course, bool $lock = false): array
    {
        $count = (int) $course->SessionCount;
        $rate = (int) $course->Rate;
        $id = (int) $course->getKey();
        if ($course->ScheduleMode !== 'count' || $course->rate_unit !== 'session' || $course->isPartOfPackage()
            || $course->isActualDurationBasis() || $course->scheduling_policy === ManualSessionBookingService::POLICY
            || !in_array($course->ClassType, StudentClass::TRIAL_TARGET_CLASS_TYPES, true) || $course->Stop || $course->closed_reason
            || $course->isUsageSettlementLocked() || $course->settlement_snapshot || $course->Paid || $course->Pay || $course->PayDate
            || $count < 2 || $rate < 1 || (float) $rate !== (float) $course->Rate || $rate * $count !== (int) $course->Charge
            || $course->Disconunt || ($course->agreed_renewal_price !== null && (float) $course->agreed_renewal_price !== (float) $rate)
            || !Schema::hasColumn('student_class_pricing_amendments', 'lesson_split')) {
            return ['available' => false];
        }
        foreach ([Invoice::query(), InvoiceItem::query(), PaymentReport::query()] as $query) {
            if ($query->where('StudentClassID', $id)->when($lock, fn ($q) => $q->sharedLock())->exists()) {
                return ['available' => false];
            }
        }
        if ($course->pricingAmendments()->when($lock, fn ($q) => $q->sharedLock())->exists()) {
            return ['available' => false];
        }

        $rows = ClassSession::query()->where('StudentClassID', $id)->orderBy('SessionDate')->orderBy('StartTime')->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $slots = ContractScheduleQuota::purchasedRows($rows);
        if ($slots->count() !== $count || $slots->contains(fn (ClassSession $s) => !$s->SessionDate || $s->session_charge !== null
            || $s->IsContractException || !in_array($s->Status, ['scheduled', 'rescheduled', ...ClassSession::HELD_STATUSES], true))) {
            return ['available' => false];
        }
        $lessons = $slots->map(fn (ClassSession $s) => ['id' => (int) $s->id, 'date' => substr($s->SessionDate, 0, 10)])->all();
        if ($lessons[0]['date'] === $lessons[$count - 1]['date']) {
            return ['available' => false];
        }
        $version = hash('sha256', json_encode([$id, $course->StudentID, $course->ClassType, $rate, $lessons], JSON_THROW_ON_ERROR));

        return ['available' => true, 'lessons' => $lessons, 'rate' => $rate, 'class_type' => $course->ClassType, 'version' => $version];
    }

    public function apply(StudentClass $original, array $input, int $actor, ?array $campuses): array
    {
        return DB::transaction(function () use ($original, $input, $actor, $campuses) {
            $campus = (int) DB::table('Student')->where('id', $original->StudentID)->lockForUpdate()->value('CampusID');
            abort_if($actor < 1 || $campus < 1 || ($campuses !== null && !in_array($campus, $campuses, true)), 403);
            $course = StudentClass::query()->whereKey($original->ID)->lockForUpdate()->firstOrFail();
            abort_unless((int) $course->StudentID === (int) $original->StudentID, 409, '課程已變動，請重新開啟。');
            $offer = $this->options($course, true);
            abort_unless($offer['available'] && $offer['version'] === $input['version'], 409, '課程或帳務已變動，請重新開啟核對。');

            $lessons = $offer['lessons'];
            $first = array_search((int) $input['class_session_id'], array_column($lessons, 'id'), true);
            abort_unless($first && $lessons[$first - 1]['date'] !== $lessons[$first]['date'], 422, '請選擇第二堂以後、當天的第一堂課。');
            $newRate = (int) $input['next_rate'];
            $charge = $first * $offer['rate'] + (count($lessons) - $first) * $newRate;
            abort_if($newRate === $offer['rate'] || $charge !== (int) $input['expected_charge'], 422, '請核對單價和合計。');

            $course->pricingAmendments()->create([
                'effective_from' => $lessons[$first]['date'], 'rate' => $newRate, 'rate_unit' => 'session',
                'source_reference' => 'ClassSession:'.$lessons[$first]['id'], 'created_by_user_id' => $actor,
                'reason' => '第 '.($first + 1).' 堂起調整單堂學費',
                'lesson_split' => [
                    'first_count' => $first, 'lesson_ids' => array_column($lessons, 'id'), 'first_rate' => $offer['rate'],
                    'first_type' => $input['first_type'], 'next_type' => $input['next_type'],
                ],
            ]);
            AgreedFeeCorrection::setCharge((int) $course->ID, $charge);
            SecurityAuditEvent::append('billing.lesson_price_changed', 'success', [
                'campus_id' => $campus, 'actor_type' => 'user', 'actor_id' => $actor,
                'subject_type' => 'student_class', 'subject_id' => $course->ID,
            ], ['old_charge' => (int) $course->Charge, 'new_charge' => $charge], true);

            return ['charge' => $charge];
        }, 3);
    }
}
