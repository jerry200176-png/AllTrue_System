<?php

namespace App\Services;

use App\Models\ExamRound;
use App\Models\ExamScore;
use App\Models\ExamScoreAuditLog;
use App\Models\Notification;
use App\Models\Student;
use App\Models\StudentClass;
use Illuminate\Support\Facades\DB;

/**
 * #6225 v1: a parent or the student (through the parent's LINE entry) reports a 段考 score into the same exam_scores row the
 * teacher uses. Visible at once, no approval step. A value from another source is never overwritten: it is parked in
 * pending_* with needs_check, so both numbers stay for the people to compare. The same reporter may correct its own value.
 * While a check is open only the parked reporter may change its number; anyone else waits for staff (nothing is lost).
 * Notice goes to the campus (directors: teachers have no notification center yet) and names the subject teacher; the
 * teacher sees the flag on the exam page. Teacher LINE push comes with #6224 v2.
 */
class ExamScoreSelfReportService
{
    public const REPORTERS = ['parent', 'student'];

    /** @return \Illuminate\Database\Eloquent\Collection<int, ExamRound> rounds the child can report into: published or closed, own campus, own grade or already scored */
    public function reportableRounds(Student $student)
    {
        return ExamRound::query()
            ->where('campus_id', (int) $student->CampusID)
            ->whereIn('status', ['published', 'closed'])
            ->orderByDesc('exam_date')->orderByDesc('id')->limit(20)
            ->with('subjects')->get()
            ->filter(fn (ExamRound $r) => $this->eligible($r, $student))
            ->values();
    }

    /**
     * @return array{status: string, score: ExamScore} status: created | corrected | needs_check | unchanged
     */
    public function report(Student $student, int $roundId, int $subjectId, ?float $score, bool $isAbsent, string $reporter, int $parentSessionId): array
    {
        if (!in_array($reporter, self::REPORTERS, true)) {
            throw new \InvalidArgumentException('reporter');
        }

        return DB::transaction(function () use ($student, $roundId, $subjectId, $score, $isAbsent, $reporter, $parentSessionId) {
            $round = ExamRound::query()->whereKey($roundId)->lockForUpdate()->first();
            if (!$round || !in_array($round->status, ['published', 'closed'], true) || !$this->eligible($round, $student)) {
                throw new \DomainException('not_found');
            }
            $subject = $round->subjects()->whereKey($subjectId)->first();
            if (!$subject) {
                throw new \DomainException('not_found');
            }
            if ($isAbsent) {
                $score = null;
            } elseif ($score === null || $score < 0 || $score > (float) $subject->max_score) {
                throw new \DomainException('score_range');
            } else {
                $score = round($score, 2);
            }

            $record = ExamScore::query()->where('exam_round_id', $round->id)->where('student_id', $student->id)
                ->where('exam_round_subject_id', $subjectId)->lockForUpdate()->first();
            // student_id and the subject are how ExamRoundController::history finds and names the entry.
            $fields = ['score', 'is_absent', 'source', 'needs_check', 'pending_score', 'pending_is_absent', 'pending_source', 'student_id', 'exam_round_subject_id'];

            if (!$record) {
                $record = ExamScore::create([
                    'exam_round_id' => $round->id, 'exam_round_subject_id' => $subjectId, 'student_id' => $student->id,
                    'score' => $score, 'is_absent' => $isAbsent, 'source' => $reporter,
                    'reported_by_parent_session_id' => $parentSessionId, 'recorded_at' => now(),
                ]);
                $this->audit($round, $record, 'score_self_reported', null, $record->only($fields));
                $this->notifyTeacher($round, $student, $subject->name, $record, false);

                return ['status' => 'created', 'score' => $record];
            }

            if ($this->same($record->score, $record->is_absent, $score, $isAbsent)
                || ($record->needs_check && $record->pending_source === $reporter
                    && $this->same($record->pending_score, (bool) $record->pending_is_absent, $score, $isAbsent))) {
                return ['status' => 'unchanged', 'score' => $record];
            }

            $before = $record->only($fields);
            if ($record->needs_check && $record->pending_source !== $reporter) {
                throw new \DomainException('pending_check');
            }
            if ($record->source === $reporter && !$record->needs_check) {
                $record->fill(['score' => $score, 'is_absent' => $isAbsent, 'reported_by_parent_session_id' => $parentSessionId,
                    'recorded_at' => now()])->save();
                $this->audit($round, $record, 'score_self_corrected', $before, $record->only($fields));
                $this->notifyTeacher($round, $student, $subject->name, $record, false);

                return ['status' => 'corrected', 'score' => $record];
            }

            $record->fill(['needs_check' => true, 'pending_score' => $score, 'pending_is_absent' => $isAbsent,
                'pending_source' => $reporter])->save();
            $this->audit($round, $record, 'score_conflict_reported', $before, $record->only($fields));
            $this->notifyTeacher($round, $student, $subject->name, $record, true);

            return ['status' => 'needs_check', 'score' => $record];
        });
    }

    /** Teacher ids for this exam subject: the student's active classes whose subject name contains it. */
    public function subjectTeacherIds(Student $student, string $examSubject): array
    {
        return StudentClass::query()
            ->join('Subject', 'Subject.id', '=', 'StudentClass.SubjectID')
            ->where('StudentClass.StudentID', $student->id)
            ->where(fn ($q) => $q->whereNull('StudentClass.Stop')->orWhere('StudentClass.Stop', 0))
            ->where('Subject.Subject_Name', 'like', '%' . str_replace(['%', '_'], ['\%', '\_'], $examSubject) . '%')
            ->whereNotNull('StudentClass.TeacherID')
            ->distinct()->pluck('StudentClass.TeacherID')->map(fn ($id) => (int) $id)->filter()->values()->all();
    }

    private function eligible(ExamRound $round, Student $student): bool
    {
        $grades = array_map('intval', $round->grade_ids ?? []);

        return (int) $round->campus_id === (int) $student->CampusID
            && (in_array((int) $student->ClassID, $grades, true)
                || ExamScore::query()->where('exam_round_id', $round->id)->where('student_id', $student->id)->exists());
    }

    private function same($aScore, bool $aAbsent, ?float $bScore, bool $bAbsent): bool
    {
        if ($aAbsent || $bAbsent) {
            return $aAbsent === $bAbsent;
        }

        return $aScore !== null && $bScore !== null && (float) $aScore === (float) $bScore;
    }

    private function audit(ExamRound $round, ExamScore $record, string $action, ?array $before, array $after): void
    {
        ExamScoreAuditLog::create([
            'exam_round_id' => $round->id, 'exam_score_id' => $record->id, 'campus_id' => (int) $round->campus_id,
            'actor_user_id' => null, 'action' => $action, 'before' => $before, 'after' => $after,
        ]);
    }

    private function notifyTeacher(ExamRound $round, Student $student, string $subjectName, ExamScore $record, bool $conflict): void
    {
        $who = ($record->pending_source ?? $record->source) === 'student' ? '學生' : '家長';
        $teachers = DB::table('User')->whereIn('ID', $this->subjectTeacherIds($student, $subjectName) ?: [0])->pluck('Name')->implode('、');
        Notification::query()->updateOrCreate(
            ['SourceKey' => ($conflict ? 'exam_score_check:' : 'exam_score_report:') . $record->id],
            [
                'CampusID' => (int) $round->campus_id, 'Type' => 'exam_score', 'Severity' => $conflict ? 'medium' : 'low',
                'Title' => $conflict ? "段考分數需要核對：{$subjectName}" : "{$who}回填了段考分數：{$subjectName}",
                'Body' => "{$student->name}｜{$round->title}｜{$subjectName}" . ($teachers !== '' ? "｜科任：{$teachers}" : '')
                    . ($conflict ? '。兩個分數不同，請到段考成績頁核對。' : ''),
                'SourceType' => 'exam_score', 'SourceID' => $record->id,
                'Payload' => ['exam_round_id' => (int) $round->id, 'student_id' => (int) $student->id],
                'OccurredAt' => now(), 'ResolvedAt' => null,
            ]
        );
    }
}
