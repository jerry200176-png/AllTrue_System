<?php

namespace Tests\Feature;

use App\Models\SchoolExamPeriod;
use App\Models\Student;
use App\Services\SchoolExamPeriodReference;
use Database\Factories\CampusFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** #6165 nightly fill of blank 段考 dates from the reference table. Fake school names only. */
class FillSchoolExamPeriodsFromReferenceTest extends TestCase
{
    use RefreshDatabase;

    private const ROWS = [
        ['臺北市', '甲測試國中', '國中', '第一次期中', 1, '2026-10-08', '2026-10-09'],
        ['臺北市', '甲測試國中', '國中', '第二次期中', 2, '2026-12-01', '2026-12-02'],
        ['臺北市', '甲測試國中', '國中', '第二次期中', 2, '2026-12-03', '2026-12-04'], // two dates: left for a person
        ['臺北市', '甲測試國中', '國中', '期末', 3, '2027-01-18', '2027-01-20'],
        ['臺北市', '乙測試國中', '國中', '第一次期中', 1, '2026-10-13', '2026-10-14'],
        ['臺北市', '乙測試國中', '國中', '期末', 3, '2027-01-19', '2027-01-20'],
        ['新北市', '乙測試國中', '國中', '第一次期中', 1, '2026-10-20', '2026-10-21'],
        ['新北市', '丙測試國中', '國中', '期末', 3, '2027-01-14', '2027-01-15'],
        ['桃園市', '丙測試國中', '國中', '期末', 3, '2027-01-12', '2027-01-13'],
        ['臺北市', '丁測試國中', '國中', '期末', 3, '2027-01-21', '2027-01-22'],
        ['新北市', '丁測試國中', '國中', '期末', 3, '2027-01-07', '2027-01-08'],
        ['臺北市', '戊測試國中', '國中', '期末', 3, '2027-01-18', '2027-01-19'],
        ['臺北市', '己測試國中', '國中', '期末', 3, '2027-01-19', '2027-01-20'],
        ['新北市', '庚測試國中', '國中', '期末', 3, '2027-01-11', '2027-01-12'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(SchoolExamPeriodReference::class, new SchoolExamPeriodReference(115, 1, self::ROWS));
        $this->travelTo(now()->setDate(2026, 12, 10));
    }

    private function student(int $campus, string $school): void
    {
        Student::create(['name' => 'S', 'CampusID' => $campus, 'ClassID' => 9, 'SchoolName' => $school, 'enable' => 1, 'MDT' => now()]);
    }

    private function saved(int $campus, string $school, int $seq, array $o = []): SchoolExamPeriod
    {
        return SchoolExamPeriod::create($o + ['campus_id' => $campus, 'school_name' => $school, 'academic_year' => 115,
            'semester' => 1, 'seq' => $seq, 'label' => '期末考', 'start_date' => '2027-01-05', 'end_date' => '2027-01-06',
            'grade_ids' => null, 'grade_key' => 'all', 'created_by' => 7]);
    }

    private function slots(int $campus): array
    {
        return SchoolExamPeriod::query()->where('campus_id', $campus)->orderBy('id')->get()
            ->map(fn ($p) => "{$p->school_name}|{$p->academic_year}-{$p->semester}|{$p->seq}|{$p->grade_key}|{$p->start_date->toDateString()}")->all();
    }

    public function test_fills_only_blank_whole_school_single_date_slots_in_the_typed_or_usual_city(): void
    {
        $a = (int) CampusFactory::new()->create()->id;
        $b = (int) CampusFactory::new()->create()->id;
        // 甲, 戊, 己 (臺北) and 庚 (新北) are found once in the table: 3 of 4 make 臺北 campus A's usual city.
        $this->student($a, '甲測試國中');
        $this->student($a, '戊測試國中');
        $this->student($a, '己測試國中');
        $this->student($a, '庚測試國中');       // the only 庚 is in 新北, not the usual city: left alone
        $this->student($a, '臺北市乙測試國中'); // typed city
        $this->student($a, '丙測試國中');       // 新北 or 桃園, neither the campus's city: left alone
        $this->student($a, '丁測試國中');       // 臺北 or 新北: the usual city decides
        $this->saved($a, '甲測試國民中學', 1);  // saved under another spelling
        $this->saved($a, '臺北市乙測試國中', 3, ['grade_ids' => [9], 'grade_key' => '9']); // grade-scoped still blocks
        $this->saved($a, '甲測試國中', 3, ['semester' => 2]); // another term does not block
        // Campus B has fewer than 3 schools found once in the table: no usual city, only the typed-city school is filled.
        $this->student($b, '甲測試國中');
        $this->student($b, '臺北市乙測試國中');
        $kept = $this->saved($b, '甲測試國中', 3);
        $before = [$this->slots($a), $this->slots($b)];

        $this->artisan('exam-periods:fill-reference', ['--dry-run' => true])
            ->expectsOutputToContain('filled=7 term=115-1 dry_run=1')->assertSuccessful();
        $this->assertSame($before, [$this->slots($a), $this->slots($b)]);

        // One printed line can satisfy only one expectsOutputToContain, so read the output directly.
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('exam-periods:fill-reference'));
        $out = \Illuminate\Support\Facades\Artisan::output();
        $this->assertStringContainsString("$a:5", $out);
        $this->assertStringContainsString("$b:2", $out);
        $this->assertEqualsCanonicalizing(array_merge($before[0], [
            '甲測試國中|115-1|3|all|2027-01-18',
            '臺北市乙測試國中|115-1|1|all|2026-10-13',
            '丁測試國中|115-1|3|all|2027-01-21',
            '戊測試國中|115-1|3|all|2027-01-18',
            '己測試國中|115-1|3|all|2027-01-19',
        ]), $this->slots($a));
        $this->assertEqualsCanonicalizing(array_merge($before[1], [
            '臺北市乙測試國中|115-1|1|all|2026-10-13',
            '臺北市乙測試國中|115-1|3|all|2027-01-19',
        ]), $this->slots($b));
        $row = SchoolExamPeriod::query()->where('campus_id', $a)->where('school_name', '丁測試國中')->sole();
        $this->assertSame(['期末考', null, null, '2027-01-22'], [$row->label, $row->grade_ids, $row->created_by, $row->end_date->toDateString()]);
        $this->assertSame('2027-01-05', $kept->fresh()->start_date->toDateString());

        $this->artisan('exam-periods:fill-reference')->expectsOutputToContain('filled=0')->assertSuccessful();
        $this->assertCount(8, $this->slots($a));
        $this->assertCount(3, $this->slots($b));
    }

    public function test_nothing_is_filled_when_the_table_is_not_for_the_current_term(): void
    {
        $this->travelTo(now()->setDate(2027, 3, 1));
        $a = (int) CampusFactory::new()->create()->id;
        $this->student($a, '甲測試國中');

        $this->artisan('exam-periods:fill-reference')->expectsOutputToContain('filled=0 term=115-2')->assertSuccessful();
        $this->assertSame([], $this->slots($a));
    }

    public function test_a_closed_campus_is_skipped(): void
    {
        // 校名帶縣市才會被帶入；同一位學生放在啟用的分校當對照，證明這筆資料本來會被帶入。
        $closed = (int) CampusFactory::new()->create(['active' => false])->id;
        $open = (int) CampusFactory::new()->create()->id;
        $this->student($closed, '臺北市乙測試國中');
        $this->student($open, '臺北市乙測試國中');

        $this->artisan('exam-periods:fill-reference')->assertSuccessful();
        $this->assertNotSame([], $this->slots($open));
        $this->assertSame([], $this->slots($closed));
    }
}
