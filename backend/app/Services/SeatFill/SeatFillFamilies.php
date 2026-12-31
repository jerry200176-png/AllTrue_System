<?php

namespace App\Services\SeatFill;

use App\Models\AdmissionInquiry;
use App\Services\AdmissionInquiryService;
use Illuminate\Support\Facades\DB;

/**
 * ABOUTME: Tells which students and inquiries share one parent, so that a morning's list has a family phoned once.
 * ABOUTME: Compares the phone number on file and hands out only a made-up family name; the number never leaves this class.
 */
final class SeatFillFamilies
{
    /** A number on file for more students than this is a placeholder, not a parent. */
    private const MOST_CHILDREN = 6;

    /** @var array<string, string> person => family */
    private array $families = [];

    /**
     * @param list<int> $students
     * @param list<int> $inquiries
     */
    public function __construct(array $students, array $inquiries)
    {
        $phones = [];
        foreach ($students === [] ? [] : DB::table('Student')->whereIn('id', $students)->whereNotNull('parent_phone')->pluck('parent_phone', 'id') as $student => $phone) {
            $phone = AdmissionInquiryService::normalizePhone((string) $phone);
            if (strlen($phone) >= 8) {
                $phones[$phone][] = 'student:'.$student;
            }
        }
        $phones = array_filter($phones, fn (array $children): bool => count($children) <= self::MOST_CHILDREN);
        // The form's number is encrypted; its hash, made per campus, is enough to compare.
        $asked = $inquiries === [] ? collect() : AdmissionInquiry::query()->whereIn('id', $inquiries)->orderBy('id')->get(['id', 'campus_id', 'parent_phone_hash']);
        foreach ($asked->groupBy('campus_id') as $campus => $rows) {
            $hashes = [];
            foreach (array_keys($phones) as $phone) {
                $hashes[AdmissionInquiryService::identityHash((int) $campus, (string) $phone, 'phone')] = $phone;
            }
            foreach ($rows as $row) {
                $phones[$hashes[$row->parent_phone_hash] ?? $campus.'|'.$row->parent_phone_hash][] = 'inquiry:'.$row->id;
            }
        }
        foreach ($phones as $people) {
            $this->families += array_fill_keys($people, $people[0]);
        }
    }

    public function of(string $person): string
    {
        return $this->families[$person] ?? $person;
    }
}
