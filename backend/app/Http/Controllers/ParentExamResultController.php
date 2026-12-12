<?php

namespace App\Http\Controllers;

use App\Models\ExamRound;
use App\Models\ExamScore;
use App\Models\Scopes\OperationalTenantScope;
use App\Models\Student;
use App\Services\ExamScoreSelfReportService;
use App\Services\ParentBinding\ParentGuardianAccessService;
use App\Support\StudentGradeOn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 家長端：孩子的段考分數和老師的話. Read only.
 *
 * Scoping follows ParentStudyTaskController: the bearer token is a live ParentSession and the child is that session's student; no
 * student id is read from the request. Rounds: on the child's current campus and only those where the child has a score row (a
 * score row is the proof they sat it, so a round from before a grade promotion still shows). `closed` rounds show every score;
 * `published` ones only the numbers the family filled in itself (#6225), staff numbers and words wait for the close; draft and
 * void never. Newest exam first, all years (the multi-year transcript).
 *
 * Exposed per round: id, title, exam_date, grade (then, not now); per subject the child has a score for: name, max_score,
 * score, is_absent, parent_comment. `notes` (internal), user ids, other students and timestamps never leave here.
 */
class ParentExamResultController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $session = app(ParentGuardianAccessService::class)->liveSession($request->bearerToken());
        if (!$session) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        $student = Student::withoutGlobalScope(OperationalTenantScope::class)->find((int) $session->StudentID);
        if (!$student) {
            return response()->json(['message' => 'Student not found'], 404);
        }

        $own = fn () => ExamScore::query()->select('exam_round_id')->where('student_id', $student->id);
        // ponytail: capped at 60 rounds (about ten years of 段考); page it if a child ever has more.
        $rounds = ExamRound::query()
            ->where('campus_id', (int) $student->CampusID)
            ->where(fn ($q) => $q->where(fn ($c) => $c->where('status', 'closed')->whereIn('id', $own()))
                ->orWhere(fn ($p) => $p->where('status', 'published')
                    ->whereIn('id', $own()->whereIn('source', ExamScoreSelfReportService::REPORTERS))))
            ->orderByDesc('exam_date')->orderByDesc('id')->limit(60)
            ->with('subjects')->get();
        $closed = $rounds->where('status', 'closed')->pluck('id')->all();
        $grades = new StudentGradeOn($student);
        $scores = ExamScore::query()->where('student_id', $student->id)
            ->whereIn('exam_round_id', $rounds->pluck('id')->all() ?: [0])
            ->get()->filter(fn (ExamScore $s) => in_array($s->exam_round_id, $closed) || in_array($s->source, ExamScoreSelfReportService::REPORTERS, true))
            ->keyBy(fn (ExamScore $s) => $s->exam_round_id . ':' . $s->exam_round_subject_id);

        return response()->json(['data' => $rounds->map(fn (ExamRound $r) => [
            'id' => (int) $r->id,
            'title' => (string) $r->title,
            'exam_date' => $r->exam_date?->toDateString(),
            'grade' => $grades->at($r->exam_date?->toDateString(), $r->grade_ids),
            'subjects' => $r->subjects->filter(fn ($sub) => $scores->has($r->id . ':' . $sub->id))->map(function ($sub) use ($r, $scores) {
                $s = $scores->get($r->id . ':' . $sub->id);
                return [
                    'name' => (string) $sub->name,
                    'max_score' => (float) $sub->max_score,
                    'score' => $s->is_absent || $s->score === null ? null : (float) $s->score,
                    'is_absent' => (bool) $s->is_absent,
                    'parent_comment' => $r->status === 'closed' ? $s->parent_comment : null,
                ];
            })->values()->all(),
        ])->values()->all()]);
    }

    /**
     * #6225: rounds the family can fill in (published or closed, own campus, own grade or already scored), with what is
     * stored now. needs_check rows show both numbers so the family can see what is being compared.
     */
    public function reportable(Request $request, ExamScoreSelfReportService $service): JsonResponse
    {
        [$session, $student] = $this->child($request);
        if (!$student) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        $rounds = $service->reportableRounds($student);
        $scores = ExamScore::query()->where('student_id', $student->id)->whereIn('exam_round_id', $rounds->pluck('id')->all() ?: [0])
            ->get()->keyBy(fn (ExamScore $s) => $s->exam_round_id . ':' . $s->exam_round_subject_id);

        return response()->json(['data' => $rounds->map(fn (ExamRound $r) => [
            'id' => (int) $r->id, 'title' => (string) $r->title, 'exam_date' => $r->exam_date?->toDateString(),
            'subjects' => $r->subjects->map(function ($sub) use ($r, $scores) {
                $s = $scores->get($r->id . ':' . $sub->id);
                // Before the round is closed only the family's own number is shown (staff numbers publish on close, like index()).
                $hidden = $s && $r->status !== 'closed' && $s->source === 'teacher';
                $s = $hidden ? null : $s;

                return [
                    'id' => (int) $sub->id, 'name' => (string) $sub->name, 'max_score' => (float) $sub->max_score,
                    'staff_entered' => $hidden, // that a number exists, never which: else a settled family entry looks deleted
                    'score' => $s && !$s->is_absent && $s->score !== null ? (float) $s->score : null,
                    'is_absent' => (bool) ($s?->is_absent), 'source' => $s?->source,
                    'needs_check' => (bool) ($s?->needs_check),
                    'pending_score' => $s && $s->needs_check && !$s->pending_is_absent && $s->pending_score !== null ? (float) $s->pending_score : null,
                    'pending_is_absent' => (bool) ($s?->pending_is_absent), 'pending_source' => $s?->pending_source,
                ];
            })->values()->all(),
        ])->values()->all()]);
    }

    /** #6225: fill in one subject. Same value again = no change; another source's value is never overwritten. */
    public function report(Request $request, ExamRound $examRound, ExamScoreSelfReportService $service): JsonResponse
    {
        [$session, $student] = $this->child($request);
        if (!$student) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        $data = $request->validate([
            'exam_round_subject_id' => ['required', 'integer', 'min:1'],
            'score' => ['nullable', 'numeric', 'min:0'],
            'is_absent' => ['sometimes', 'boolean'],
            'reporter' => ['required', 'in:' . implode(',', ExamScoreSelfReportService::REPORTERS)],
        ]);
        try {
            $result = $service->report($student, (int) $examRound->id, (int) $data['exam_round_subject_id'],
                isset($data['score']) ? (float) $data['score'] : null, (bool) ($data['is_absent'] ?? false),
                $data['reporter'], (int) $session->getKey());
        } catch (\DomainException $e) {
            if ($e->getMessage() === 'pending_check' && $examRound->status !== 'closed' && ExamScore::query()
                ->where('exam_round_id', $examRound->id)->where('student_id', $student->id)
                ->where('exam_round_subject_id', (int) $data['exam_round_subject_id'])->value('source') === 'teacher') {
                // Before release a refused try against a staff number must look like any other try, or values could be probed
                // one by one. Two family numbers are both on their screen already, so that refusal is said plainly (409).
                return response()->json(['status' => 'received', 'message' => '已送出，老師會核對。']);
            }

            return match ($e->getMessage()) {
                'score_range' => response()->json(['message' => '分數超出這一科的範圍'], 422),
                'pending_check' => response()->json(['message' => '這一科有分數正在等老師核對，核對完再修改。'], 409),
                default => response()->json(['message' => 'Not found'], 404),
            };
        }
        $messages = [
            'created' => '已送出，老師會收到通知。', 'corrected' => '已更正。', 'unchanged' => '這個分數已經填過了。',
            'needs_check' => '和已填的分數不同，兩個分數都先保留，請和老師或家人核對。',
        ];

        // Before release the reply must not tell whether a guess matched the staff number (same answer either way).
        if ($examRound->status !== 'closed' && $result['score']->source === 'teacher' && in_array($result['status'], ['unchanged', 'needs_check'], true)) {
            return response()->json(['status' => 'received', 'message' => '已送出，老師會核對。']);
        }

        return response()->json(['status' => $result['status'], 'message' => $messages[$result['status']]]);
    }

    /** @return array{0: ?\App\Models\ParentSession, 1: ?Student} */
    private function child(Request $request): array
    {
        $session = app(ParentGuardianAccessService::class)->liveSession($request->bearerToken());
        if (!$session) {
            return [null, null];
        }

        return [$session, Student::withoutGlobalScope(OperationalTenantScope::class)->find((int) $session->StudentID)];
    }
}
