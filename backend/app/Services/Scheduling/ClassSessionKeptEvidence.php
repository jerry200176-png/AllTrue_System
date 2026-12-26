<?php

namespace App\Services\Scheduling;

use App\Models\LearningRecord;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Services\PackageDeductionService;
use App\Services\SubstituteScheduleService;
use App\Support\AttendanceStatus;
use App\Support\LearningRecordMutableOwnership;
use Illuminate\Support\Facades\DB;

/**
 * #6665 route B: what happens to the sign-in and learning record of the lesson that is merged away. Neither is deleted. The
 * sign-in moves to the kept lesson when that one has none, under the kept lesson's teacher, because pay counts sign-ins;
 * anything else stays on its lesson, voided with a reason no automatic restore accepts, as evidence.
 */
final class ClassSessionKeptEvidence
{
    /** Fixed text, not one of LearningRecordResurrectionPolicy's reasons. */
    private const REASON = '同時段重複上課：依據保留另一堂，本筆留作稽核附件';

    /** @return array{0: string, 1: string}|null */
    public static function refusal(object $keep, object $drop): ?array
    {
        $signIns = self::live('StudentSingIn', (int) $drop->id);
        $moves = $signIns !== [] && self::live('StudentSingIn', (int) $keep->id) === [];
        $status = $moves ? AttendanceStatus::sessionStatus((string) $signIns[0]['Status']) : '';

        return match (true) {
            // A teacher's own record is only given up for another one; a blank or back-filled row does not replace it.
            self::live('LearningRecord', (int) $drop->id) !== [] && self::live('LearningRecord', (int) $keep->id) === []
                || LearningRecordMutableOwnership::protectedRecordForSession((int) $drop->id, true) && !LearningRecordMutableOwnership::protectedRecordForSession((int) $keep->id, true)
                => ['kept_lesson_has_no_learning_record', '要留下的那堂還沒有老師寫的學習紀錄，請老師先補寫，才不會少掉這天的紀錄'],
            (int) $keep->PackageID > 0 && PackageDeductionService::slotNet((int) $keep->PackageID, [(string) $keep->SessionDate, (string) $keep->StartTimeHM], (int) $drop->id) >= 0
                => ['kept_lesson_not_charged', '要留下的那堂還沒有在方案扣堂，請先替那堂補點名，否則合併後這堂課不會算到'],
            $moves && StudentSignIn::query()->where('ClassSessionID', $keep->id)->sharedLock()->exists()
                => ['kept_lesson_sign_in_voided', '要留下的那堂點名曾被作廢，請先替那堂補點名'],
            $moves && count($signIns) > 1 => ['multiple_sign_ins', '要併掉的那堂有多筆點名，請先核對留下正確的一筆'],
            $moves && !in_array(strtolower((string) $keep->Status), $status === 'attended' ? ['attended', 'completed'] : [$status], true)
                => ['sign_in_status_differs', '點名狀態和要留下的那堂不一致，請先把那堂改成相同狀態'],
            default => null,
        };
    }

    /**
     * What write() will change: only those columns, before and after.
     *
     * @return list<array{table: string, id: int, action: string, before: array<string, mixed>, after: array<string, mixed>}>
     */
    public static function plan(object $keep, object $drop, StudentClass $keepCourse, int $actorId): array
    {
        $courseId = (int) $keepCourse->getKey();
        $void = ['VoidedAt' => now()->toDateTimeString(), 'VoidedByUserID' => $actorId, 'VoidReason' => self::REASON];
        $moved = self::live('StudentSingIn', (int) $keep->id) !== [] ? null : [
            'StudentClassID' => $courseId, 'ClassSessionID' => (int) $keep->id, 'SubjectID' => (int) $keepCourse->getAttribute('SubjectID'),
            'TeacherID' => SubstituteScheduleService::teacherForOccurrence($courseId, $keep->SessionDate, (int) $keepCourse->getAttribute('TeacherID'), (string) $keep->StartTimeHM, true),
        ];
        $plan = [];
        foreach (['StudentSingIn' => $moved, 'LearningRecord' => null] as $table => $move) {
            foreach (self::live($table, (int) $drop->id) as $row) {
                $after = $move ?? $void;
                $plan[] = ['table' => $table, 'id' => (int) $row['id'], 'action' => $move === null ? 'keep_as_evidence' : 'move_to_kept_lesson',
                    'before' => array_intersect_key($row, $after), 'after' => $after];
            }
        }

        return $plan;
    }

    /**
     * @param list<array<string, mixed>> $plan
     * @param 'before'|'after' $side
     */
    public static function write(array $plan, string $side): void
    {
        foreach ($plan as $row) {
            DB::table($row['table'])->where('id', $row['id'])->update($row[$side]);
        }
    }

    /** @param list<array<string, mixed>> $plan */
    public static function unchangedSince(array $plan): bool
    {
        return collect($plan)->every(static fn (array $row): bool => (array) DB::table($row['table'])->where('id', $row['id'])->sharedLock()
            ->first(array_keys($row['after'])) == $row['after']);
    }

    /**
     * @param 'StudentSingIn'|'LearningRecord' $table
     * @return list<array<string, mixed>>
     */
    private static function live(string $table, int $lessonId): array
    {
        $rows = ($table === 'StudentSingIn' ? StudentSignIn::query() : LearningRecord::query())
            ->where('ClassSessionID', $lessonId)->whereNull('VoidedAt')->orderBy('id')->sharedLock()->toBase()->get();

        return array_values($rows->map(static fn (object $row): array => (array) $row)->all());
    }
}
