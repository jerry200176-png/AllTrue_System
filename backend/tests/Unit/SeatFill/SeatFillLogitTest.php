<?php

namespace Tests\Unit\SeatFill;

use App\Services\SeatFill\SeatFillLogit;
use PHPUnit\Framework\TestCase;

/**
 * ABOUTME: Checks that the seat-fill fit finds a preference planted in made-up choices, and says so when it cannot fit.
 * ABOUTME: All numbers are invented.
 */
class SeatFillLogitTest extends TestCase
{
    public function test_finds_the_planted_preference_and_ignores_what_does_not_matter(): void
    {
        $weights = SeatFillLogit::fit($this->choices(3000), 2);

        $this->assertNotNull($weights);
        $this->assertEqualsWithDelta(log(3), $weights[0], 0.02); // three of four take the row with fact 0
        $this->assertEqualsWithDelta(0.0, $weights[1], 0.02);
        $this->assertEqualsWithDelta([0.75, 0.25], SeatFillLogit::probabilities([[0 => 1.0], []], $weights), 0.01);
        $this->assertSame($weights, SeatFillLogit::fit($this->choices(3000), 2));
    }

    public function test_few_choices_are_believed_less_and_the_size_of_a_fact_does_not_matter(): void
    {
        $few = SeatFillLogit::fit($this->choices(40), 2);
        $this->assertGreaterThan(0.1, $few[0]);
        $this->assertLessThan(0.9 * log(3), $few[0]);
        $this->assertEqualsWithDelta($few[0], 1000 * SeatFillLogit::fit($this->choices(40, 1000.0), 2)[0], 0.001);
    }

    public function test_heavier_choices_count_more(): void
    {
        $rows = [[0 => 1.0], []];
        $samples = [
            ...array_fill(0, 50, ['weight' => 3.0, 'rows' => $rows, 'chosen' => [1.0, 0.0]]),
            ...array_fill(0, 50, ['weight' => 1.0, 'rows' => $rows, 'chosen' => [0.0, 1.0]]),
        ];
        $this->assertGreaterThan(0.5, SeatFillLogit::fit($samples, 1)[0]);
    }

    public function test_broken_numbers_give_no_weights(): void
    {
        $samples = $this->choices(40);
        $samples[7]['rows'][0][0] = NAN;
        $this->assertNull(SeatFillLogit::fit($samples, 2));
    }

    /** @return list<array{weight:float, rows:list<array<int, float>>, chosen:list<float>}> */
    private function choices(int $n, float $size = 1.0): array
    {
        return array_map(fn (int $i): array => [
            'weight' => 1.0,
            'rows' => $i % 8 < 4 ? [[0 => $size, 1 => 1.0], []] : [[0 => $size], [1 => 1.0]],
            'chosen' => $i % 4 === 0 ? [0.0, 1.0] : [1.0, 0.0],
        ], range(0, $n - 1));
    }
}
