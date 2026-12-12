<?php

namespace App\Services;

use RuntimeException;

/**
 * The reference exam-date table (resources/data/school_exam_reference, written by
 * scripts/exams/build-school-exam-reference.py from the same rows as the 段考日期 panel) and the matching the nightly
 * fill needs (#6165). normalizeSchool() and whole() mirror frontend/src/lib/schoolExamReference.js; the shared
 * tests/Fixtures/school_exam_reference_cases.json runs in both test suites so the two cannot drift.
 */
class SchoolExamPeriodReference
{
    public const CITIES = ['臺北市', '新北市', '基隆市', '桃園市', '新竹市', '新竹縣', '苗栗縣', '臺中市', '彰化縣', '南投縣', '雲林縣',
        '嘉義市', '嘉義縣', '臺南市', '高雄市', '屏東縣', '宜蘭縣', '花蓮縣', '臺東縣', '澎湖縣', '金門縣', '連江縣'];
    private const NOISE = ['代用', '小'];
    // JavaScript's \s, so a name spaced with a full-width blank normalizes the same on both sides.
    private const SPACE = '/[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+/u';

    /** @var array<string, list<array>> normalized school name => its rows [city, school, grade, exam, seq, start, end] */
    private array $byName = [];

    /** @param list<array> $rows */
    public function __construct(public int $year, public int $semester, array $rows)
    {
        foreach ($rows as $row) {
            $this->byName[self::normalizeSchool($row[1])['name']][] = $row;
        }
    }

    /** The committed table. Any malformed line stops the run before anything is written. */
    public static function load(?string $dir = null): self
    {
        $dir ??= base_path('resources/data/school_exam_reference');
        $term = json_decode((string) @file_get_contents("$dir/term.json"), true);
        $files = glob("$dir/rows-*.generated.js") ?: [];
        if (!is_array($term) || !is_int($term['year'] ?? null) || !in_array($term['semester'] ?? null, [1, 2], true) || $files === []) {
            throw new RuntimeException('school exam reference table missing');
        }
        sort($files);
        $rows = [];
        foreach ($files as $file) {
            foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                if (str_starts_with($line, '//') || $line === 'export default [' || $line === '];' || $line === '') {
                    continue;
                }
                $row = json_decode(rtrim($line, ','), true);
                if (!is_array($row) || count($row) !== 7 || !in_array($row[4], [1, 2, 3], true)
                    || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $row[5]) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $row[6])
                    || $row[5] > $row[6]) {
                    throw new RuntimeException('school exam reference row malformed in ' . basename($file));
                }
                $rows[] = $row;
            }
        }

        return new self($term['year'], $term['semester'], $rows);
    }

    /** Port of normalizeSchool() in schoolExamReference.js: "臺北市立大安國民中學" is ['city' => '臺北市', 'name' => '大安國中']. */
    public static function normalizeSchool(string $raw): array
    {
        $s = str_replace('台', '臺', (string) preg_replace(self::SPACE, '', $raw));
        $city = '';
        if (preg_match('/[（(]([^（()）]*)[）)]\z/u', $s, $m, PREG_OFFSET_CAPTURE)) {
            $inner = $m[1][0];
            $short = array_map(fn ($c) => mb_substr($c, 0, 2), self::CITIES);
            if (in_array($inner, $short, true) || in_array($inner, self::CITIES, true) || in_array($inner, self::NOISE, true)) {
                if (!in_array($inner, self::NOISE, true)) {
                    $city = $inner;
                }
                $s = substr($s, 0, $m[0][1]);
            }
        }
        foreach (self::CITIES as $c) {
            if (str_starts_with($s, $c) && mb_strlen($s) > mb_strlen($c) + 2) {
                $city = $c;
                $s = substr($s, strlen($c));
                break;
            }
        }
        $s = (string) preg_replace('/^(市立|縣立|國立|私立|立)/u', '', $s);
        $s = str_replace(['國民中學', '國民小學'], ['國中', '國小'], $s);
        $s = (string) preg_replace('/高級中等學校|高級中學/u', '高中', $s);

        return ['city' => $city, 'name' => $s];
    }

    /** Port of `whole` in referenceFor(): the row's date is for every grade of the school, not some grades or one subject. */
    public static function whole(array $row): bool
    {
        [, $school, $grade, $exam] = $row;
        $kind = self::normalizeSchool($school)['name'];

        return !preg_match('/[（(]/u', $exam) && ($grade === '全校'
            || ($grade === '一~六年級' && str_ends_with($kind, '國小')) || ($grade === '國中' && str_ends_with($kind, '國中')));
    }

    /**
     * Rows the nightly fill may use for one campus school, or [] (#6165). $names is the listed name, then the spellings
     * students typed (as the panel passes them). The reference school must be in the city typed in the name or, when
     * nobody typed one, in $usualCity (the campus's usual city). A same-named school elsewhere is never used. Stricter
     * than the panel's `sure` where it differs: two different typed cities match nothing.
     *
     * @param list<string> $names
     * @return list<array>
     */
    public function fillRows(array $names, string $usualCity): array
    {
        $wants = self::wants($names);
        // The listed official name carries a city nobody typed (see referenceFor()): only typed spellings may say it.
        $typed = array_values(array_unique(array_filter(array_column(count($wants) > 1 ? array_slice($wants, 1) : $wants, 'city'))));
        $city = count($typed) > 1 ? '' : (string) ($typed[0] ?? $usualCity);

        return $city === '' ? [] : $this->schoolRows($names, $city);
    }

    /**
     * Rows of the one reference school these names point at ($city, when given, narrows it first), or [] when it is
     * not exactly one. Without a city this only tells the campus's usual city; it never decides a fill by itself.
     *
     * @param list<string> $names
     * @return list<array>
     */
    public function schoolRows(array $names, string $city = ''): array
    {
        $hits = [];
        foreach (array_unique(array_column(self::wants($names), 'name')) as $name) {
            array_push($hits, ...($this->byName[$name] ?? []));
        }
        if ($city !== '') {
            // A two-character city ("新竹") written without 市 or 縣 covers both, as inCity() does.
            $hits = array_values(array_filter($hits, fn ($r) => $r[0] === $city || (mb_strlen($city) === 2 && str_starts_with($r[0], $city))));
        }

        return self::schoolCount($hits) === 1 ? $hits : [];
    }

    private static function wants(array $names): array
    {
        return array_values(array_filter(array_map([self::class, 'normalizeSchool'], $names), fn ($w) => $w['name'] !== ''));
    }

    private static function schoolCount(array $rows): int
    {
        return count(array_unique(array_map(fn ($r) => $r[0] . '|' . $r[1], $rows)));
    }
}
