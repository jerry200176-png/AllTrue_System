<?php

namespace App\Services\TrueFit;

use App\Models\ClassSession;
use App\Models\ExamScore;
use App\Models\LearningRecord;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentLearningPlan;
use App\Models\StudentStudyTask;
use App\Models\TrueFitDiagnosis;
use App\Models\TrueFitMasteryEvidence;
use App\Models\TrueFitRemediation;
use App\Services\TeacherScopeService;
use App\Services\TrueFitService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Pure-read bridge uniting existing assessments (LearningRecord), exam scores (ExamScore),
 * learning plans / weekly study tasks (#4970/#5269), and prior TrueFit diagnosis/remediation/mastery
 * for a single teacher-owned session on an enabled pilot campus.
 */
final class TrueFitStudentContextService
{
    /**
     * @return array{data: array<string, mixed>}
     */
    public function fetchForTeacher(Request $request, int $teacherId): array
    {
        $session = $this->resolveSessionContext($request, $teacherId);
        $this->assertCampusAccess($request, $session['campus_id']);

        $studentId = $session['student_id'];
        $studentClassId = $session['student_class_id'];
        $campusId = $session['campus_id'];
        $today = Carbon::now(config('app.timezone', 'Asia/Taipei'))->toDateString();

        // 1. Existing assessments & learning progress strictly scoped to this teacher-owned course
        //    (never leaks another teacher's or another campus's LearningRecord).
        $recentLearningRecords = LearningRecord::query()
            ->active()
            ->where('StudentClassID', $studentClassId)
            ->whereDoesntHave('classSession', static function ($q) {
                $q->whereRaw("LOWER(COALESCE(Status, '')) = 'cancelled'");
            })
            ->orderByDesc('SessionDate')
            ->orderByDesc('id')
            ->limit(5)
            ->get()
            ->map(static fn (LearningRecord $rec): array => [
                'id' => (int) $rec->id,
                'student_class_id' => (int) $rec->StudentClassID,
                'session_date' => substr((string) ($rec->SessionDate ?? ''), 0, 10),
                'subject' => (string) ($rec->Subject ?? ''),
                'progress' => (string) ($rec->Progress ?? ''),
                'quiz_score' => (string) ($rec->QuizScore ?? ''),
                'homework_status' => (string) ($rec->HomeworkStatus ?? ''),
                'performance' => (string) ($rec->Performance ?? ''),
                'stuck_points' => (string) ($rec->StuckPoints ?? ''),
                'remedy' => (string) ($rec->Remedy ?? ''),
                'next_check' => (string) ($rec->NextCheck ?? ''),
                'check_result' => $rec->CheckResult !== null ? (string) $rec->CheckResult : null,
                'status' => (string) ($rec->Status ?? ''),
            ])
            ->values()
            ->all();

        // 2. Existing exam grades: published/closed rounds only, same campus, active student,
        //    actual score or absent, and strictly scoped to this course's subject aliases.
        $recentExamScores = [];
        $subjectAliases = $session['subject_name'] !== ''
            ? TeacherScopeService::subjectNameAliases($session['subject_name'])
            : [];
        if ($studentId > 0 && $session['student_enabled'] && $subjectAliases !== []) {
            $recentExamScores = ExamScore::query()
                ->with(['subject.round'])
                ->where('student_id', $studentId)
                ->where(static function ($q) {
                    $q->whereNotNull('score')->orWhere('is_absent', true);
                })
                ->whereHas('subject', static function ($sq) use ($campusId, $subjectAliases) {
                    $sq->whereIn('name', $subjectAliases)
                        ->whereHas('round', static function ($rq) use ($campusId) {
                            $rq->where('campus_id', $campusId)
                                ->whereIn('status', ['published', 'closed']);
                        });
                })
                ->orderByDesc('id')
                ->limit(5)
                ->get()
                ->map(static function (ExamScore $score): array {
                    $subject = $score->subject;
                    $round = $subject?->round;

                    return [
                        'id' => (int) $score->id,
                        'exam_title' => $round !== null ? (string) $round->title : '',
                        'exam_date' => $round !== null && $round->exam_date !== null ? $round->exam_date->toDateString() : null,
                        'subject_name' => $subject !== null ? (string) $subject->name : '',
                        'score' => $score->score !== null ? (float) $score->score : null,
                        'max_score' => $subject !== null ? (float) $subject->max_score : null,
                        'is_absent' => (bool) $score->is_absent,
                        'needs_check' => (bool) $score->needs_check,
                    ];
                })
                ->values()
                ->all();
        }

        // 3. Existing learning plan & weekly study tasks (#4970 / #5269).
        $planSummary = null;
        if ($studentId > 0) {
            /** @var StudentLearningPlan|null $plan */
            $plan = StudentLearningPlan::query()
                ->with('units')
                ->where('campus_id', $campusId)
                ->where('student_id', $studentId)
                ->where('student_class_id', $studentClassId)
                ->whereIn('status', ['active', 'draft'])
                ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
                ->orderByDesc('id')
                ->first();

            if ($plan instanceof StudentLearningPlan) {
                $units = $plan->units;
                $unitsDone = $units->filter(static fn ($u) => $u->completed_at !== null)->count();
                $planSummary = [
                    'id' => (int) $plan->id,
                    'title' => (string) $plan->title,
                    'status' => (string) $plan->status,
                    'plan_start' => $plan->plan_start->toDateString(),
                    'plan_end' => $plan->plan_end->toDateString(),
                    'units_total' => $units->count(),
                    'units_done' => $unitsDone,
                ];
            }
        }

        $tasksSummary = ['total' => 0, 'done' => 0, 'overdue' => 0, 'pending_items' => []];
        if ($studentId > 0) {
            $tasks = StudentStudyTask::query()
                ->where('campus_id', $campusId)
                ->where('student_id', $studentId)
                ->orderBy('due_date')
                ->orderBy('id')
                ->get();

            $doneCount = $tasks->filter(static fn (StudentStudyTask $t) => $t->done_at !== null)->count();
            $pending = $tasks->filter(static fn (StudentStudyTask $t) => $t->done_at === null)->values();
            $overdueCount = $pending->filter(
                static fn (StudentStudyTask $t) => $t->due_date->toDateString() < $today
            )->count();

            $tasksSummary = [
                'total' => $tasks->count(),
                'done' => $doneCount,
                'overdue' => $overdueCount,
                'pending_items' => $pending->take(3)->map(static fn (StudentStudyTask $t): array => [
                    'id' => (int) $t->id,
                    'title' => (string) $t->title,
                    'kind' => (string) $t->kind,
                    'due_date' => $t->due_date->toDateString(),
                ])->values()->all(),
            ];
        }

        // 4. Prior TrueFit diagnosis / remediation / mastery carry-forward for this course & teacher.
        /** @var TrueFitDiagnosis|null $latestDiagnosis */
        $latestDiagnosis = TrueFitDiagnosis::query()
            ->where('teacher_user_id', $teacherId)
            ->where('campus_id', $campusId)
            ->where('student_class_id', $studentClassId)
            ->orderByDesc('session_date')
            ->orderByDesc('id')
            ->first();

        /** @var TrueFitRemediation|null $latestRemediation */
        $latestRemediation = TrueFitRemediation::query()
            ->where('teacher_user_id', $teacherId)
            ->where('campus_id', $campusId)
            ->where('student_class_id', $studentClassId)
            ->orderByDesc('session_date')
            ->orderByDesc('id')
            ->first();

        /** @var TrueFitMasteryEvidence|null $latestMastery */
        $latestMastery = TrueFitMasteryEvidence::query()
            ->where('teacher_user_id', $teacherId)
            ->where('campus_id', $campusId)
            ->where('student_class_id', $studentClassId)
            ->orderByDesc('session_date')
            ->orderByDesc('id')
            ->first();

        $diagJson = is_array($latestDiagnosis?->diagnosis_json) ? $latestDiagnosis->diagnosis_json : null;
        $remJson = is_array($latestRemediation?->remediation_json) ? $latestRemediation->remediation_json : null;
        $masJson = is_array($latestMastery?->mastery_json) ? $latestMastery->mastery_json : null;

        return [
            'data' => [
                'student_id' => $studentId,
                'student_class_id' => $studentClassId,
                'campus_id' => $campusId,
                'subject_name' => $session['subject_name'],
                'recent_learning_records' => $recentLearningRecords,
                'recent_exam_scores' => $recentExamScores,
                'study_plan' => $planSummary,
                'study_tasks' => $tasksSummary,
                'latest_truefit' => [
                    'diagnosis' => $latestDiagnosis ? [
                        'id' => (int) $latestDiagnosis->id,
                        'session_date' => substr((string) $latestDiagnosis->session_date, 0, 10),
                        'label' => (string) ($diagJson['primary_misconception']['label'] ?? ''),
                        'statement' => (string) ($diagJson['primary_misconception']['statement'] ?? ''),
                        'recommended_checks' => array_values((array) ($diagJson['recommended_checks'] ?? [])),
                    ] : null,
                    'remediation' => $latestRemediation ? [
                        'id' => (int) $latestRemediation->id,
                        'session_date' => substr((string) $latestRemediation->session_date, 0, 10),
                        'target_label' => (string) ($remJson['target_misconception_label'] ?? ''),
                        'practice_moves' => array_values((array) ($remJson['practice_moves'] ?? [])),
                        'follow_up_window' => (string) ($remJson['follow_up_window'] ?? ''),
                    ] : null,
                    'mastery' => $latestMastery ? [
                        'id' => (int) $latestMastery->id,
                        'session_date' => substr((string) $latestMastery->session_date, 0, 10),
                        'target_label' => (string) ($masJson['target_misconception_label'] ?? ''),
                        'outcome' => (string) ($masJson['outcome'] ?? ''),
                        'next_review_window' => (string) ($masJson['next_review_window'] ?? ''),
                    ] : null,
                ],
            ],
        ];
    }

    /**
     * @return array{campus_id:int,student_id:int,student_enabled:bool,student_class_id:int,subject_name:string}
     */
    private function resolveSessionContext(Request $request, int $teacherId): array
    {
        $classSessionId = (int) $request->input('class_session_id', 0);
        if ($classSessionId > 0) {
            /** @var ClassSession|null $row */
            $row = ClassSession::query()->with(['studentClass.subjectRecord', 'studentClass.room', 'studentClass.student'])
                ->where('id', $classSessionId)
                ->first();
            if (!$row instanceof ClassSession) {
                throw ValidationException::withMessages(['class_session_id' => ['Session not found']]);
            }

            /** @var StudentClass|null $course */
            $course = $row->getRelationValue('studentClass');
            $isOwner = $course instanceof StudentClass
                && ((int) ($course->TeacherID ?? 0) === $teacherId || (int) ($row->TeacherID ?? 0) === $teacherId);
            if (!$isOwner) {
                throw ValidationException::withMessages(['class_session_id' => ['Forbidden']]);
            }

            return $this->contextFromCourse($course);
        }

        $studentClassId = (int) $request->input('student_class_id', 0);
        if ($studentClassId <= 0) {
            throw ValidationException::withMessages([
                'session' => ['Provide class_session_id or student_class_id'],
            ]);
        }

        /** @var StudentClass|null $course */
        $course = StudentClass::query()->with(['subjectRecord', 'room', 'student'])->find($studentClassId);
        if (!$course instanceof StudentClass || (int) ($course->TeacherID ?? 0) !== $teacherId) {
            throw ValidationException::withMessages(['student_class_id' => ['Forbidden']]);
        }

        return $this->contextFromCourse($course);
    }

    /**
     * @return array{campus_id:int,student_id:int,student_enabled:bool,student_class_id:int,subject_name:string}
     */
    private function contextFromCourse(StudentClass $course): array
    {
        /** @var Student|null $student */
        $student = $course->getRelationValue('student');
        $studentEnabled = $student instanceof Student ? (int) ($student->getAttribute('enable') ?? 1) === 1 : false;

        return [
            'campus_id' => $this->resolveCampusIdFromCourse($course),
            'student_id' => (int) ($course->StudentID ?? 0),
            'student_enabled' => $studentEnabled,
            'student_class_id' => (int) $course->ID,
            'subject_name' => $this->subjectNameFromCourse($course),
        ];
    }

    private function subjectNameFromCourse(StudentClass $course): string
    {
        /** @var \Illuminate\Database\Eloquent\Model|null $subject */
        $subject = $course->getRelationValue('subjectRecord');
        if ($subject) {
            $name = trim((string) ($subject->getAttribute('Subject_Name') ?? $subject->getAttribute('Name') ?? $subject->getAttribute('name') ?? ''));
            if ($name !== '') {
                return $name;
            }
        }

        // Legacy fallback strictly from authoritative server DB (BaseData where Name='課程'), never from client input.
        $subjectId = (int) ($course->SubjectID ?? 0);
        if ($subjectId > 0) {
            $baseName = trim((string) (\Illuminate\Support\Facades\DB::table('BaseData')->where('Name', '課程')->where('id', $subjectId)->value('Val') ?? ''));
            if ($baseName !== '') {
                return $baseName;
            }
        }

        return '';
    }

    private function resolveCampusIdFromCourse(StudentClass $course): int
    {
        /** @var \Illuminate\Database\Eloquent\Model|null $room */
        $room = $course->getRelationValue('room');
        $fromRoom = (int) ($room ? ($room->getAttribute('campus_id') ?? 0) : 0);
        if ($fromRoom > 0) {
            return $fromRoom;
        }

        /** @var \Illuminate\Database\Eloquent\Model|null $student */
        $student = $course->getRelationValue('student');
        $fromStudent = (int) ($student ? ($student->getAttribute('CampusID') ?? 0) : 0);
        if ($fromStudent > 0) {
            return $fromStudent;
        }

        throw ValidationException::withMessages(['campus_id' => ['Unable to resolve campus']]);
    }

    private function assertCampusAccess(Request $request, int $campusId): void
    {
        $campusIds = $request->attributes->get('auth_campus_ids', []);
        $clean = is_array($campusIds) ? array_map('intval', $campusIds) : [];
        if ($clean === [] || !in_array($campusId, $clean, true) || !TrueFitService::enabledForCampus($campusId)) {
            throw ValidationException::withMessages(['campus_id' => ['Forbidden: campus not accessible']]);
        }
    }
}
