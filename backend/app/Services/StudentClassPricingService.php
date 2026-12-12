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

        $amendments = $course->relationLoaded('pricingAmendments')
            ? $course->getRelation('pricingAmendments')
            : ($courseId > 0
                ? ($this->amendmentsByCourse[$courseId] ??= StudentClassPricingAmendment::query()
                    ->where('student_class_id', $courseId)
                    ->whereNull('voided_at')
                    ->get())
                : collect());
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
        $single = $first['rate'] > 0 && $first['rate'] === $last['rate'] && $first['rate_unit'] === $last['rate_unit'];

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
