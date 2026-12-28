<?php

namespace App\Http\Controllers;

use App\Services\AttendanceSubjectGuard;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\PendingSwipe;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Services\ClassSessionMaterializationService;
use App\Services\AttendanceEffectsService;
use App\Services\SessionDeductionService;
use App\Support\AttendanceTransaction;
use App\Support\TeachingCampus;
use App\Services\StudentPresenceBackfillService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PendingSwipeController extends Controller
{
    public function index(Request $request)
    {
        $query = PendingSwipe::query()
            ->leftJoin('Student', 'PendingSwipe.StudentID', '=', 'Student.id')
            ->select([
                'PendingSwipe.*',
                'Student.name as student_name',
            ]);

        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
        if (!empty($campusIds)) {
            $query->whereIn('PendingSwipe.CampusID', $campusIds);
        }

        if ($request->filled('campus_id')) {
            $query->where('PendingSwipe.CampusID', $request->input('campus_id'));
        }

        $rows = $query->orderBy('PendingSwipe.id', 'desc')->paginate(50);

        return response()->json($rows);
    }

    public function recentUnknownRfids(Request $request)
    {
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
        $threshold = Carbon::now()->subMinutes(10);

        $query = PendingSwipe::query()
            ->whereNull('StudentID')
            ->where('created_at', '>=', $threshold)
            ->orderBy('created_at', 'desc')
            ->select(['id', 'RFID', 'CampusID', 'created_at']);

        if (!empty($campusIds)) {
            $query->whereIn('CampusID', $campusIds);
        }

        $row = $query->first();

        return response()->json($row);
    }

    public function match(Request $request, PendingSwipe $pendingSwipe)
    {
        if ($response = $this->authorizeSwipeCampus($pendingSwipe)) {
            return $response;
        }

        $data = $request->validate([
            'StudentClassID' => 'required|integer',
            'ClassSessionID' => 'nullable|integer',
        ]);

        if (!$pendingSwipe->StudentID) {
            return response()->json(['message' => 'Student not found for this swipe'], 422);
        }

        $source = $pendingSwipe;
        return AttendanceTransaction::request(function () use ($source, $data) {
            // Locking reads first, before any plain read fixes this transaction's REPEATABLE READ snapshot
            // (#4454): the swipe row stops a double submit; the course row, then its shared package row (the
            // locks the ledger writers take, in their order) serialize two swipes matched to one lesson or to
            // one group-package slot, so the sign-in, ledger and slot reads below see the other match once it
            // commits. Keep these statements first.
            $pendingSwipe = PendingSwipe::query()->whereKey($source->getKey())->lockForUpdate()->first();
            if (!$pendingSwipe) {
                return response()->json(['message' => 'Swipe already matched'], 409);
            }
            $identity = ['StudentID', 'CampusID', 'SwipeAt', 'RFID'];
            if ($pendingSwipe->only($identity) !== $source->only($identity)) {
                return response()->json(['message' => '待配對的刷卡紀錄已變更，請重新整理。'], 409);
            }
            $packageId = (int) StudentClass::query()->whereKey((int) $data['StudentClassID'])->lockForUpdate()->value('PackageID');
            if ($packageId > 0) {
                CoursePackage::query()->whereKey($packageId)->lockForUpdate()->first();
            }
            if ($refusal = $this->authorizeSwipeCampus($pendingSwipe)) return $refusal;
            $authUser = request()->attributes->get('auth_user');
            $studentClass = StudentClass::findOrFail($data['StudentClassID']);
            if ((int) $studentClass->StudentID !== (int) $pendingSwipe->StudentID) {
                return response()->json(['message' => 'Class does not match student'], 422);
            }
            $pendingCampusId = (int) ($pendingSwipe->CampusID ?? 0);
            if ($pendingCampusId > 0) {
                $studentCampusId = (int) (DB::table('Student')->where('id', (int) $pendingSwipe->StudentID)->value('CampusID') ?? 0);
                if (TeachingCampus::effectiveCampusId($studentClass, $studentCampusId) !== $pendingCampusId) {
                    return response()->json(['message' => 'Class is not taught at this campus'], 403);
                }
            }

            $swipeAt = Carbon::parse($pendingSwipe->SwipeAt);
            $session = null;
            $createdFromSwipe = false;
            // Founder 2026-12-03: a used-up shared lesson plan takes no new lesson. Before any write; the package lock is held.
            $knownSessionId = !empty($data['ClassSessionID']) ? (int) $data['ClassSessionID']
                : $this->pickClosestSession(ClassSession::where('StudentClassID', $studentClass->ID)->whereDate('SessionDate', $swipeAt->toDateString())->get(), $swipeAt)?->id;
            // A lesson made up from the swipe itself is never debited, so only an existing lesson is checked.
            if ($knownSessionId && ($refusal = app(\App\Services\SharedPackagePlanningService::class)->lessonRefusal($studentClass, (int) $knownSessionId))) {
                return response()->json(AttendanceSubjectGuard::response($refusal), 422);
            }

            if (!empty($data['ClassSessionID'])) {
                $session = ClassSession::findOrFail($data['ClassSessionID']);
                if ((int) $session->StudentClassID !== (int) $studentClass->ID) {
                    return response()->json(['message' => 'Session does not match class'], 422);
                }
            } else {
                $sessions = ClassSession::where('StudentClassID', $studentClass->ID)
                    ->whereDate('SessionDate', $swipeAt->toDateString())
                    ->get();
                $session = $this->pickClosestSession($sessions, $swipeAt);

                if (!$session) {
                    $session = $this->createSessionFromSwipe($studentClass, $swipeAt);
                    $createdFromSwipe = true;
                }
            }

            $existing = StudentSignIn::where('ClassSessionID', $session->id)->first();
            if ($existing) {
                return response()->json(['message' => 'Attendance already recorded'], 409);
            }

            $status = $this->resolveSwipeStatus($session, $swipeAt);

            $signIn = StudentSignIn::create([
                'StudentClassID' => $studentClass->ID,
                'StudentID' => $pendingSwipe->StudentID,
                'TeacherID' => $studentClass->TeacherID,
                'RecordedByUserID' => !empty($authUser?->id) ? (int) $authUser->id : null,
                'GradeID' => $studentClass->GradeID,
                'SubjectID' => $studentClass->SubjectID,
                'Get1byID' => $studentClass->by1,
                'Hours' => null,
                'Memo' => 'manual-match',
                'SignInDT' => $swipeAt,
                'SignOutDT' => null,
                'MDT' => now(),
                'ClassSessionID' => $session->id,
                'Status' => $status,
            ]);

            AttendanceEffectsService::applySessionStatus($session, $status === 'late' ? 'late' : 'present');

            // #4455 class D: a matched swipe is attendance, so it debits through the same entry point as
            // calendar attendance and the RFID swipe (course ledger, then the package ledger), net-idempotent.
            // Only a lesson that is now attended/late debits, as in calendar attendance; a `completed` or
            // other lesson keeps today's behaviour (whether `completed` debits is a pending billing decision).
            // Only a real lesson debits: one passed in or found on that date for this course. A session
            // createSessionFromSwipe() just made up is not a lesson (RFC_RFID_CAMPUS_PRESENCE_V1 §0: an
            // unmatched swipe is self-study, no deduction).
            if (!$createdFromSwipe && in_array(strtolower((string) $session->Status), ['attended', 'late'], true)) {
                SessionDeductionService::deductOnAttendance($studentClass, $signIn);
                $campusId = (int) ($pendingSwipe->CampusID
                    ?? Student::query()->whereKey((int) $pendingSwipe->StudentID)->value('CampusID') ?? 0);
                StudentPresenceBackfillService::alertIfNotDeducted($signIn, $campusId);
            }

            $pendingSwipe->delete();

            return response()->json($signIn, 201);
        });
    }

    public function assignStudent(Request $request, PendingSwipe $pendingSwipe)
    {
        if ($response = $this->authorizeSwipeCampus($pendingSwipe)) {
            return $response;
        }

        $data = $request->validate([
            'StudentID' => 'required|integer',
        ]);

        if ($pendingSwipe->StudentID) {
            return response()->json(['message' => 'Swipe already linked'], 409);
        }

        $student = Student::findOrFail($data['StudentID']);
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
        if (!empty($campusIds) && !in_array((int) $student->CampusID, $campusIds, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        if (!empty($student->RFID) && $student->RFID !== $pendingSwipe->RFID) {
            return response()->json(['message' => 'Student already bound to different RFID'], 409);
        }

        $existing = Student::where('RFID', $pendingSwipe->RFID)
            ->where('id', '!=', $student->id)
            ->first();
        if ($existing) {
            return response()->json(['message' => 'RFID already bound'], 409);
        }

        $student->RFID = $pendingSwipe->RFID;
        $student->MDT = now();
        $student->save();

        $pendingSwipe->StudentID = $student->id;
        $pendingSwipe->save();

        return response()->json([
            'pending_swipe' => $pendingSwipe,
            'student' => $student,
        ]);
    }

    public function destroy(PendingSwipe $pendingSwipe)
    {
        if ($response = $this->authorizeSwipeCampus($pendingSwipe)) {
            return $response;
        }
        $pendingSwipe->delete();

        return response()->json(['status' => 'deleted']);
    }

    private function authorizeSwipeCampus(PendingSwipe $pendingSwipe)
    {
        $role = request()->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : request()->attributes->get('auth_campus_ids', []);
        if (empty($campusIds)) {
            return null;
        }

        // A swipe without a campus falls back to its student's campus; with neither it is not listed to directors either.
        $campusId = $pendingSwipe->CampusID !== null
            ? (int) $pendingSwipe->CampusID
            : (int) (Student::query()->whereKey((int) ($pendingSwipe->StudentID ?? 0))->value('CampusID') ?? 0);
        if (!in_array($campusId, array_map('intval', (array) $campusIds), true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return null;
    }

    private function pickClosestSession($sessions, Carbon $swipeAt): ?ClassSession
    {
        $closest = null;
        $closestDiff = null;

        foreach ($sessions as $session) {
            $startTime = Carbon::parse($session->SessionDate . ' ' . $session->StartTime);
            $diff = (int) $startTime->diffInMinutes($swipeAt, true);
            if ($closestDiff === null || $diff < $closestDiff) {
                $closest = $session;
                $closestDiff = $diff;
            }
        }

        return $closest;
    }

    private function createSessionFromSwipe(StudentClass $studentClass, Carbon $swipeAt): ClassSession
    {
        $duration = 120;
        $start = $swipeAt->copy();
        $end = $start->copy()->addMinutes($duration);

        return app(ClassSessionMaterializationService::class)->upsertSlot([
            'StudentClassID' => $studentClass->ID,
            'SessionDate' => $start->toDateString(),
            'StartTime' => $start->format('H:i:s'),
            'EndTime' => $end->format('H:i:s'),
            'Status' => 'scheduled',
            'Note' => 'manual-match',
        ])['session'];
    }

    private function resolveSwipeStatus(ClassSession $classSession, Carbon $swipeAt): string
    {
        $startTime = Carbon::parse($classSession->SessionDate . ' ' . $classSession->StartTime);
        $graceMinutes = 15;

        return $swipeAt->greaterThan($startTime->copy()->addMinutes($graceMinutes)) ? 'late' : 'present';
    }
}
