<?php

namespace App\Services;

use App\Models\StudentClass;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;

/** #6065: the dates staff pick one by one for a subject of a count package, checked and turned into session slots. */
final class PackagePlannedDates
{
    public function __construct(private ScheduleGuardService $guard) {}

    /** Sibling subjects share one student seat, but each teacher in the same room needs a seat. */
    public static function conflicts(array $meta, array $rows, bool $lock, array $rooms = []): array
    {
        // A new guard per plan avoids reusing its campus/room caches on commit or a transaction retry.
        $guard = app(ScheduleGuardService::class);
        $keys = $conflicts = [];
        foreach ($rows as $i => $s) {
            $course = $meta[$s['StudentClassID']];
            if (!$course['room_id']) continue;
            $key = $course['room_id'].'|'.$s['SessionDate'];
            $keys[$i] = $key;
            $rooms[$key][] = ['room_teacher_id' => (int) $course['teacher_id'],
                'start_time' => substr($s['StartTime'], 0, 5), 'end_time' => substr($s['EndTime'], 0, 5)];
        }
        foreach ($rows as $i => $s) {
            $issues = $guard->validateOccurrences($meta[$s['StudentClassID']], [[
                'date' => $s['SessionDate'], 'start_time' => $s['StartTime'], 'end_time' => $s['EndTime'],
            ]], true, $lock, isset($keys[$i]) ? $rooms[$keys[$i]] : []);
            if ($issues) $conflicts[$i] = $issues;
        }

        return $conflicts;
    }

    /**
     * Refuses (422) a bad or past date or time and (409) an overlap with another lesson of the student.
     * Nothing is written here: the caller materializes the slots of every subject together.
     *
     * @param  array<int, mixed>  $raw  'Y-m-d' or {date, start_time}
     * @return list<array<string, mixed>>  ClassSessionMaterializationService::upsertSlot payloads
     */
    public function slots(StudentClass $sc, int $subjectId, array $raw, string $startDate, string $defaultStart, int $durationMinutes, array $sharedIds = []): array
    {
        $slots = [];
        $maxDate = Carbon::today()->addDays(730)->toDateString();
        $seenSubjectSlots = [];
        foreach ($raw as $entry) {
            $pDateRaw = is_array($entry) ? ($entry['date'] ?? $entry['session_date'] ?? null) : $entry;
            $pTimeRaw = is_array($entry) ? ($entry['start_time'] ?? $defaultStart) : $defaultStart;
            if (!is_string($pDateRaw) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $pDateRaw)) {
                throw new HttpResponseException(response()->json(['message' => '逐堂日期格式須為 YYYY-MM-DD'], 422));
            }
            $parsedDate = Carbon::createFromFormat('!Y-m-d', $pDateRaw);
            if (!$parsedDate || $parsedDate->format('Y-m-d') !== $pDateRaw) {
                throw new HttpResponseException(response()->json(['message' => "無效的逐堂日期（{$pDateRaw}）"], 422));
            }
            if ($pDateRaw > $maxDate) {
                throw new HttpResponseException(response()->json(['message' => '逐堂日期不可超過 2 年（730 天）'], 422));
            }
            if (!is_string($pTimeRaw) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d(:00)?$/', $pTimeRaw)) {
                throw new HttpResponseException(response()->json(['message' => '逐堂開始時間格式須為 HH:MM（00:00–23:59）'], 422));
            }
            $pDate = $pDateRaw;
            if ($pDate < $startDate) {
                throw new HttpResponseException(response()->json(['message' => "逐堂日期不可早於該科開始日期（{$startDate}）"], 422));
            }
            $pStart = substr($pTimeRaw, 0, 5);
            $pStartCarbon = Carbon::createFromFormat('!Y-m-d H:i', "{$pDate} {$pStart}");
            $pEndCarbon = $pStartCarbon->copy()->addMinutes(max(30, $durationMinutes));
            if (!$pEndCarbon->isSameDay($pStartCarbon)) {
                throw new HttpResponseException(response()->json(['message' => "單堂課程不可跨日（{$pDate} {$pStart}）"], 422));
            }
            $pEnd = $pEndCarbon->format('H:i');
            if ($pEndCarbon->lte(Carbon::now())) {
                throw new HttpResponseException(response()->json(['message' => "逐堂排課只能安排尚未結束的日期與時間（{$pDate} {$pStart}）"], 422));
            }
            $slotKey = "{$pDate}|{$pStart}";
            if (isset($seenSubjectSlots[$slotKey])) {
                continue;
            }
            $seenSubjectSlots[$slotKey] = true;

            // Validate against pre-existing student sessions before materializing any member's planned dates
            // so group-package sibling subjects sharing an exact slot are not falsely flagged.
            $studentConflict = $this->guard->studentOverlapConflict($sc, $pDate, $pStart, $pEnd, $sharedIds);
            if ($studentConflict !== null) {
                throw new HttpResponseException(response()->json([
                    'message' => "學生於 {$pDate} {$pStart}–{$pEnd} 已有另一堂課，請改選其他時段。",
                    'conflicts' => [$studentConflict],
                ], 409));
            }

            $slots[] = [
                'StudentClassID'      => (int) $sc->ID,
                'SubjectID'           => $subjectId,
                'SessionDate'         => $pDate,
                'StartTime'           => $pStart . ':00',
                'EndTime'             => $pEnd . ':00',
                'Status'              => 'scheduled',
                'Note'                => '逐堂手動排課',
                'IsContractException' => 0,
                '_extra_occurrence'   => true,
                '_student_class'      => $sc,
            ];
        }

        return $slots;
    }
}
