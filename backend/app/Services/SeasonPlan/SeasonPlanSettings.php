<?php

namespace App\Services\SeasonPlan;

use Illuminate\Support\Carbon;

/** config/season_plan.php as rules: who sees the plan, which days are open, who is held back, which exam comes next. */
final class SeasonPlanSettings
{
    public static function enabledFor(int $campusId): bool
    {
        $list = trim((string) config('season_plan.campus_ids'));

        return $campusId > 0 && ($list === '*' || in_array($campusId, array_map('intval', explode(',', $list)), true));
    }

    /** @return array{key:string,name:string,starts_on:string,ends_on:string,closure:string,closed_dates:list<string>} */
    public static function season(): array
    {
        $key = (string) config('season_plan.current');
        $season = config("season_plan.seasons.$key") ?? throw new \LogicException("Unknown season: $key");

        return ['key' => $key] + $season;
    }

    /** The same student always gets the same answer in one season: int(sha256("key:id")) % 100, as in lists made outside the app. */
    public static function heldBack(int $studentId): bool
    {
        $draw = array_reduce(str_split(hash('sha256', self::season()['key'] . ':' . $studentId)), fn (int $r, string $hex) => ($r * 16 + hexdec($hex)) % 100, 0);

        return $draw < (int) config('season_plan.holdout_percent');
    }

    /** @return list<string> open season days after today */
    public static function openDates(): array
    {
        $season = self::season();
        $dates = [];
        for ($day = Carbon::parse($season['starts_on']); $day->toDateString() <= $season['ends_on']; $day->addDay()) {
            if ($day->toDateString() > self::today() && !in_array($day->toDateString(), $season['closed_dates'], true)) {
                $dates[] = $day->toDateString();
            }
        }

        return $dates;
    }

    /** 「2/5（五）」 */
    public static function dayLabel(string $date): string
    {
        $day = Carbon::parse($date);

        return "{$day->month}/{$day->day}（" . ['日', '一', '二', '三', '四', '五', '六'][$day->dayOfWeek] . '）';
    }

    public static function today(): string
    {
        return Carbon::now('Asia/Taipei')->toDateString();
    }

    /** @return array{grade:int,name:string,starts_on:string,ends_on:string,unconfirmed?:bool}|null the first exam of the grade after the season */
    public static function nextExam(int $grade): ?array
    {
        return collect(config('season_plan.exams'))->where('grade', $grade)
            ->where('starts_on', '>', self::season()['ends_on'])->sortBy('starts_on')->first();
    }

    /** @return array{name:string,ends_on:string,next:string}|null the exam of the grade inside the season, and the one after it */
    public static function examInSeason(int $grade): ?array
    {
        ['starts_on' => $from, 'ends_on' => $to] = self::season();
        $exam = collect(config('season_plan.exams'))->where('grade', $grade)->whereBetween('starts_on', [$from, $to])->first();
        $next = self::nextExam($grade);

        return $exam && $next ? ['name' => $exam['name'], 'ends_on' => $exam['ends_on'], 'next' => $next['name']] : null;
    }

    public static function isExamDay(int $grade, string $date): bool
    {
        return collect(config('season_plan.exams'))->contains(
            fn (array $e) => $e['grade'] === $grade && $e['starts_on'] <= $date && $date <= $e['ends_on']
        );
    }
}
