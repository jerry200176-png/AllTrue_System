<?php

namespace App\Services\SeatFill;

/**
 * ABOUTME: Knows which weekly times families tend to choose, learnt from this company's own past enrolments.
 * ABOUTME: Pure PHP and never stored: every run learns afresh, so no learnt number ends up in the code or the repository.
 *
 * @phpstan-import-type Need from SeatFillRankerDemand
 * @phpstan-import-type Grid from SeatFillRankerDemand
 * @phpstan-import-type Sample from SeatFillLogit
 * @phpstan-import-type Enrolment from SeatFillPastEnrolments
 */
final class SeatFillTimeModel
{
    /** Needs that end in a new weekly time. A trial, a makeup or an owed lesson is not such a choice. */
    private const KINDS = ['new_student', 'add_subject', 'after_trial'];
    public const MIN_ENROLMENTS = 300; // with fewer the plain ranker is the safer choice
    public const LEARN_DAYS = 210;
    private const HALF_LIFE_DAYS = 90; // habits change with the school year, so older enrolments count less
    private const RECENT_DAYS = 60;

    /** @var array{0:SeatFillTimeFacts, 1:SeatFillRankerSnapshot, 2:int}|null */
    private ?array $facts = null;

    /** @var array<string, Grid> */
    private array $memo = [];

    /**
     * @param list<float> $weights one per SeatFillTimeFacts::NAMES
     * @param list<Enrolment> $recent
     */
    private function __construct(private readonly array $weights, private readonly array $recent, private readonly int $minute)
    {
    }

    /** @param int $moment wall-clock seconds; only what was known by then is used. Null = not enough to learn from */
    public static function learn(SeatFillPastEnrolments $past, int $moment): ?self
    {
        $enrolments = array_filter($past->recent($moment, self::LEARN_DAYS), fn (array $e): bool => $e['class_type'] !== 'trial');
        $samples = array_values(array_filter(array_map(fn (array $e): ?array => self::sample($past, $e, 0.5 ** (intdiv($moment - $e['at'], 86400) / self::HALF_LIFE_DAYS)), $enrolments)));
        $weights = count($samples) < self::MIN_ENROLMENTS ? null : SeatFillLogit::fit($samples, count(SeatFillTimeFacts::NAMES));

        return $weights === null ? null : (new self($weights, [], 0))->asOf($past, $moment);
    }

    /** The same weights, looking at the enrolments just before another moment. */
    public function asOf(SeatFillPastEnrolments $past, int $moment): self
    {
        return new self($this->weights, $past->recent($moment, self::RECENT_DAYS), intdiv($moment % 86400, 60));
    }

    /**
     * How likely each weekly time is for this need, summing to one.
     *
     * @param Need $need
     * @return Grid|null null = not a kind of need the model learnt
     */
    public function likelihood(array $need, SeatFillRankerSnapshot $snapshot): ?array
    {
        if ($need['class_type'] === 'trial' || !in_array($need['kind'] ?? '', self::KINDS, true)) {
            return null;
        }
        if ($this->facts === null || $this->facts[1] !== $snapshot || $this->facts[2] !== $need['campus_id']) {
            $this->facts = [new SeatFillTimeFacts($snapshot, $need['campus_id'], $this->recent, $this->minute), $snapshot, $need['campus_id']];
            $this->memo = [];
        }
        $key = implode('|', [$need['student_id'] ?? '', $need['grade'] ?? '', $need['subject_id'], $need['class_type'], $need['duration_min']]);
        if (!isset($this->memo[$key])) {
            $table = $this->facts[0]->table($need);
            $this->memo[$key] = [];
            foreach (SeatFillLogit::probabilities($table['rows'], $this->weights) as $i => $likely) {
                $this->memo[$key][intdiv($table['times'][$i], 1440)][$table['times'][$i] % 1440] = $likely;
            }
        }

        return $this->memo[$key];
    }

    /**
     * @param Enrolment $enrolment
     * @return Sample|null null = the family chose a time that is not on offer here, so there is nothing to learn
     */
    private static function sample(SeatFillPastEnrolments $past, array $enrolment, float $weight): ?array
    {
        ['at' => $at, 'campus_id' => $campus, 'slots' => $slots] = $enrolment;
        $facts = new SeatFillTimeFacts(new SeatFillRankerSnapshot($past->timetableBefore($enrolment)), $campus, $past->recent($at, self::RECENT_DAYS), intdiv($at % 86400, 60));
        ['times' => $times, 'rows' => $rows] = $facts->table($enrolment);
        $chosen = array_fill(0, count($times), 0.0);
        foreach ($slots as [$day, $start]) {
            // A start that is not on offer counts for the offered ones within half an hour.
            $match = array_keys($times, $day * 1440 + $start, true) ?: array_keys(array_filter($times, fn (int $time): bool => abs($time - $day * 1440 - $start) <= 30));
            foreach ($match as $i) {
                $chosen[$i] += 1 / count($match);
            }
        }
        $sum = array_sum($chosen); // the times taken share one choice

        return $sum > 0 ? ['weight' => $weight, 'rows' => $rows, 'chosen' => array_map(fn (float $share): float => $share / $sum, $chosen)] : null;
    }
}
