<?php

namespace Tests\Unit;

use App\Services\CrossContractSubjects;
use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

final class CrossContractSubjectsTest extends TestCase
{
    use TestTrait;

    public function test_1130_same_course_or_missing_package_never_suffices(): void
    {
        $row = (object) ['resolved_subject_id' => 1, 'PackageID' => 9];
        $this->assertFalse(CrossContractSubjects::isSharedMultiSubject([]));
        $this->assertFalse(CrossContractSubjects::isSharedMultiSubject([[$row, $row]]));
        foreach ([[null, null], [0, 0], [9, 10], [null, 9], [9, 0]] as [$a, $b]) {
            $this->assertFalse(CrossContractSubjects::isSharedMultiSubject([
                [(object) ['resolved_subject_id' => 1, 'PackageID' => $a]],
                [(object) ['resolved_subject_id' => 2, 'PackageID' => $b]],
            ]));
        }
    }

    public function test_1130_order_and_extra_sessions_do_not_change_the_classification(): void
    {
        $this->seed = (int) (getenv('ERIS_SEED') ?: 1130);
        $this->limitTo(128)->forAll(
            Generators::choose(2, 6),
            Generators::vector(6, Generators::choose(0, 8)),
            Generators::vector(6, Generators::choose(0, 3)),
            Generators::choose(0, 2)
        )->then(function (int $size, array $subjects, array $packages, int $mode): void {
            $subjects = array_slice($subjects, 0, $size);
            $packages = $mode === 0 ? array_fill(0, $size, 1) : array_slice($packages, 0, $size);
            $courses = [];
            foreach ($subjects as $i => $subject) {
                $row = (object) ['resolved_subject_id' => $subject ?: null, 'PackageID' => $packages[$i] ?: null];
                $courses[500 + $i] = [$row, $row];
            }
            $expected = match (true) {
                in_array(0, $subjects, true) => 'unknown_subject',
                max(array_count_values($subjects)) > 1 => 'repeated_subject',
                $packages[0] > 0 && count(array_unique($packages)) === 1 => 'shared_multi_subject',
                default => 'other_multi_subject',
            };
            $this->assertSame($expected === 'shared_multi_subject', CrossContractSubjects::isSharedMultiSubject($courses));
            $this->assertSame($expected === 'shared_multi_subject', CrossContractSubjects::isSharedMultiSubject(array_reverse($courses, true)));
            $totals = CrossContractSubjects::counts([(object) [
                'course_count' => $size, 'subject_count' => count(array_unique(array_filter($subjects))),
                'min_subject' => min($subjects), 'min_package' => min($packages), 'max_package' => max($packages),
            ]]);
            $this->assertSame([$expected => 1], array_filter($totals));
        });
    }
}
