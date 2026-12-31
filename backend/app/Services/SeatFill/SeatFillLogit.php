<?php

namespace App\Services\SeatFill;

/**
 * ABOUTME: Fits a conditional logit: which facts about a weekly time made families choose it over the other times they had.
 * ABOUTME: Pure arithmetic (Newton steps with ridge shrinkage) and deterministic; it knows nothing of lessons or the database.
 *
 * A row of facts is fact number => value; a fact that is missing is zero.
 *
 * @phpstan-type Row array<int, float>
 * @phpstan-type Sample array{weight:float, rows:list<Row>, chosen:list<float>}
 */
final class SeatFillLogit
{
    private const SHRINKAGE = 10.0;
    private const MAX_ROUNDS = 50;

    /**
     * @param list<Sample> $samples one per past choice: a row of facts per possible time, and the share of the choice on each
     * @return list<float>|null one weight per fact; null when the fit did not settle on usable numbers
     */
    public static function fit(array $samples, int $facts): ?array
    {
        $weights = array_fill(0, $facts, 0.0);
        $shrinkage = self::shrinkage($samples, $facts);
        [$loss, $step] = self::look($samples, $weights, $shrinkage);
        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $length = 1.0;
            do {
                $next = array_map(fn (float $weight, float $by): float => $weight - $length * $by, $weights, $step);
                [$nextLoss, $nextStep] = self::look($samples, $next, $shrinkage);
                $length /= 2;
            } while ($nextLoss > $loss && $length > 1e-6);
            if (!($loss - $nextLoss > 1e-9 * $loss)) { // settled, or no longer a number
                return is_finite($nextLoss) ? $weights : null;
            }
            [$weights, $loss, $step] = [$next, $nextLoss, $nextStep];
        }

        return null;
    }

    /**
     * @param list<Row> $rows
     * @param list<float> $weights
     * @return list<float> how likely each row is, summing to one
     */
    public static function probabilities(array $rows, array $weights): array
    {
        $scores = [];
        foreach ($rows as $row) {
            $score = 0.0;
            foreach ($row as $f => $value) {
                $score += $value * $weights[$f];
            }
            $scores[] = $score;
        }
        $top = $scores === [] ? 0.0 : max($scores);
        $parts = array_map(fn (float $score): float => exp($score - $top), $scores);
        $all = array_sum($parts);

        return array_map(fn (float $part): float => $part / $all, $parts);
    }

    /**
     * How hard to hold each weight near zero: by the variance of its fact over all rows, so facts of any size are held alike.
     *
     * @param list<Sample> $samples
     * @return list<float>
     */
    private static function shrinkage(array $samples, int $facts): array
    {
        $rows = array_merge([], ...array_column($samples, 'rows'));
        $n = max(1, count($rows));
        $variance = fn (array $values): float => array_sum(array_map(fn (float $value): float => $value ** 2, $values)) / $n - (array_sum($values) / $n) ** 2;

        return array_map(fn (int $f): float => self::SHRINKAGE * $variance(array_column($rows, $f)) + 1e-6, range(0, $facts - 1));
    }

    /**
     * How badly these weights explain the choices, and the Newton step (slope divided by curve) that should do better.
     *
     * @param list<Sample> $samples
     * @param list<float> $weights
     * @param list<float> $shrinkage
     * @return array{0:float, 1:list<float>}
     */
    private static function look(array $samples, array $weights, array $shrinkage): array
    {
        $size = count($weights);
        $loss = 0.0;
        $slope = $curve = [];
        foreach ($weights as $f => $weight) {
            $loss += $shrinkage[$f] / 2 * $weight * $weight;
            $slope[$f] = $shrinkage[$f] * $weight;
            $curve[$f] = array_fill(0, $size, 0.0);
            $curve[$f][$f] = $shrinkage[$f];
        }
        foreach ($samples as ['weight' => $weight, 'rows' => $rows, 'chosen' => $chosen]) {
            $mean = array_fill(0, $size, 0.0);
            foreach (self::probabilities($rows, $weights) as $r => $likely) {
                $loss -= $weight * $chosen[$r] * log(max($likely, 1e-300));
                foreach ($rows[$r] as $f => $value) {
                    $slope[$f] += $weight * ($likely - $chosen[$r]) * $value;
                    $mean[$f] += $likely * $value;
                    $scaled = $weight * $likely * $value;
                    foreach ($rows[$r] as $g => $other) {
                        $curve[$f][$g] += $scaled * $other;
                    }
                }
            }
            foreach ($mean as $f => $value) {
                foreach ($mean as $g => $other) {
                    $curve[$f][$g] -= $weight * $value * $other;
                }
            }
        }

        return [$loss, self::solve($curve, $slope)];
    }

    /**
     * Gauss-Jordan elimination; the shrinkage on the diagonal keeps every pivot above zero.
     *
     * @param list<list<float>> $curve
     * @param list<float> $slope
     * @return list<float> x where curve * x = slope
     */
    private static function solve(array $curve, array $slope): array
    {
        foreach ($curve as $p => $_) {
            foreach ($curve as $f => $row) {
                $times = $f === $p ? 0.0 : $row[$p] / $curve[$p][$p];
                foreach ($times === 0.0 ? [] : $curve[$p] as $g => $value) {
                    $curve[$f][$g] -= $times * $value;
                }
                $slope[$f] -= $times * $slope[$p];
            }
        }

        return array_map(fn (int $p): float => $slope[$p] / $curve[$p][$p], array_keys($slope));
    }
}
