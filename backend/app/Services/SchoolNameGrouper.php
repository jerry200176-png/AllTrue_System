<?php

namespace App\Services;

use App\Models\Student;

/** Groups free-text Student.SchoolName spellings into one display name (names only, no student data). */
class SchoolNameGrouper
{
    public function __construct(private SchoolDirectory $directory)
    {
    }

    /**
     * One campus's active students' schools, one entry per school (spellings grouped), most students first: what the
     * 段考日期 panel lists and what the nightly reference fill works on (#6165). School names and counts only.
     *
     * @return list<array{key: string, school_name: string, student_count: int, variants: list<string>}>
     */
    public function campusGroups(int $campusId): array
    {
        $groups = [];
        $rows = Student::query()->where('CampusID', $campusId)->where('enable', 1)
            ->whereNotNull('SchoolName')->where('SchoolName', '!=', '')
            ->selectRaw('SchoolName as n, COUNT(*) as c')->groupBy('SchoolName')->toBase()->get();
        foreach ($rows as $row) {
            $raw = trim((string) $row->n);
            $key = $this->key($raw);
            if ($key === '') {
                continue;
            }
            $g = $groups[$key] ?? ['key' => $key, 'school_name' => $this->display($raw), 'student_count' => 0, 'variants' => []];
            $g['student_count'] += (int) $row->c;
            $g['variants'][] = $raw;
            $groups[$key] = $g;
        }
        $data = array_values($groups);
        usort($data, fn ($a, $b) => $b['student_count'] <=> $a['student_count']);

        return $data;
    }

    /** Stable key: catalogue canonical (when exact name/alias hit) else normalized raw text. */
    public function key(string $raw): string
    {
        return $this->directory->normalize($this->canonical($raw) ?? $raw);
    }

    public function display(string $raw): string
    {
        return mb_substr($this->canonical($raw) ?? trim($raw), 0, 64);
    }

    /** True when the text is exactly a catalogued school name or alias. */
    public function isCatalogued(string $raw): bool
    {
        return $this->canonical($raw) !== null;
    }

    private function canonical(string $raw): ?string
    {
        $q = $this->directory->normalize($raw);
        if ($q === '') {
            return null;
        }
        foreach ($this->directory->search($raw, 5) as $hit) {
            $alias = $hit['matched_alias'];
            if ($this->directory->normalize($hit['canonical_name']) === $q
                || ($alias !== null && $this->directory->normalize($alias) === $q)) {
                return $hit['canonical_name'];
            }
        }

        return null;
    }
}
