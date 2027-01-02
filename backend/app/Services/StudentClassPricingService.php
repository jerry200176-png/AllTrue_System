<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\StudentClass;
use App\Models\StudentClassPricingAmendment;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Resolve effective pricing without rewriting the legacy course Rate. */
class StudentClassPricingService
{
    /** @var array<string, array{rate:int, rate_unit:string, source:string, amendment_id:int|null}> */
    private array $cache = [];

    /**
     * #3756: a course's non-voided amendments, read once per service instance and reused for
     * every date (monthly billing and backlog catch-up call forDate() per lesson).
     *
     * @var array<int, \Illuminate\Support\Collection<int, StudentClassPricingAmendment>>
     */
    private array $amendmentsByCourse = [];

    /**
     * #6110: one query for every listed course's non-voided amendments, so a list that prices many courses
     * (tuition alerts, 22 courses = 22 queries) reads them once. Courses already read are left alone.
     *
     * @param  list<int>  $courseIds
     */
    public function preloadAmendments(array $courseIds): void
    {
        $ids = array_values(array_diff(array_unique(array_map('intval', $courseIds)), array_keys($this->amendmentsByCourse)));
        if ($ids === []) {
            return;
        }
        $grouped = StudentClassPricingAmendment::query()->whereIn('student_class_id', $ids)->whereNull('voided_at')->get()
            ->groupBy(fn (StudentClassPricingAmendment $row) => (int) $row->getAttribute('student_class_id'));
        foreach ($ids as $id) {
            $this->amendmentsByCourse[$id] = $grouped->get($id, collect());
        }
    }

    /** @return \Illuminate\Support\Collection<int, StudentClassPricingAmendment> */
    private function amendmentsFor(Model $course): \Illuminate\Support\Collection
    {
        if ($course->relationLoaded('pricingAmendments')) {
            return $course->getRelation('pricingAmendments');
        }
        $id = (int) $course->getAttribute('ID');
        if ($id > 0 && !isset($this->amendmentsByCourse[$id])) {
            $this->preloadAmendments([$id]);
        }
        return $this->amendmentsByCourse[$id] ?? collect();
    }

    private function lessonSplit(Model $course): ?StudentClassPricingAmendment
    {
        return $this->amendmentsFor($course)->first(fn ($a) => !$a->voided_at && $a->getAttribute('lesson_split'));
    }

    /** Show the two frozen quantities only for a slip that bills their exact total. */
    public function slipBreakdown(Model $course, int $total): array
    {
        $row = $this->lessonSplit($course);
        if (!$row) {
            return [];
        }
        $split = $row->getAttribute('lesson_split');
        $count = count($split['lesson_ids']);
        $first = $split['first_count'];
        $line = static fn (string $type, int $n, int $rate) => [
            'class_type' => $type, 'sessions' => $n, 'unit_price' => $rate, 'amount' => $n * $rate,
        ];

        $lines = [
            $line($split['first_type'], $first, $split['first_rate']),
            $line($split['next_type'], $count - $first, (int) $row->getAttribute('rate')),
        ];
        return array_sum(array_column($lines, 'amount')) === $total ? ['price_segments' => $lines] : [];
    }

    /** Use the actual net debits, not the first N lessons. Unmatched usage needs a review.
     * @return array<int, array{amount:?int}>
     */
    public function endedLessonPrices(array $courses, array $observed): array
    {
        $this->preloadAmendments(array_keys($observed));
        $splits = array_filter(array_map($this->lessonSplit(...), array_intersect_key($courses, $observed)));
        if (!$splits) {
            return [];
        }
        $debits = DB::table('session_deduction_ledger')->whereIn('student_class_id', array_keys($splits))
            ->whereIn('source', SessionDeductionService::USAGE_LEDGER_SOURCES)
            ->groupBy('student_class_id', 'class_session_id')
            ->selectRaw("student_class_id, class_session_id, SUM(CASE event_type WHEN 'deduct' THEN 1 WHEN 'reverse' THEN -1 ELSE 0 END) AS net")
            ->having('net', '<>', 0)->get()->groupBy('student_class_id');
        $counts = app(LessonBalance::class)->forContracts(array_keys($splits));
        $evidence = SessionDeductionService::observedLessonIds(array_keys($splits));
        $prices = [];
        foreach ($splits as $id => $row) {
            $rows = $debits->get($id, collect());
            $amount = 0;
            $valid = isset($counts[$id]) && $rows->count() === max($observed[$id], $counts[$id]['used'])
                && !array_diff_key($evidence[$id] ?? [], $rows->keyBy('class_session_id')->all());
            foreach ($rows as $debit) {
                $rate = $row->lessonRate((int) $debit->class_session_id);
                if ($rate === null || (int) $debit->net !== 1) {
                    $valid = false;
                    break;
                }
                $amount += $rate;
            }
            $prices[$id] = ['amount' => $valid ? $amount : null];
        }

        return $prices;
    }

    /** The agreed price travels with the lesson. Unknown replacements cannot be priced from a date. */
    public function forLesson(Model $course, ClassSession $lesson): array
    {
        $row = $this->lessonSplit($course);
        if (!$row) {
            return $this->forDate($course, (string) $lesson->SessionDate);
        }

        return ['rate' => $row->lessonRate((int) $lesson->getKey()) ?? 0, 'rate_unit' => 'session',
            'source' => 'pricing_amendment', 'amendment_id' => (int) $row->getKey()];
    }

    public function matchesLessonTotal(StudentClass $course, int $amount): bool
    {
        if ($this->lessonSplit($course)) {
            return $this->slipBreakdown($course, $amount) !== [];
        }
        $lessons = (int) $course->SessionCount;
        $hourly = strtolower(trim((string) ($course->rate_unit ?? 'session'))) === 'hour';
        $units = $hourly ? $lessons * max(30, (int) ($course->SessionDuration ?: 120)) / 60 : $lessons;
        // The planned duration is already precise. Never subtract a whole-hour rounding adjustment from it.
        return (int) round((float) ($course->Rate ?? 0) * $units) === $amount
            || ($hourly && app(\App\Services\Billing\HourlyContractHours::class)->matchesLessonHours($course, $amount));
    }

    /**
     * @return array{rate:int, rate_unit:string, source:string, amendment_id:int|null}
     */
    public function forDate(Model $course, string|CarbonInterface $date): array
    {
        $dateValue = $date instanceof CarbonInterface ? $date->toDateString() : substr($date, 0, 10);
        $courseId = (int) $course->getAttribute('ID');
        $key = $courseId . '|' . $dateValue;
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $amendments = $this->amendmentsFor($course);
        // Latest effective_from on or before the date; the higher id wins a tie (stable sorts).
        $amendment = $amendments
            ->filter(fn ($row) => !$row->voided_at && substr((string) $row->effective_from, 0, 10) <= $dateValue)
            ->sortByDesc('id')->sortByDesc('effective_from')->first();

        if ($amendment) {
            return $this->cache[$key] = [
                'rate' => (int) $amendment->getAttribute('rate'),
                'rate_unit' => $this->normalizeRateUnit((string) $amendment->getAttribute('rate_unit')),
                'source' => 'pricing_amendment',
                'amendment_id' => (int) $amendment->getKey(),
            ];
        }

        return $this->cache[$key] = [
            'rate' => max(0, (int) round((float) ($course->getAttribute('Rate') ?? 0))),
            'rate_unit' => $this->normalizeRateUnit((string) ($course->getAttribute('rate_unit') ?? 'session')),
            'source' => 'student_class_rate',
            'amendment_id' => null,
        ];
    }

    /**
     * 單價 printed on a payment slip (Founder 2026-11-16), display only: the course's price in force over the slip's
     * service dates, from the same resolver the monthly bill is priced with. Null when no price is set, or when the
     * price at the start and at the end of those dates differ: no single figure would be true for the whole slip.
     * ponytail: compares the two ends only; a change that starts and is undone inside one period is not noticed.
     *
     * @return array{unit_price: int|null, unit_price_unit: string}
     */
    public function slipUnitPrice(Model $course, ?string $from = null, ?string $to = null): array
    {
        $from = $from ? substr($from, 0, 10) : now('Asia/Taipei')->toDateString();
        $first = $this->forDate($course, $from);
        $last = $this->forDate($course, $to ? substr($to, 0, 10) : $from);
        $single = !$this->lessonSplit($course) && $first['rate'] > 0 && $first['rate'] === $last['rate'] && $first['rate_unit'] === $last['rate_unit'];

        return ['unit_price' => $single ? $first['rate'] : null, 'unit_price_unit' => $first['rate_unit']];
    }

    /** @return array<int,int> Duration-derived adjustments in the locked course's original schedule, by lesson ID. */
    public function scheduledHourlyAdjustments(StudentClass $previous): array
    {
        $lessons = DB::table('ClassSession')->where('StudentClassID', $previous->getKey())
            ->where('Status', 'scheduled')->whereNotNull('session_charge')
            ->select('id', 'session_charge')
            ->selectRaw('WEEKDAY(SessionDate) + 1 AS weekday, TIMESTAMPDIFF(MINUTE, StartTime, EndTime) AS minutes')
            ->orderBy('id')->lockForUpdate()->get();
        $adjustments = [];
        foreach ($lessons as $lesson) {
            $minutes = (int) $lesson->minutes;
            $fee = (int) $lesson->session_charge;
            $standard = $previous->resolveSessionDurationForWeekday((int) $lesson->weekday);
            if ($minutes > 0 && $standard > 0 && $fee === self::hourlyLessonCharge((float) $previous->Rate, $minutes)) {
                $adjustments[(int) $lesson->id] = $fee - self::hourlyLessonCharge((float) $previous->Rate, $standard);
            }
        }

        return $adjustments;
    }

    /** Finish after a rebuild, partial sync or count change. Replacement lessons already use the new contract base.
     * @param array<int,int> $previousAdjustments
     */
    public function applyScheduledHourlyPrices(StudentClass $course, array $previousAdjustments, int $unclampedCharge): int
    {
        $charge = $unclampedCharge - array_sum($previousAdjustments);
        $lessons = ClassSession::query()->where('StudentClassID', $course->getKey())
            ->whereIntegerInRaw('id', array_keys($previousAdjustments))->where('Status', 'scheduled')
            ->select('ClassSession.*')
            ->selectRaw('WEEKDAY(SessionDate) + 1 AS weekday, TIMESTAMPDIFF(MINUTE, StartTime, EndTime) AS minutes')
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($lessons as $lesson) {
            $standard = $course->resolveSessionDurationForWeekday((int) $lesson->getAttribute('weekday'));
            $minutes = (int) $lesson->getAttribute('minutes');
            if ($minutes <= 0 || $standard <= 0) {
                $charge += $previousAdjustments[$lesson->id];
                continue;
            }
            $fee = self::hourlyLessonCharge((float) $course->Rate, $minutes);
            $charge += $fee - self::hourlyLessonCharge((float) $course->Rate, $standard);
            $lesson->session_charge = $fee;
            if ($lesson->isDirty('session_charge')) {
                $lesson->save(); // ClassSessionObserver records both prices, operator and campus.
            }
        }

        return max(0, $charge);
    }

    public static function hourlyLessonCharge(float $rate, int $minutes): int
    {
        return (int) round($rate * ($minutes / 60));
    }

    private function normalizeRateUnit(string $rateUnit): string
    {
        return in_array(strtolower(trim($rateUnit)), ['session', 'hour'], true)
            ? strtolower(trim($rateUnit))
            : 'session';
    }
}
