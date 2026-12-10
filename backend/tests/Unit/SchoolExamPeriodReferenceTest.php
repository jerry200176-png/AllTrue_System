<?php

namespace Tests\Unit;

use App\Services\SchoolExamPeriodReference;
use PHPUnit\Framework\TestCase;

/** #6165: the PHP matcher reads the shared fixture the JS panel test reads, so the two cannot drift. */
class SchoolExamPeriodReferenceTest extends TestCase
{
    private function cases(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/../Fixtures/school_exam_reference_cases.json'), true);
    }

    public function test_shared_fixture_names_whole_school_dates_and_matches(): void
    {
        $cases = $this->cases();
        foreach ($cases['normalize'] as $c) {
            $this->assertSame(['city' => $c['city'], 'name' => $c['name']], SchoolExamPeriodReference::normalizeSchool($c['input']), $c['input']);
        }
        foreach ($cases['whole'] as $c) {
            $this->assertSame($c['whole'], SchoolExamPeriodReference::whole($c['row']), implode(' ', $c['row']));
        }
        $ref = new SchoolExamPeriodReference(115, 1, $cases['sample']['rows']);
        foreach ($cases['match'] as $c) {
            $rows = $ref->schoolRows($c['names'], $c['city']);
            $this->assertSame($c['school'], $rows ? $rows[0][0] . '|' . $rows[0][1] : null, implode('/', $c['names']));
        }
    }

    public function test_committed_table_loads(): void
    {
        $ref = SchoolExamPeriodReference::load(__DIR__ . '/../../resources/data/school_exam_reference');
        $this->assertSame([115, 1], [$ref->year, $ref->semester]);
        $this->assertNotSame([], $ref->schoolRows(['臺北市立大安國民中學']));
    }

    public function test_a_malformed_row_stops_the_load(): void
    {
        $dir = sys_get_temp_dir() . '/sepr-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("$dir/term.json", '{"year":115,"semester":1}');
        file_put_contents("$dir/rows-01.generated.js", "export default [\n[\"臺北市\",\"甲國中\",\"國中\",\"期末\",3,\"2027-01-20\",\"2027-01-19\"],\n];\n");
        try {
            $this->expectException(\RuntimeException::class);
            SchoolExamPeriodReference::load($dir);
        } finally {
            @unlink("$dir/term.json");
            @unlink("$dir/rows-01.generated.js");
            @rmdir($dir);
        }
    }
}
