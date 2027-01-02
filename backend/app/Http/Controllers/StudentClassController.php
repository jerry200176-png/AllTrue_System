<?php

namespace App\Http\Controllers;

use App\Services\Scheduling\StudentScheduleLock;
use App\Services\AttendanceSubjectGuard;
use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\LearningRecord;
use App\Models\Payment;
use App\Models\PaymentReport;
use App\Models\Schedule;
use App\Models\ScheduleAuditLog;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Models\SessionDeductionLedger;
use App\Models\UserCampus;
use App\Models\CoursePackage;
use App\Support\ContractPeriod;
use App\Support\DeadlockRetry;
use App\Support\LearningRecordMutableOwnership;
use App\Support\SessionStatus;
use App\Support\TeachingCampus;
use App\Support\Utf8mb3SearchSanitizer;
use App\Services\Billing\InvoiceIssuer;
use App\Services\Billing\BillingCorrection;
use App\Services\Billing\ContractMoneyState;
use App\Services\AdmissionEnrollment;
use App\Services\Billing\ContractRenewal;
use App\Services\BillingModeConversionArchiveService;
use App\Services\BillingPayableResolver;
use App\Services\ClassSessionMaterializationService;
use App\Services\ContractScheduleMatcher;
use App\Services\Scheduling\BillingContractLockGuard;
use App\Services\Scheduling\ClassSessionDeleteGuard;
use App\Services\Scheduling\ContractScheduleQuota;
use App\Services\Scheduling\ContractSessionSchedule;
use App\Services\Scheduling\FixedWeekdayHistory;
use App\Services\Scheduling\TeachingCampusScheduleService;
use App\Services\OccurrenceAssignmentService;
use App\Services\SubstituteScheduleService;
use App\Services\Scheduling\ClassSessionContractReassigner;
use App\Services\Scheduling\ContractTeacherChangeCascade;
use App\Services\Scheduling\DeductionBasis;
use App\Services\Scheduling\LessonEntitlementCoverageCalculator;
use App\Services\Scheduling\{CancelledLessonCapacity, LessonNotHeld, ReleasedClassSession};
use App\Services\FrontendSubjectIdResolver;
use App\Services\InvoiceAmountReconciliationService;
use App\Services\LearningRecordResurrectionPolicy;
use App\Services\ApprovalSessionSyncService;
use App\Services\SessionDeductionService;
use App\Services\StudentClassActivity;
use App\Services\StudentClassPricingService;
use App\Services\SessionContractRecoveryService;
use App\Exceptions\SessionContractRecoveryException;
use App\Services\ScheduleGuardService;
use App\Services\ManualSessionBookingService;
use App\Services\SharedPackagePlanningService;
use App\Services\SessionProjectionReadService;
use App\Services\TeacherScopeService;
use App\Services\CourseEditabilityService;
use App\Services\CourseLeaveCascadeService;
use App\Services\TransactionDiscountCalculator;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class StudentClassController extends Controller
{
    public function __construct(
        private ScheduleGuardService $scheduleGuardService,
        private InvoiceAmountReconciliationService $invoiceAmounts,
        private BillingModeConversionArchiveService $billingModeConversionArchive,
        private ContractSessionSchedule $contractSchedule
    )
    {
    }

    public function index(Request $request)
    {
        $query = StudentClass::query()->with(['student', 'room.campus', 'pricingAmendments']); // pricingAmendments: one query per page for current_unit_price; unset before the response
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);

        if ($role === 'teacher') {
            $teacherId = (int) $request->attributes->get('auth_teacher_id');
            if ($teacherId <= 0) {
                return response()->json(['message' => 'Teacher not linked'], 403);
            }
            $this->applyTeacherOrSubstituteStudentClassScope($query, $teacherId);
            // Teachers see their courses + 單堂代課（schedules）之契約，不限分校 — auth_teacher_id 已範圍化
        } else {
            // #5776 Phase 5: only calendar-window loads (`start` + `end`) filter by teaching_campus_id so
            // CourseManagement (`branch_id` + `page_by=student`) keeps showing billing-campus contracts.
            $isCalendarBranchRequest = $request->filled('branch_id') && $request->filled('start') && $request->filled('end');

            if (!empty($campusIds)) {
                if ($isCalendarBranchRequest) {
                    $query->where(function ($scope) use ($campusIds) {
                        $scope->whereIn('teaching_campus_id', $campusIds)
                            ->orWhereHas('student', fn ($sub) => $sub->whereIn('CampusID', $campusIds));
                    });
                } else {
                    $query->whereHas('student', function ($sub) use ($campusIds) {
                        $sub->whereIn('CampusID', $campusIds);
                    });
                }
            }

            if ($request->filled('campus_id')) {
                $query->whereHas('student', function ($sub) use ($request) {
                    $sub->where('CampusID', $request->input('campus_id'));
                });
            }

            if ($request->filled('branch_id')) {
                $branchId = (int) $request->input('branch_id');
                if ($isCalendarBranchRequest) {
                    $query->where(function ($q) use ($branchId) {
                        $q->where('teaching_campus_id', $branchId)
                            ->orWhere(function ($own) use ($branchId) {
                                $own->whereNull('teaching_campus_id')->whereRaw(StudentClass::listCampusSubquery() . ' = ?', [$branchId]);
                            });
                    });
                } else {
                    // 有教室：依教室所屬校區判斷；無教室或同一地點的另一校教室：依學生 CampusID（#5855）
                    $query->whereRaw(StudentClass::listCampusSubquery() . ' = ?', [$branchId]);
                }
            }
        }

        if ($request->filled('student_id')) {
            $query->where('StudentID', $request->input('student_id'));
        }

        // A course link selects one record inside the same existing role/campus/student scope.
        $request->validate(['course_id' => ['sometimes', 'integer', 'min:1']]);
        if ($request->filled('course_id')) {
            $query->whereKey((int) $request->input('course_id'));
        }

        // 老師端常帶 teacher_id=自己（智慧排課）；範圍已由 applyTeacherOrSubstituteStudentClassScope 處理。
        // 若再 where TeacherID=自己，會把「僅單堂代課」之 StudentClass（正班為他人）整批排除。
        if ($request->filled('teacher_id') && $role !== 'teacher') {
            $query->where('TeacherID', $request->input('teacher_id'));
        }

        if ($request->filled('teacher_name')) {
            $teacherTerm = Utf8mb3SearchSanitizer::forLike((string) $request->input('teacher_name'));
            if ($teacherTerm !== '') {
                $pattern = '%' . $teacherTerm . '%';
                // TeacherID = User.id in this system. Avoid LoginName to prevent
                // false positives from admin/director emails.
                $matchedIds = DB::table('User')
                    ->whereIn('type', ['T', 'U'])
                    ->where('Name', 'like', $pattern)
                    ->pluck('id');
                $matchedIds = $matchedIds->unique()->values()->all();
                if (empty($matchedIds)) {
                    $query->whereRaw('1 = 0');
                } else {
                    $query->whereIn('TeacherID', $matchedIds);
                }
            }
        }

        $request->validate(['schedule_mode' => 'sometimes|in:date,count']);
        if ($request->filled('schedule_mode')) {
            $query->where('ScheduleMode', $request->input('schedule_mode'));
        }

        $request->validate(['class_type' => 'sometimes|nullable|in:one_on_one,one_on_two,one_on_three,tutoring,trial']);
        if ($request->filled('class_type')) {
            $query->where('ClassType', (string) $request->input('class_type'));
        }

        if ($request->filled('status')) {
            $statusVal = $request->input('status');
            if ($statusVal === 'inactive') {
                $query->where('Stop', 1);
            } elseif ($statusVal === 'active') {
                $query->where(function ($q) {
                    $q->where('Stop', 0)->orWhereNull('Stop');
                });
            }
        }

        if ($request->filled('name')) {
            $nameTerm = Utf8mb3SearchSanitizer::forLike((string) $request->input('name'));
            $courseNumber = StudentClass::idFromSearch((string) $request->input('name'));
            if ($nameTerm === '') {
                // utf8mb3 Student.name cannot match 4-byte-only terms (emoji).
                $query->whereRaw('1 = 0');
            } else {
                // One group, so the campus and role scoping around it still applies to a course-number match.
                $query->where(function ($match) use ($nameTerm, $courseNumber) {
                    $match->whereHas('student', function ($sub) use ($nameTerm) {
                        $sub->where('name', 'like', '%' . $nameTerm . '%');
                    });
                    if ($courseNumber !== null) {
                        $match->orWhere(fn ($byNumber) => $byNumber->whereKey($courseNumber));
                    }
                });
            }
        }

        // TD-062 P4-b (#740): optional calendar window — align with schedules/class-sessions start/end.
        // Omitted params preserve legacy full-branch fetch (StudentsList, CourseManagement, etc.).
        if ($request->filled('start') && $request->filled('end')) {
            $this->applyCalendarWindowFilter($query, $request->input('start'), $request->input('end'));
        }

        $perPage = min((int) $request->input('per_page', 20), 1000);
        $studentPage = null;
        if ($request->input('page_by') === 'student') {
            // Page after applying every existing search and access filter. A student's
            // contracts belong to the same card even when their IDs are far apart.
            $classes = (clone $query)->toBase()->select('StudentID')->groupBy('StudentID')
                ->orderByRaw('MAX(ID) DESC')->paginate(max(1, min($perPage, 50)))->withQueryString();
            $studentPage = ['page_by' => 'student', 'from' => $classes->firstItem(), 'to' => $classes->lastItem()];
            $ids = $classes->getCollection()->pluck('StudentID');
            $classes->setCollection($query->whereIn('StudentID', $ids)->orderByDesc('ID')->get());
        } else {
            $classes = $query->orderBy('ID', 'desc')->paginate($perPage);
        }

        $courseNames = DB::table('BaseData')
            ->where('Name', '課程')
            ->pluck('Val', 'id')
            ->toArray();
        $subjectNames = DB::table('Subject')
            ->pluck('Subject_Name', 'id')
            ->toArray();
        $teacherNames = DB::table('User')
            ->whereIn('type', ['T', 'U'])
            ->pluck('Name', 'id')
            ->toArray();
        $userStatuses = DB::table('User')
            ->whereIn('type', ['T', 'U'])
            ->pluck('status', 'id')
            ->toArray();
        $classIds = $classes->getCollection()->pluck('ID')->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->values()->all();
        // Keep the list response honest when a cancelled session left behind a
        // sign-in/ledger artifact. Choosing one evidence source silently creates
        // the "已上 6 / 剩 1" contradiction directors see.
        $usageDiagnosticsByClass = SessionDeductionService::batchExpectedUsedSessionDiagnostics($classIds);
        $observedUsedByClass = array_map(
            static fn (array $diagnostic): int => (int) $diagnostic['observed_used'],
            $usageDiagnosticsByClass
        );
        $pricingToday = app(StudentClassPricingService::class);
        $todayTaipei = now('Asia/Taipei')->toDateString();
        $paidAtMap = ContractMoneyState::lastPaidAtByStudentClassIds($classIds);
        // A contract with any Payment row never falls back to the legacy PayDate: a fully reversed receipt has no date (#4150).
        $paymentHistoryMap = app(\App\Services\BillingPayableResolver::class)->studentClassIdsWithPaymentHistory($classIds);
        $invoiceAggMap = ContractMoneyState::invoiceAggregateByStudentClassIds($classIds);
        $monthlyPayments = app(\App\Services\MonthlyPeriodPaymentService::class)->batch(collect($classes->items()));
        // F7 S3b: one resolver batch per page is the payment_status authority (B7).
        $courseStatuses = app(\App\Services\BillingPayableResolver::class)
            ->courseStatusesByStudentClassIds($classIds, $classes->items());
        // Match AR's invoice eligibility gate, including the paid-package hold.
        $arCandidates = in_array($role, ['director', 'super_admin'], true)
            ? Invoice::query()->whereIn('StudentClassID', $classIds)->whereRaw(Invoice::mayOweSql())
                ->distinct()->pluck('StudentClassID')->flip()->all()
            : [];
        // #4114 (Founder Q3): contracts with a standing receipt; a `paid` without one is the legacy flag alone (需核對).
        // Package expansion stays inside the caller's campuses (teachers / super admin: the owner-student rule alone).
        $paymentEvidence = app(\App\Services\BillingPayableResolver::class)->validPaymentEvidence(
            $classIds, [], $role === 'teacher' || empty($campusIds) ? null : array_map('intval', (array) $campusIds)
        )['classes'];
        $pendingReportByClassId = !empty($classIds)
            ? PaymentReport::query()
                ->whereIn('StudentClassID', $classIds)
                ->where('status', 'pending')
                ->orderByDesc('id')
                ->get(['id', 'StudentClassID'])
                ->unique('StudentClassID')
                ->mapWithKeys(fn (PaymentReport $report): array => [
                    (int) $report->getAttribute('StudentClassID') => (int) $report->getKey(),
                ])
                ->all()
            : [];
        // Keep the course-management card useful without making the page open a
        // second billing screen: expose the latest non-rejected payment report as
        // a read-only summary. Account last-five follows the existing invoices
        // endpoint privacy rule and is hidden from teachers.
        $latestPaymentSummaryByClassId = [];
        if (!empty($classIds)) {
            $latestReportIds = DB::table('payment_reports')
                ->whereIn('StudentClassID', $classIds)
                ->whereIn('status', ['pending', 'confirmed'])
                ->whereNull('voided_at')
                ->select('StudentClassID', DB::raw('MAX(id) as latest_id'))
                ->groupBy('StudentClassID')
                ->pluck('latest_id');
            $latestPaymentReports = DB::table('payment_reports')
                ->whereIn('id', $latestReportIds)
                ->get([
                    'id',
                    'StudentClassID',
                    'status',
                    'payment_date',
                    'reported_amount',
                    'account_last5',
                    'note',
                ]);

            foreach ($latestPaymentReports as $report) {
                $classId = (int) $report->StudentClassID;
                if (isset($latestPaymentSummaryByClassId[$classId])) {
                    continue;
                }

                $latestPaymentSummaryByClassId[$classId] = [
                    'report_id' => (int) $report->id,
                    'status' => (string) $report->status,
                    'payment_date' => $report->payment_date ? substr((string) $report->payment_date, 0, 10) : null,
                    'amount' => $report->reported_amount !== null ? (float) $report->reported_amount : null,
                    'account_last5' => $role === 'teacher' ? null : ($report->account_last5 ?: null),
                    'note' => trim((string) ($report->note ?? '')),
                ];
            }
        }

        $packageIds = $classes->getCollection()
            ->pluck('PackageID')->filter(fn ($id) => $id > 0)->unique()->values()->all();
        $packageMap = !empty($packageIds)
            ? CoursePackage::whereIn('id', $packageIds)->get()->keyBy('id')
            : collect();
        $packagePlanningMap = app(SharedPackagePlanningService::class)->summarizeMany($packageMap->values());

        // Upcoming scheduled sessions only (for schedule_drift vs contract). Do not
        // merge completed/attended history — one-off substitute weekdays would false-positive.
        // Sessions with IsContractException=1 are legitimate add-on / makeup sessions and are
        // excluded from drift detection (tracked separately as contract_exception_count).
        $sessionSlotsByClassId = [];
        $contractExceptionCountByClassId = [];
        if (!empty($classIds)) {
            $today = Carbon::today()->toDateString();
            $hasExceptionCol = Schema::hasColumn('ClassSession', 'IsContractException');
            $selectCols = ['StudentClassID', 'SessionDate', 'StartTime', 'EndTime'];
            if ($hasExceptionCol) {
                $selectCols[] = 'IsContractException';
            }
            $futureSessions = ClassSession::whereIn('StudentClassID', $classIds)
                ->where('Status', 'scheduled')
                ->whereDate('SessionDate', '>=', $today)
                ->select($selectCols)
                ->get();

            foreach ($futureSessions as $cs) {
                $cid = (int) $cs->StudentClassID;

                if ($hasExceptionCol && !empty($cs->IsContractException)) {
                    $contractExceptionCountByClassId[$cid] = ($contractExceptionCountByClassId[$cid] ?? 0) + 1;
                    continue;
                }

                $date = $cs->SessionDate ? Carbon::parse($cs->SessionDate)->toDateString() : null;
                if (!$date) {
                    continue;
                }
                $isoDow = (int) Carbon::parse($date)->dayOfWeekIso;
                $start = substr((string) ($cs->StartTime ?? ''), 0, 5);
                if ($start === '') {
                    continue;
                }
                $endRaw = (string) ($cs->EndTime ?? '');
                $durMin = 0;
                if ($endRaw) {
                    $startM = ((int) substr($start, 0, 2)) * 60 + (int) substr($start, 3, 2);
                    $endM = ((int) substr($endRaw, 0, 2)) * 60 + (int) substr($endRaw, 3, 2);
                    $durMin = max(0, $endM - $startM);
                }
                $key = $isoDow . '|' . $start;
                if (!isset($sessionSlotsByClassId[$cid][$key])) {
                    $sessionSlotsByClassId[$cid][$key] = [
                        'day' => $isoDow,
                        'start_time' => $start,
                        'duration_minutes' => $durMin > 0 ? $durMin : null,
                        'duration_hours' => $durMin > 0 ? round($durMin / 60, 1) : null,
                    ];
                }
            }
        }

        $classes->getCollection()->transform(function ($class) use ($pricingToday, $todayTaipei, $monthlyPayments, $courseNames, $subjectNames, $teacherNames, $userStatuses, $observedUsedByClass, $usageDiagnosticsByClass, $sessionSlotsByClassId, $contractExceptionCountByClassId, $paidAtMap, $paymentHistoryMap, $invoiceAggMap, $pendingReportByClassId, $latestPaymentSummaryByClassId, $packageMap, $packagePlanningMap, $role, $campusIds, $courseStatuses, $paymentEvidence, $arCandidates) {
            $class->setAttribute('subject_name', $courseNames[$class->SubjectID]
                ?? $subjectNames[$class->SubjectID]
                ?? null);
            $class->setAttribute('teacher_name', $teacherNames[$class->TeacherID]
                ?? null);
            $class->setAttribute('teacher_status', strtolower((string) ($userStatuses[$class->TeacherID] ?? 'active')));

            // Map backend PascalCase to frontend snake_case
            $class->setAttribute('id', (int) $class->ID);
            $class->setAttribute('student_id', (int) $class->StudentID);
            $class->setAttribute('teacher_id', (int) $class->TeacherID);
            $class->setAttribute('student_name', $class->student->name ?? null);

            $class->setAttribute('branch_id', $class->room?->campus_id ?? null);
            $class->setAttribute('branch_name', $class->room?->campus?->name ?? null);
            $class->setAttribute('room_name', $class->room?->name ?? null);
            $class->settlement_day = $class->settlement_day !== null ? (int) $class->settlement_day : null;
            $class->monthly_sessions = $class->monthly_sessions !== null ? (int) $class->monthly_sessions : null;
            $class->setAttribute('memo', $class->Memo ?? null);
            if (!in_array($role, ['director', 'admin', 'super_admin'], true)) {
                $class->makeHidden(['pricing_snapshot']);
            } else {
                $class->makeVisible(['pricing_snapshot']);
            }

            $reverseSubjectMap = [
                '國文' => 'Chinese',
                '英文' => 'English',
                '數學' => 'Math',
                '自然' => 'Science',
                '社會' => 'Social',
                '國語' => 'Chinese',
                '物理' => 'Physics',
                '化學' => 'Chemistry',
                '理化' => 'Science',
                '生物' => 'Biology',
                '地科' => 'Science',
                // Subject table may already store English keys.
                'Chinese' => 'Chinese',
                'English' => 'English',
                'Math' => 'Math',
                'Physics' => 'Physics',
                'Chemistry' => 'Chemistry',
                'Science' => 'Science',
                'Biology' => 'Biology',
                'Social' => 'Social',
            ];
            $subjectNameKey = trim((string) ($class->subject_name ?? ''));
            $class->setAttribute('subject', $reverseSubjectMap[$subjectNameKey] ?? 'Math');
            $class->setAttribute('class_type', $class->ClassType ?? 'one_on_one');
            $isTutoringCourse = $class->getAttribute('class_type') === 'tutoring';
            $class->setAttribute('rate_per_30min', $class->Rate ?? 0);
            // #4991 step 4a: the price in force today, from the resolver every bill is priced with (pricing amendments
            // included), so the course lists show the same unit price as the bill and the slip. Display only.
            $priceToday = $pricingToday->forDate($class, $todayTaipei);
            $class->unsetRelation('pricingAmendments'); // loaded only to price the row: the amendment rows never go into the response
            $class->setAttribute('current_unit_price', $priceToday['rate']);
            $class->setAttribute('current_unit_price_unit', $priceToday['rate_unit']);
            $class->setAttribute('current_unit_price_source', $priceToday['source']);
            $class->setAttribute('total_hours', (int) ($class->TotalHours ?? 0));
            $class->setAttribute('duration_hours', $class->SessionDuration ? round($class->SessionDuration / 60, 1) : 2);
            // 固定排課多日（如 一四）：從 week + week1..week6 彙總成 days_of_week（寫入時第一日在 week，其餘在 week1..week6）
            $weekFields = ['week', 'week1', 'week2', 'week3', 'week4', 'week5', 'week6'];
            $daysOfWeek = [];
            foreach ($weekFields as $wf) {
                $d = (int) ($class->{$wf} ?? 0);
                if ($d >= 1 && $d <= 7 && !in_array($d, $daysOfWeek, true)) {
                    $daysOfWeek[] = $d;
                }
            }
            sort($daysOfWeek);
            if (empty($daysOfWeek) && (int) $class->week >= 1 && (int) $class->week <= 7) {
                $daysOfWeek = [(int) $class->week];
            }
            $class->setAttribute('days_of_week', $daysOfWeek);
            $class->setAttribute('day_of_week', (int) ($daysOfWeek[0] ?? $class->week ?? 0));
            $dayTimeSlots = [];
            $timeFields = ['time', 'time1', 'time2', 'time3', 'time4', 'time5', 'time6'];
            $durationFields = [null, 'duration1', 'duration2', 'duration3', 'duration4', 'duration5', 'duration6'];
            $globalDurHours = $class->getAttribute('duration_hours');
            foreach ($weekFields as $index => $wf) {
                $day = (int) ($class->{$wf} ?? 0);
                if ($day < 1 || $day > 7) {
                    continue;
                }
                $timeField = $timeFields[$index] ?? 'time';
                $rawTime = (string) ($class->{$timeField} ?? $class->time ?? '');
                $start = $rawTime ? substr($rawTime, 0, 5) : '';
                if ($start === '') {
                    continue;
                }
                $durField = $durationFields[$index] ?? null;
                $perDayMin = $durField ? (int) ($class->{$durField} ?? 0) : 0;
                $dayTimeSlots[] = [
                    'day' => $day,
                    'start_time' => $start,
                    'duration_minutes' => $perDayMin > 0 ? $perDayMin : ((int) $class->SessionDuration ?: null),
                    'duration_hours' => $perDayMin > 0 ? round($perDayMin / 60, 1) : $globalDurHours,
                ];
            }
            $class->setAttribute('day_time_slots', $this->dedupeIdenticalConsecutiveDayTimeSlots($dayTimeSlots));

            // 課程主檔 week*/time* 為「已儲存的固定排課契約」。未來堂次若仍含已移除的星期（舊資料），
            // 不可讓其覆寫顯示成多出一個時段（例：只存週六卻因未刪除的週日預排而顯示週日）。
            $contractWeekdays = [];
            foreach ($class->getAttribute('day_time_slots') as $slot) {
                $d = (int) ($slot['day'] ?? 0);
                if ($d >= 1 && $d <= 7) {
                    $contractWeekdays[$d] = true;
                }
            }

            // Detect drift between contract and future scheduled sessions (read-only, never overwrite contract)
            $csSlots = $sessionSlotsByClassId[(int) $class->ID] ?? [];
            $class->setAttribute('schedule_drift', false);
            if (!empty($csSlots) && !empty($class->getAttribute('day_time_slots'))) {
                $contractKeys = [];
                foreach ($class->getAttribute('day_time_slots') as $cs) {
                    $d = (int) ($cs['day'] ?? 0);
                    $t = (string) ($cs['start_time'] ?? '');
                    $dur = round((float) ($cs['duration_hours'] ?? $globalDurHours), 1);
                    if ($d >= 1 && $d <= 7 && $t !== '') {
                        $contractKeys[$d . '|' . $t . '|' . $dur] = true;
                    }
                }
                foreach ($csSlots as $ss) {
                    $d = (int) $ss['day'];
                    $t = (string) $ss['start_time'];
                    $dur = round((float) ($ss['duration_hours'] ?? $globalDurHours), 1);
                    $key = $d . '|' . $t . '|' . $dur;
                    if (!isset($contractKeys[$key])) {
                        $class->setAttribute('schedule_drift', true);
                        break;
                    }
                }
            }

            $class->setAttribute('contract_exception_count', (int) ($contractExceptionCountByClassId[(int) $class->ID] ?? 0));

            // days_of_week 以實際有時間的時段為準（避免 week1=6 但 time1=null 造成前端顯示多餘星期）
            if (!empty($class->getAttribute('day_time_slots'))) {
                $daysFromSlots = array_values(array_unique(array_column($class->getAttribute('day_time_slots'), 'day')));
                sort($daysFromSlots);
                $class->setAttribute('days_of_week', $daysFromSlots);
                $class->setAttribute('day_of_week', (int) ($daysFromSlots[0] ?? $class->day_of_week ?? 0));
            }
            $class->rate_unit = $class->rate_unit ?? 'session';

            // Build the 'weeks' array for frontend (week-of-month: 第1週..第5週)
            $weeks = [];
            for ($i = 1; $i <= 5; $i++) {
                $weeks[] = $i;
            }
            $class->setAttribute('weeks', $weeks);

            $class->setAttribute('start_time', !empty($class->getAttribute('day_time_slots'))
                ? (string) ($class->getAttribute('day_time_slots')[0]['start_time'] ?? '')
                : ($class->time ? substr($class->time, 0, 5) : ''));
            $durationSecs = (int) round($class->getAttribute('duration_hours') * 3600);
            $class->setAttribute('end_time', $class->getAttribute('start_time') ? date('H:i', strtotime($class->getAttribute('start_time')) + $durationSecs) : null);
            $class->setAttribute('payment_type', ($class->ScheduleMode ?? 'count') === 'count' ? 'session' : 'monthly');
            $class->setAttribute('sessions_purchased', (int) ($class->SessionCount ?? 0));
            $storedCharge = (int) ($class->Charge ?? 0);
            $effectiveCharge = $storedCharge;
            if (
                $effectiveCharge <= 0
                && $class->getAttribute('payment_type') === 'session'
                && !$isTutoringCourse
                && !$class->isPartOfPackage()
                && (float) ($class->Rate ?? 0) > 0
                && $class->getAttribute('sessions_purchased') > 0
            ) {
                $effectiveCharge = $this->calculateCourseChargeFromRate(
                    (float) ($class->Rate ?? 0),
                    (string) ($class->rate_unit ?? 'session'),
                    $class->getAttribute('sessions_purchased'),
                    (int) ($class->TotalHours ?? 0)
                );
            }
            $class->setAttribute('charge', $effectiveCharge);
            $class->setAttribute('effective_charge', $effectiveCharge);
            $class->setAttribute('charge_is_fallback', $storedCharge <= 0 && $effectiveCharge > 0);
            $storedUsedSessions = (int) ($class->UsedSessions ?? 0);
            $storedRemainingSessions = (int) ($class->RemainingSessions ?? 0);
            $observedUsedSessions = (int) ($observedUsedByClass[$class->ID] ?? 0);
            $usageDiagnostic = $usageDiagnosticsByClass[(int) $class->ID] ?? null;

            // 堂數制 Remaining = 購買堂數 − 實際已上；月結與部分時數（#613 A1，分鐘為權威）不覆寫。
            $storedRemainingMinutes = $class->RemainingMinutes;
            $hasPartialLedger = (bool) ($usageDiagnostic['has_partial'] ?? false);
            $healedUsage = StudentClassActivity::selfHealedUsage($class, $observedUsedSessions, $hasPartialLedger);
            if ($healedUsage !== null) {
                $class->UsedSessions = $healedUsage['used'];
                $class->RemainingSessions = $healedUsage['remaining'];
            }
            $class->setAttribute('sessions_used', (int) ($class->UsedSessions ?? 0));
            $class->setAttribute('remaining_sessions', (int) ($class->RemainingSessions ?? 0));
            if ($usageDiagnostic !== null) {
                $assessment = SessionDeductionService::usageBalanceAssessment(
                    $class, $usageDiagnostic, $storedUsedSessions, $storedRemainingSessions
                );
                $class->setAttribute('usage_balance_status', $assessment['review_required'] ? 'review_required' : 'ok');
                $class->setAttribute('usage_balance_diagnostic', [
                    'stored_used_sessions' => $storedUsedSessions,
                    'stored_remaining_sessions' => $storedRemainingSessions,
                    'observed_used_sessions' => (int) $usageDiagnostic['observed_used'],
                    'class_session_used_sessions' => (int) $usageDiagnostic['class_session_used'],
                    'cancelled_usage_artifacts' => (int) $usageDiagnostic['cancelled_usage_artifacts'],
                    'ledger_used_sessions' => (int) $usageDiagnostic['ledger_used'],
                    'expected_used_sessions' => (int) $usageDiagnostic['expected_used'],
                    'expected_remaining_sessions' => $assessment['expected_remaining'],
                ]);
            }
            // 精確剩餘分鐘（部分補課顯示用）；null = 尚未分鐘化的舊資料。
            $class->setAttribute('remaining_minutes', $storedRemainingMinutes !== null ? (int) $storedRemainingMinutes : null);
            $this->attachPreciseBalanceFields($class);

            $pkg = ($class->isPartOfPackage() && isset($packageMap[$class->PackageID]))
                ? $packageMap[$class->PackageID]
                : null;
            if ($pkg !== null) {
                $planning = $packagePlanningMap[(int) $class->PackageID] ?? [];
                $class->setAttribute('package_can_rebalance', $planning['can_rebalance'] ?? false);
                $class->setAttribute('package_remaining_sessions', $planning['remaining_sessions'] ?? max(0, (int) $pkg->remaining_sessions));
                $class->setAttribute('package_total_sessions', (int) $pkg->total_sessions);
                $class->setAttribute('package_used_sessions', $planning['actual_consumed'] ?? (int) $pkg->used_sessions);
                $class->setAttribute('package_purchased_entitlement', $planning['purchased_entitlement'] ?? (int) $pkg->total_sessions);
                $class->setAttribute('package_actual_consumed', $planning['actual_consumed'] ?? (int) $pkg->used_sessions);
                $class->setAttribute('package_future_planned_sessions', $planning['future_planned_sessions'] ?? 0);
                $class->setAttribute('package_overage_sessions', $planning['overage_sessions'] ?? 0);
                $class->setAttribute('package_renewal_warning', $planning['renewal_warning'] ?? false);
                $class->setAttribute('package_renewal_message', $planning['renewal_message'] ?? null);
            }

            $directPaidAt = $class->PayDate ? substr($class->PayDate, 0, 10) : null;
            $invoicePaidAt = $paidAtMap[(int) $class->ID] ?? null;
            $invoiceAggregate = $invoiceAggMap[(int) $class->ID] ?? [];
            $invoicePaidAmount = (int) ($invoiceAggregate['paid_amount'] ?? 0);
            $pendingReportId = $pendingReportByClassId[(int) $class->ID] ?? null;
            // Settlement and report review are independent facts (#249). Package
            // confirmation already synchronizes Paid; an older pending report must
            // not undo that projection. Keep its ID/summary for explicit review,
            // never silently confirm/reject it from this read-only endpoint.
            $effectivePaid = $class->isEffectivelyPaid($pkg);
            $courseSettlement = $courseStatuses[(int) $class->ID] ?? null;
            $resolved = $courseSettlement['status'] ?? 'review_required';
            if (in_array($role, ['director', 'super_admin'], true)) {
                // Read projection of the existing batch verdict, never Charge-Pay.
                // Keep review/unbilled distinct so consumers cannot invent AR.
                $class->setAttribute('billing_verdict', [
                    'status' => $resolved,
                    'source' => $courseSettlement['source'] ?? null,
                    'outstanding' => $courseSettlement['outstanding'] ?? null,
                    'ar_candidate' => isset($arCandidates[(int) $class->ID]),
                ]);
            }
            $class->setAttribute('payment_status', match (true) {
                // Waived (確認不收) stays `paid` here; the client labels it from closed_reason.
                ContractMoneyState::isWaived($class) => 'paid',
                in_array($resolved, ['paid', 'partial', 'free'], true) => $resolved,
                in_array($resolved, ['unpaid', 'unbilled'], true) => $pendingReportId !== null ? 'pending_report' : 'unpaid',
                // review_required: the resolver has no verdict to show; keep the legacy projection.
                default => ContractMoneyState::listStatus($effectivePaid, $invoicePaidAmount, $effectiveCharge, $pendingReportId !== null),
            });

            $tutoringBillingAnomalyReasons = [];
            if ($isTutoringCourse) {
                if ($storedCharge > 0) {
                    $tutoringBillingAnomalyReasons[] = 'positive_course_charge';
                }
                if ((int) ($invoiceAggregate['active_invoice_count'] ?? 0) > 0) {
                    $tutoringBillingAnomalyReasons[] = 'active_invoice';
                }
                if ((int) ($invoiceAggregate['outstanding_amount'] ?? 0) > 0) {
                    $tutoringBillingAnomalyReasons[] = 'positive_outstanding';
                }
                if ((int) ($class->Paid ?? 0) > 0 || $invoicePaidAmount > 0) {
                    $tutoringBillingAnomalyReasons[] = 'active_paid_state';
                }
                if (
                    $pendingReportId !== null
                    || isset($latestPaymentSummaryByClassId[(int) $class->ID])
                ) {
                    $tutoringBillingAnomalyReasons[] = 'active_payment_report';
                }

                // Tutoring is always free. Keep the stored billing evidence read-only
                // for correction workflows, but never project it as a payable charge.
                $effectiveCharge = 0;
                $class->Charge = 0;
                $class->setAttribute('charge', 0);
                $class->setAttribute('effective_charge', 0);
                $class->setAttribute('charge_is_fallback', false);
            }
            $class->setAttribute('tutoring_billing_anomaly', $isTutoringCourse && !empty($tutoringBillingAnomalyReasons));
            $class->setAttribute('tutoring_billing_anomaly_reasons', $isTutoringCourse
                ? array_values(array_unique($tutoringBillingAnomalyReasons))
                : []);
            $class->setAttribute('latest_payment_report_id', $pendingReportId);
            $class->setAttribute('latest_payment_summary', $latestPaymentSummaryByClassId[(int) $class->ID] ?? null);
            $class->setAttribute('paid_at', $directPaidAt);
            $class->setAttribute('last_paid_at', $invoicePaidAt ?? (isset($paymentHistoryMap[(int) $class->ID]) ? null : $directPaidAt));
            if (!$isTutoringCourse && isset($monthlyPayments[(int) $class->ID])) {
                $monthlyPayment = app(\App\Services\MonthlyPeriodPaymentService::class)->forDisplay($monthlyPayments[(int) $class->ID]); // in-app #510: display only
                // #4798: a director's 已核對 (resolver verdict) settles the period summary too, so course management agrees.
                if (!empty($courseStatuses[(int) $class->ID]['review_checked'])) {
                    $monthlyPayment = ['review_required' => false, 'review_checked' => true, 'payment_status' => 'paid'] + $monthlyPayment;
                }
                $class->setAttribute('monthly_payment', $monthlyPayment);
                // #4991 step 4a: lessons held x the price in force on each lesson's date, summed by the server (the same
                // per-lesson figures the monthly bill uses); null when a held lesson has no price. Display only.
                $heldCharges = collect($monthlyPayment['session_review'] ?? [])->pluck('estimated_charge');
                // Strict: a month with only lessons to come has a real 0, which a loose contains(null) would read as unknown.
                $class->setAttribute('held_lessons_amount', $heldCharges->contains(fn ($charge) => $charge === null) ? null : (int) $heldCharges->sum());
                // A report is an administrative claim, not a payment for all periods.
                // #4150: a free/gift verdict from the resolver outranks the period summary (its NT$0 period reads paid/review).
                if ($resolved !== 'free' && !($pendingReportId !== null && count($monthlyPayment['periods']) === 1
                    && $monthlyPayment['periods'][0]['source'] === 'single_period_legacy'
                    && $monthlyPayment['payment_status'] === 'unpaid')) {
                    $class->setAttribute('payment_status', $monthlyPayment['payment_status']);
                }
            }
            // Display only: payment_status stays `paid` (not owed, no reminder); the client shows 需核對, not 已收.
            // Only a real legacy flag (Paid=1 / package paid) qualifies: a derived `paid` (e.g. a Charge=0 single
            // period, 0 >= 0) has no flag to verify (#4174 review). A trial that carries its payment date (PayDate, or the
            // effective trial package's paid_at) never gets an invoice by design, so it is not legacy data (in-app #428).
            $class->setAttribute('legacy_paid_flag_only', $effectivePaid && !$isTutoringCourse
                && !$class->isTrialFeeRecordedByDate($pkg) && !ContractMoneyState::isWaived($class)
                && $class->getAttribute('payment_status') === 'paid' && !isset($paymentEvidence[(int) $class->ID]));
            $class->setAttribute('status', empty($class->Stop) ? 'active' : 'inactive');
            $class->closed_reason = $class->closed_reason ?? null;
            // in-app #427: the one 進行中／歷史 verdict; 學生管理, 課程管理 and the duplicate prompt all read it.
            $amendmentReviewClear = $class->getAttribute('usage_balance_status') === 'ok'
                && $pendingReportId === null && !($resolved === 'free' && $invoicePaidAmount > 0);
            $historyReason = StudentClassActivity::historyReason(
                $class, (int) ($class->RemainingSessions ?? 0), $courseSettlement, $hasPartialLedger, $amendmentReviewClear,
            );
            $class->setAttribute('history_reason', $historyReason);
            $class->setAttribute('is_active_course', StudentClassActivity::isActive($class, $historyReason));
            $class->trial_converted_to_id = $class->trial_converted_to_id
                ? (int) $class->trial_converted_to_id
                : null;
            $class->setAttribute('first_class_date', $class->StartDate ? (\Carbon\Carbon::parse($class->StartDate)->toDateString()) : null);

            // #5776 Phase 5 security: when a teaching-campus-only director views partner-taught courses
            // on their calendar, redact billing-campus financials and L4 student PII.
            $ownerCampusId = (int) ($class->student->CampusID ?? 0);
            $canReviewAmendment = $role === 'super_admin' || ($role === 'director' && in_array($ownerCampusId, $campusIds, true));
            $class->setAttribute('has_selected_lesson_amendment', $canReviewAmendment && \App\Services\ContractAmendmentService::hasSelectedLessonAmendment($class));
            if (!empty($campusIds) && ($ownerCampusId <= 0 || !in_array($ownerCampusId, $campusIds, true))) {
                foreach ([
                    'Rate', 'Charge', 'Pay', 'Paid', 'PayDate', 'Disconunt', 'charge', 'effective_charge',
                    'rate_per_30min', 'current_unit_price', 'current_unit_price_unit', 'current_unit_price_source',
                    'agreed_renewal_price', 'pricing_snapshot', 'settlement_snapshot', 'billing_verdict',
                    'latest_payment_summary', 'latest_payment_report_id', 'monthly_payment',
                    'held_lessons_amount', 'payment_status', 'paid_at', 'last_paid_at',
                ] as $redactedField) {
                    $class->setAttribute($redactedField, null);
                }
                $class->unsetRelation('coursePackage');
                $class->unsetRelation('pricingAmendments');
                $class->makeHidden([
                    'pricing_snapshot', 'settlement_snapshot',
                    'coursePackage', 'course_package',
                    'pricingAmendments', 'pricing_amendments',
                ]);
                $class->setAttribute('charge_is_fallback', false);
                $class->setAttribute('legacy_paid_flag_only', false);
                $class->setAttribute('tutoring_billing_anomaly', false);
                $class->setAttribute('tutoring_billing_anomaly_reasons', []);
                if ($class->relationLoaded('student') && $class->student) {
                    $safeStudent = new Student();
                    $safeStudent->forceFill([
                        'id' => (int) $class->student->id,
                        'name' => (string) $class->student->name,
                        'CampusID' => $ownerCampusId,
                        'ClassID' => $class->student->ClassID,
                    ]);
                    $class->setRelation('student', $safeStudent);
                }
            }

            return $class;
        });

        return response()->json($studentPage === null ? $classes : array_replace($classes->toArray(), $studentPage));
    }

    /**
     * GET /api/v1/student-classes/session-dates?branch_id=1
     * POST 可帶 body: { branch_id, courses: [{ id, first_class_date, sessions_purchased, days_of_week }] }
     * 回傳每門課的 { materialized: ClassSessionSlot[], projected: SessionProjection[] }，
     * 不再回傳混合的 flat date list。projected 項目不含 ClassSession.id。
     */
    public function sessionDates(Request $request)
    {
        $branchId = (int) ($request->input('branch_id') ?? $request->get('branch_id') ?? 0);
        if ($branchId <= 0) {
            $request->validate(['branch_id' => 'required|integer']);
        }
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);

        if ($role !== 'super_admin' && !in_array($branchId, $campusIds, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $result = [];
        $slotHistoryByCourse = [];
        $rangeStart = ContractSessionSchedule::normalizeDateString($request->input('range_start') ?? null)
            ?: Carbon::today()->startOfMonth()->toDateString();
        $rangeEnd = ContractSessionSchedule::normalizeDateString($request->input('range_end') ?? null)
            ?: Carbon::parse($rangeStart)->endOfMonth()->toDateString();
        if ($rangeEnd < $rangeStart) {
            $rangeEnd = $rangeStart;
        }

        // POST body: 課程管理傳入的堂數制課程（Supabase id），用 Schedule 計算含請假/調課的日期
        $bodyCourses = $request->get('courses');
        if (is_array($bodyCourses) && !empty($bodyCourses)) {
            $courseIds = [];
            foreach ($bodyCourses as $c) {
                $cid = $c['id'] ?? null;
                if ($cid !== null && $cid !== '') {
                    $courseIds[] = $cid;
                }
            }
            // Request IDs are untrusted: keep only courses on the authorized branch (room-first campus rule).
            if (!empty($courseIds)) {
                $bodyScope = StudentClass::query()
                    ->whereIn('ID', $courseIds)
                    ->where(fn ($q) => self::applyBranchCampusScope($q, $branchId));
                // A teacher reads only own or substitute courses, same as the GET list below.
                if ($role === 'teacher') {
                    $bodyTeacherId = (int) $request->attributes->get('auth_teacher_id');
                    if ($bodyTeacherId <= 0) {
                        return response()->json(['message' => 'Teacher not linked'], 403);
                    }
                    $this->applyTeacherOrSubstituteStudentClassScope($bodyScope, $bodyTeacherId);
                }
                $courseIds = $bodyScope->pluck('ID')->map(fn ($id) => (int) $id)->all();
            }
            if (!empty($courseIds)) {
                $bodyClasses = StudentClass::whereIn('ID', $courseIds)
                    ->with('student')
                    ->select(
                        'ID',
                        'StudentID',
                        'PackageID',
                        'scheduling_policy',
                        'ScheduleMode',
                        'StartDate',
                        'Stop',
                        'week',
                        'time',
                        'week1',
                        'time1',
                        'week2',
                        'time2',
                        'week3',
                        'time3',
                        'week4',
                        'time4',
                        'week5',
                        'time5',
                        'week6',
                        'time6',
                        'SessionDuration',
                        'duration1',
                        'duration2',
                        'duration3',
                        'duration4',
                        'duration5',
                        'duration6'
                    )
                    ->get()
                    ->keyBy('ID');
                $packageIds = $bodyClasses->pluck('PackageID')
                    ->map(fn ($pid) => (int) $pid)
                    ->filter(fn ($pid) => $pid > 0)
                    ->unique()
                    ->values();
                $studentIds = $bodyClasses->pluck('StudentID')
                    ->map(fn ($sid) => (int) $sid)
                    ->filter(fn ($sid) => $sid > 0)
                    ->unique()
                    ->values();
                if ($packageIds->isNotEmpty() && $studentIds->isNotEmpty()) {
                    $packageSiblings = StudentClass::whereIn('PackageID', $packageIds->all())
                        ->whereIn('StudentID', $studentIds->all())
                        ->with('student')
                        ->select(
                            'ID',
                            'StudentID',
                            'PackageID',
                            'scheduling_policy',
                            'StartDate',
                            'week',
                            'time',
                            'week1',
                            'time1',
                            'week2',
                            'time2',
                            'week3',
                            'time3',
                            'week4',
                            'time4',
                            'week5',
                            'time5',
                            'week6',
                            'time6',
                            'SessionDuration',
                            'duration1',
                            'duration2',
                            'duration3',
                            'duration4',
                            'duration5',
                            'duration6'
                        )
                        ->get()
                        ->keyBy('ID');
                    $bodyClasses = $bodyClasses->merge($packageSiblings);
                }
                FixedWeekdayHistory::load($bodyClasses->whereIn('ID', $courseIds), $slotHistoryByCourse);
                $bodyPackageFallbackDays = $this->buildPackageFallbackDaysMap($bodyClasses);

                $schedulesBody = Schedule::where('branch_id', $branchId)
                    ->whereNotNull('student_course_id')
                    ->whereIn('student_course_id', $courseIds)
                    ->select('student_course_id', 'schedule_date', 'status')
                    ->get();
                $classSessionsBody = ClassSession::whereIn('StudentClassID', $courseIds)
                    ->where('SessionDate', '>=', $rangeStart)
                    ->where('SessionDate', '<=', $rangeEnd)
                    ->select('id', 'StudentClassID', 'SessionDate', 'StartTime', 'EndTime', 'Status')
                    ->get();
                $capacityDiagnostics = SessionDeductionService::batchExpectedUsedSessionDiagnostics(
                    array_map('intval', $courseIds)
                );
                $fullCountCourseIds = [];
                foreach ($capacityDiagnostics as $courseId => $diagnostic) {
                    if ($diagnostic['is_session_mode']
                        && $diagnostic['session_count'] > 0
                        && $diagnostic['expected_used'] >= $diagnostic['session_count']) {
                        $fullCountCourseIds[(string) $courseId] = true;
                    }
                }
                // A stale future reservation must not survive as a materialized
                // chip once the authoritative used count reaches the contract
                // cap. Keep historical/attended rows for audit and display.
                $classSessionsBody = $classSessionsBody->filter(function ($row) use ($fullCountCourseIds) {
                    $id = (string) $row->StudentClassID;
                    return !isset($fullCountCourseIds[$id])
                        || Carbon::parse($row->SessionDate)->toDateString() <= Carbon::today()->toDateString()
                        || !in_array(strtolower((string) $row->Status), ['scheduled', 'rescheduled'], true);
                })->values();
                $classSessionsBodyByClass = [];
                foreach ($classSessionsBody as $row) {
                    $classSessionsBodyByClass[(int) $row->StudentClassID][] = $row;
                }
                // Body rows are window-bounded; the contract walk needs cancellations on any date.
                $cancelledByClass = ContractSessionSchedule::cancelledDatesByClass($courseIds);
                $notRefilled = LessonNotHeld::countByCourse($courseIds); // #6686: a cancelled lesson is not drawn again at the end
                $leaveByClass = [];
                $scheduledByClass = [];
                $sessionDatesByClass = [];
                foreach ($schedulesBody as $row) {
                    $id = (string) $row->student_course_id;
                    $d = $row->schedule_date ? Carbon::parse($row->schedule_date)->toDateString() : null;
                    if (!$d) {
                        continue;
                    }
                    if ($row->status === Schedule::STATUS_SUPERSEDED) {
                        continue;
                    }
                    if ($row->status === 'scheduled') {
                        if (!isset($scheduledByClass[$id])) {
                            $scheduledByClass[$id] = [];
                        }
                        $scheduledByClass[$id][$d] = true;
                    } else {
                        if (!isset($leaveByClass[$id])) {
                            $leaveByClass[$id] = [];
                        }
                        $leaveByClass[$id][$d] = true;
                    }
                }
                $movedByClass = ContractSessionSchedule::movedAwayDatesByClass($bodyClasses, $scheduledByClass);
                foreach ($classSessionsBody as $row) {
                    $id = (string) $row->StudentClassID;
                    $d = $row->SessionDate ? Carbon::parse($row->SessionDate)->toDateString() : null;
                    if (!$d) {
                        continue;
                    }
                    $status = strtolower((string) ($row->Status ?? ''));
                    if ($status === 'cancelled' || $status === 'leave') {
                        continue;
                    }
                    if (!isset($sessionDatesByClass[$id])) {
                        $sessionDatesByClass[$id] = [];
                    }
                    $sessionDatesByClass[$id][] = $d;
                }
                $projectionReader = app(SessionProjectionReadService::class);
                $projectionReader->preloadScheduledRows($courseIds, $rangeStart, $rangeEnd);
                // Y10: only courses that passed the branch filter above. A package sibling on another campus
                // is in $bodyClasses for the weekday fallback, but must not get its own entry.
                $authorized = array_fill_keys($courseIds, true);
                foreach ($bodyCourses as $c) {
                    $cid = $c['id'] ?? null;
                    if ($cid === null || !isset($authorized[(int) $cid])) {
                        continue;
                    }
                    $bodyClass = $bodyClasses->firstWhere('ID', (int) $cid);
                    $startDate = isset($c['first_class_date']) ? Carbon::parse($c['first_class_date'])->toDateString() : null;
                    $n = max(0, (int) ($c['sessions_purchased'] ?? 0) - ($notRefilled[(int) $cid] ?? 0));
                    $daysOfWeek = isset($c['days_of_week']) && is_array($c['days_of_week'])
                        ? array_values(array_unique(array_map('intval', array_filter($c['days_of_week'], function ($d) { return $d >= 1 && $d <= 7; }))))
                        : [];
                    if (empty($daysOfWeek)) {
                        $daysOfWeek = $bodyPackageFallbackDays[(int) $cid] ?? [];
                    }
                    // Bug #497 / in-app #126：當 bodyCourses 未夾帶 days_of_week，且 package fallback
                    // 因該課自身 week 欄位已有值而被略過時（buildPackageFallbackDaysMap 只填補空白
                    // 的 sibling），仍應退回讀自身 `week, week1..week6`，否則 SessionCount=24 的
                    // 月度課只會回傳已實體化的 ClassSession 日期，後續週期堂次完全消失。
                    //
                    // 注意：上方 `$bodyClasses = $bodyClasses->merge($packageSiblings)` 因 array_merge
                    // 行為會把整數鍵重新索引，不能再用 `$bodyClasses[(int) $cid]`；
                    // 用 firstWhere('ID', ...) 才能精確命中該課。
                    if (empty($daysOfWeek)) {
                        if ($bodyClass) {
                            $selfDays = [];
                            foreach (['week', 'week1', 'week2', 'week3', 'week4', 'week5', 'week6'] as $wf) {
                                $d = (int) ($bodyClass->{$wf} ?? 0);
                                if ($d >= 1 && $d <= 7 && !in_array($d, $selfDays, true)) {
                                    $selfDays[] = $d;
                                }
                            }
                            if (!empty($selfDays)) {
                                sort($selfDays);
                                $daysOfWeek = $selfDays;
                            }
                        }
                    }
                    $actualSessionSet = [];
                    if (isset($sessionDatesByClass[(string) $cid])) {
                        foreach ($sessionDatesByClass[(string) $cid] as $date) {
                            $actualSessionSet[(string) $date] = true;
                        }
                    }

                    if (isset($fullCountCourseIds[(string) $cid])) {
                        $list = array_keys($actualSessionSet);
                        sort($list);
                        $result[(string) $cid] = $this->buildSessionDatesSplit(
                            $projectionReader,
                            (int) $cid,
                            $list,
                            $classSessionsBodyByClass[(int) $cid] ?? [],
                            $bodyClass,
                            $rangeStart,
                            $rangeEnd
                        );
                        continue;
                    }

                    if ($startDate && $n > 0 && ($daysOfWeek || !empty($bodyClass->fixedWeekdayHistory))) {
                        // Cancelled dates are skipped by the walk so N contract dates remain after capping.
                        $leaveSet = $leaveByClass[$cid] ?? [];
                        $scheduledSet = $scheduledByClass[$cid] ?? [];
                        $contractList = ContractSessionSchedule::computeEffectiveSessionDates($startDate, $n, $daysOfWeek, $leaveSet, $scheduledSet, $cancelledByClass[(int) $cid] ?? [], $movedByClass[(int) $cid] ?? [], $bodyClass->fixedWeekdayHistory ?? []);
                        $mergedSet = [];
                        foreach ($contractList as $date) {
                            $mergedSet[$date] = true;
                        }
                        foreach (array_keys($actualSessionSet) as $date) {
                            $mergedSet[$date] = true;
                        }
                        $list = array_keys($mergedSet);
                        sort($list);

                        if (count($list) > $n) {
                            $selected = [];
                            $actualDates = array_keys($actualSessionSet);
                            sort($actualDates);
                            foreach ($actualDates as $date) {
                                $selected[$date] = true;
                                if (count($selected) >= $n) {
                                    break;
                                }
                            }
                            if (count($selected) < $n) {
                                foreach ($contractList as $date) {
                                    if (isset($selected[$date])) {
                                        continue;
                                    }
                                    $selected[$date] = true;
                                    if (count($selected) >= $n) {
                                        break;
                                    }
                                }
                            }
                            $list = array_keys($selected);
                            sort($list);
                        }
                        $result[(string) $cid] = $this->buildSessionDatesSplit(
                            $projectionReader,
                            (int) $cid,
                            $list,
                            $classSessionsBodyByClass[(int) $cid] ?? [],
                            $bodyClass,
                            $rangeStart,
                            $rangeEnd
                        );
                        continue;
                    }

                    if (!empty($actualSessionSet)) {
                        $list = array_keys($actualSessionSet);
                        sort($list);
                        $result[(string) $cid] = $this->buildSessionDatesSplit(
                            $projectionReader,
                            (int) $cid,
                            $list,
                            $classSessionsBodyByClass[(int) $cid] ?? [],
                            $bodyClass,
                            $rangeStart,
                            $rangeEnd
                        );
                    }
                }
            }
        }

        try {
            $query = StudentClass::query()
                ->where(fn ($q) => self::applyBranchCampusScope($q, $branchId));
            if ($role === 'teacher') {
                $teacherId = (int) $request->attributes->get('auth_teacher_id');
                if ($teacherId <= 0) {
                    return response()->json(['message' => 'Teacher not linked'], 403);
                }
                $this->applyTeacherOrSubstituteStudentClassScope($query, $teacherId);
            }
            $classIds = $query->pluck('ID')->map(function ($id) {
                return (int) $id;
            })->all();
        } catch (\Throwable $e) {
            return response()->json(empty($result) ? (object) [] : $result);
        }

        if (empty($classIds)) {
            return response()->json(empty($result) ? (object) [] : $result);
        }

        try {
            $classes = StudentClass::whereIn('ID', $classIds)
                ->with('student')
                ->select(
                    'ID',
                    'StudentID',
                    'PackageID',
                    'scheduling_policy',
                    'StartDate',
                    'EndDate',
                    'SessionCount',
                    'ScheduleMode',
                    'week',
                    'time',
                    'week1',
                    'time1',
                    'week2',
                    'time2',
                    'week3',
                    'time3',
                    'week4',
                    'time4',
                    'week5',
                    'time5',
                    'week6',
                    'time6',
                    'SessionDuration',
                    'Stop',
                    'closed_reason',
                    'duration1',
                    'duration2',
                    'duration3',
                    'duration4',
                    'duration5',
                    'duration6'
                )
                ->get()
                ->keyBy('ID');
            FixedWeekdayHistory::load($classes, $slotHistoryByCourse);
            $packageFallbackDaysByClassId = $this->buildPackageFallbackDaysMap($classes);

            $schedules = Schedule::where('branch_id', $branchId)
                ->whereNotNull('student_course_id')
                ->whereIn('student_course_id', $classIds)
                ->select('student_course_id', 'schedule_date', 'status')
                ->get();

            $sessions = ClassSession::whereIn('StudentClassID', $classIds)
                ->select('id', 'StudentClassID', 'SessionDate', 'StartTime', 'EndTime', 'Status')
                ->get();

            $sessionsByClass = [];
            foreach ($sessions as $row) {
                $sessionsByClass[(int) $row->StudentClassID][] = $row;
            }

            $projectionReader = app(SessionProjectionReadService::class);
            $projectionReader->preloadScheduledRows($classIds, $rangeStart, $rangeEnd);

            $leaveByClass = [];
            $scheduledByClass = [];
            foreach ($schedules as $row) {
                $id = (int) $row->student_course_id;
                $d = $row->schedule_date ? Carbon::parse($row->schedule_date)->toDateString() : null;
                if (!$d) {
                    continue;
                }
                if ($row->status === Schedule::STATUS_SUPERSEDED) {
                    continue;
                }
                if ($row->status === 'scheduled') {
                    if (!isset($scheduledByClass[$id])) {
                        $scheduledByClass[$id] = [];
                    }
                    $scheduledByClass[$id][$d] = true;
                } else {
                    if (!isset($leaveByClass[$id])) {
                        $leaveByClass[$id] = [];
                    }
                    $leaveByClass[$id][$d] = true;
                }
            }

            $movedByClass = ContractSessionSchedule::movedAwayDatesByClass($classes, $scheduledByClass);
            $notRefilled = LessonNotHeld::countByCourse(array_map('intval', $classIds)); // #6686

            // Keep the same session-then-schedule precedence as the legacy
            // per-class loops, but materialize each class's effective dates
            // once instead of rescanning every row for every visible class.
            $effectiveDatesByClass = [];
            foreach ($sessionsByClass as $id => $classSessions) {
                foreach ($classSessions as $row) {
                    $status = strtolower((string) ($row->Status ?? ''));
                    if ($status === 'cancelled' || $status === 'leave') {
                        continue;
                    }
                    $d = $row->SessionDate ? Carbon::parse($row->SessionDate)->toDateString() : null;
                    if ($d) {
                        $effectiveDatesByClass[$id][$d] = true;
                    }
                }
            }
            foreach ($schedules as $row) {
                $id = (int) $row->student_course_id;
                $d = $row->schedule_date ? Carbon::parse($row->schedule_date)->toDateString() : null;
                if (!$d) {
                    continue;
                }
                if ($row->status === Schedule::STATUS_SUPERSEDED) {
                    continue;
                }
                if ($row->status === 'scheduled') {
                    $effectiveDatesByClass[$id][$d] = true;
                } else {
                    unset($effectiveDatesByClass[$id][$d]);
                }
            }

            foreach ($classIds as $id) {
                $class = $classes->get($id);
                if (isset($result[(string) $id]) && (!$class || ($class->ScheduleMode ?? '') !== 'date')) {
                    continue;
                }
                $isSessionMode = $class
                    && ($class->ScheduleMode ?? '') === 'count'
                    && (int) ($class->SessionCount ?? 0) > 0
                    && (string) ($class->scheduling_policy ?? 'auto_recurrence') !== ManualSessionBookingService::POLICY;
                $classRangeEnd = $rangeEnd;
                if (
                    $class
                    && ((int) ($class->Stop ?? 0) === 1
                        || in_array((string) ($class->closed_reason ?? ''), ['settled', 'completed', 'usage_settled'], true))
                ) {
                    $classRangeEnd = min($rangeEnd, Carbon::today()->toDateString());
                }
                $startDate = $class && $class->StartDate ? Carbon::parse($class->StartDate)->toDateString() : null;

                $weekFields = ['week', 'week1', 'week2', 'week3', 'week4', 'week5', 'week6'];
                $daysOfWeek = [];
                if ($class) {
                    foreach ($weekFields as $wf) {
                        $d = (int) ($class->{$wf} ?? 0);
                        if ($d >= 1 && $d <= 7 && !in_array($d, $daysOfWeek, true)) {
                            $daysOfWeek[] = $d;
                        }
                    }
                    if (empty($daysOfWeek) && (int) ($class->week ?? 0) >= 1 && (int) ($class->week ?? 0) <= 7) {
                        $daysOfWeek = [(int) $class->week];
                    }
                    if (empty($daysOfWeek)) {
                        $daysOfWeek = $packageFallbackDaysByClassId[$id] ?? [];
                    }
                }

                if ($isSessionMode && $startDate && ($daysOfWeek || $class->fixedWeekdayHistory)) {
                    $actualSessionSet = [];
                    foreach ($sessionsByClass[$id] ?? [] as $row) {
                        $status = strtolower((string) ($row->Status ?? ''));
                        if ($status === 'cancelled' || $status === 'leave') {
                            continue;
                        }
                        $d = $row->SessionDate ? Carbon::parse($row->SessionDate)->toDateString() : null;
                        if ($d && $d <= $classRangeEnd) {
                            $actualSessionSet[$d] = true;
                        }
                    }
                    $n = max(0, (int) $class->SessionCount - ($notRefilled[(int) $id] ?? 0));
                    $leaveSet = $leaveByClass[$id] ?? [];
                    $scheduledSet = $scheduledByClass[$id] ?? [];
                    $contractList = ContractSessionSchedule::computeEffectiveSessionDates($startDate, $n, $daysOfWeek, $leaveSet, $scheduledSet, ContractSessionSchedule::cancelledDateSet($sessionsByClass[$id] ?? []), $movedByClass[$id] ?? [], $class->fixedWeekdayHistory ?? []);

                    // Regression guard (#440): when a count-mode course already has historical
                    // ClassSession rows but future scheduled rows are missing, we must not return
                    // "history only". Merge actual rows with contract dates so the UI can still
                    // show upcoming sessions.
                    $mergedSet = [];
                    foreach ($contractList as $date) {
                        $mergedSet[$date] = true;
                    }
                    foreach (array_keys($actualSessionSet) as $date) {
                        $mergedSet[$date] = true;
                    }
                    $list = array_keys($mergedSet);
                    sort($list);

                    if ($n > 0 && count($list) > $n) {
                        // Keep existing actual rows first, then fill remaining slots by contract order.
                        $selected = [];
                        $actualDates = array_keys($actualSessionSet);
                        sort($actualDates);
                        foreach ($actualDates as $date) {
                            $selected[$date] = true;
                            if (count($selected) >= $n) {
                                break;
                            }
                        }
                        if (count($selected) < $n) {
                            foreach ($contractList as $date) {
                                if (isset($selected[$date])) {
                                    continue;
                                }
                                $selected[$date] = true;
                                if (count($selected) >= $n) {
                                    break;
                                }
                            }
                        }
                        $list = array_keys($selected);
                        sort($list);
                    }
                    $result[(string) $id] = $this->buildSessionDatesSplit(
                        $projectionReader,
                        $id,
                        $list,
                        $sessionsByClass[$id] ?? [],
                        $class,
                        $rangeStart,
                        $classRangeEnd
                    );
                    continue;
                }

                $set = $effectiveDatesByClass[$id] ?? [];
                $list = array_keys($set);
                if ($class && ($class->ScheduleMode ?? '') === 'date') {
                    $leaveSet = $leaveByClass[$id] ?? [];
                    $scheduledSet = $scheduledByClass[$id] ?? [];
                    $list = ContractSessionSchedule::computeMonthlyEffectiveSessionDates($class, $rangeStart, $classRangeEnd, $leaveSet, $scheduledSet, $set);
                    $list = array_values(array_diff($list, array_keys($movedByClass[$id] ?? [])));
                    $result[(string) $id] = $this->buildSessionDatesSplit(
                        $projectionReader,
                        $id,
                        $list,
                        $sessionsByClass[$id] ?? [],
                        $class,
                        $rangeStart,
                        $classRangeEnd
                    );
                    continue;
                }
                sort($list);
                $n = (int) ($class->SessionCount ?? 0);
                if ($n > 0 && count($list) > $n) {
                    $list = array_slice($list, 0, $n);
                }
                $result[(string) $id] = $this->buildSessionDatesSplit(
                    $projectionReader,
                    $id,
                    $list,
                    $sessionsByClass[$id] ?? [],
                    $class,
                    $rangeStart,
                    $classRangeEnd
                );
            }
        } catch (\Throwable $e) {
            // Laravel DB/Schedule may be empty or schema differs (e.g. branch uses Supabase only); return what we have
            return response()->json(empty($result) ? (object) [] : $result);
        }

        return response()->json($result);
    }

    /**
     * A course belongs to its room's campus; without a room, to its student's campus.
     */
    private static function applyBranchCampusScope(\Illuminate\Database\Eloquent\Builder $q, int $branchId): void
    {
        $q->whereRaw(StudentClass::listCampusSubquery() . ' = ?', [$branchId]);
    }

    /**
     * @param  list<string>  $effectiveDateList
     * @param  iterable<object>  $sessionRows
     * @return array{materialized: list<array<string, mixed>>, projected: list<array<string, mixed>>}
     */
    private function buildSessionDatesSplit(
        SessionProjectionReadService $reader,
        int $classId,
        array $effectiveDateList,
        iterable $sessionRows,
        ?StudentClass $class,
        string $rangeStart,
        string $rangeEnd
    ): array {
        $materialized = $reader->collectMaterializedFromRows($sessionRows, $classId, $rangeStart, $rangeEnd);
        // Same derived flag as the class-sessions index (in-app #536): the chip merge would otherwise overwrite it with false.
        $contractStart = $class?->StartDate;
        $materialized = array_map(
            fn (array $slot): array => $slot + ['before_contract_start' => ContractPeriod::lessonBeforeStart($slot['session_date'] ?? null, $contractStart)],
            $materialized
        );
        // Paused course: 未恢復前不排新課 -> no virtual 預排 dates (real rows above stay).
        if ((int) ($class->Stop ?? 0) === 1) {
            $effectiveDateList = [];
        }
        // A cancelled ClassSession occupies its date even if its start time differs from the template.
        $cancelledDates = ContractSessionSchedule::cancelledDateSet($sessionRows);
        $effectiveDateList = array_values(array_filter($effectiveDateList, fn ($d) => !isset($cancelledDates[$d]) && $d >= $rangeStart && $d <= $rangeEnd));
        $projected = $reader->buildProjectedFromEffectiveDates($classId, $effectiveDateList, $materialized, $class);

        return $reader->wrapCourseSplit($materialized, $projected);
    }

    /**
     * For package courses missing contract weekday fields, fallback to a sibling member
     * in the same package that has valid weekdays configured.
     *
     * @param  \Illuminate\Support\Collection<int, StudentClass>  $classes
     * @return array<int, array<int, int>>
     */
    private function buildPackageFallbackDaysMap($classes): array
    {
        $fallback = [];
        if ($classes->isEmpty()) {
            return $fallback;
        }

        $daysByClass = [];
        $classIdsByPackageStudent = [];
        foreach ($classes as $class) {
            $classId = (int) ($class->ID ?? 0);
            if ($classId <= 0) {
                continue;
            }
            $days = [];
            foreach (['week', 'week1', 'week2', 'week3', 'week4', 'week5', 'week6'] as $wf) {
                $d = (int) ($class->{$wf} ?? 0);
                if ($d >= 1 && $d <= 7 && !in_array($d, $days, true)) {
                    $days[] = $d;
                }
            }
            sort($days);
            $daysByClass[$classId] = $days;

            $packageId = (int) ($class->PackageID ?? 0);
            $studentId = (int) ($class->StudentID ?? 0);
            if ($packageId > 0 && $studentId > 0) {
                $key = $packageId . ':' . $studentId;
                $classIdsByPackageStudent[$key][] = $classId;
            }
        }

        foreach ($classIdsByPackageStudent as $classIdsInPackage) {
            $packageFallback = [];
            foreach ($classIdsInPackage as $cid) {
                $candidate = $daysByClass[$cid] ?? [];
                if (!empty($candidate)) {
                    $packageFallback = $candidate;
                    break;
                }
            }
            if (empty($packageFallback)) {
                continue;
            }
            foreach ($classIdsInPackage as $cid) {
                if (empty($daysByClass[$cid] ?? [])) {
                    $fallback[$cid] = $packageFallback;
                }
            }
        }

        return $fallback;
    }

    public function editability(StudentClass $studentClass)
    {
        if ($accessError = $this->authorizeStudentClassAccess($studentClass)) {
            return $accessError;
        }

        return response()->json(app(CourseEditabilityService::class)->inspect($studentClass));
    }

    public function show(StudentClass $studentClass)
    {
        $role = request()->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : request()->attributes->get('auth_campus_ids', []);
        if ($role === 'teacher') {
            $teacherId = (int) request()->attributes->get('auth_teacher_id');
            if ($teacherId <= 0 || !$this->teacherOwnsOrSubstitutesCourse($teacherId, (int) $studentClass->ID)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        if (!empty($campusIds)) {
            $allowed = Student::whereIn('CampusID', $campusIds)
                ->where('id', $studentClass->StudentID)
                ->exists();
            if (!$allowed) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        $studentClass->load(['student', 'classSessions', 'room.campus']);
        $studentClass->setAttribute('branch_id', $studentClass->room?->campus_id);
        $studentClass->setAttribute('branch_name', $studentClass->room?->campus?->name);
        $studentClass->setAttribute('room_name', $studentClass->room?->name);
        if (!in_array($role, ['director', 'admin', 'super_admin'], true)) {
            $studentClass->makeHidden(['pricing_snapshot']);
        } else {
            $studentClass->makeVisible(['pricing_snapshot']);
        }

        return response()->json($studentClass);
    }

    public function store(Request $request)
    {
        return response()->json([
            'message' => 'Legacy scheduling endpoint retired. Use POST /api/v1/class-sessions/batch.',
            'code' => 'legacy_schedule_endpoint_retired',
        ], 410);

        $mapped = $this->mapFrontendPayload($request);
        $request->replace(array_merge($request->all(), $mapped));

        $data = $request->validate([
            'StudentID' => 'required|integer',
            'GradeID' => 'nullable|integer',
            'SubjectID' => 'required|integer',
            'ClassType' => 'nullable|string|max:32',
            'TeacherID' => 'nullable|integer',
            'by1' => 'required|integer',
            'Period' => 'nullable|integer',
            'StartDate' => 'required|date',
            'EndDate' => 'nullable|date',
            'TotalHours' => 'nullable|integer',
            'Memo' => 'nullable|string|max:' . StudentClass::MEMO_MAX_LENGTH,
            'Charge' => 'nullable|integer',
            'Pay' => 'nullable|integer',
            'PayDate' => 'nullable|date',
            'Paid' => 'nullable|integer',
            'Stop' => 'nullable|integer',
            'Disconunt' => 'nullable|integer',
            'Rate' => 'nullable|numeric',
            'LearnTimeID' => 'nullable|integer',
            'room_id' => 'nullable|integer|exists:rooms,id',
            'settlement_day' => 'nullable|integer|min:1|max:31',
            'monthly_sessions' => 'nullable|integer|min:0',
            'ScheduleMode' => 'required|in:date,count',
            'SessionCount' => 'nullable|integer',
            'RemainingSessions' => 'nullable|integer',
            'SessionDuration' => 'nullable|integer|min:30',

            'ScheduleSlots' => 'nullable|array',
            'ScheduleSlots.*.weekday' => 'required_with:ScheduleSlots|integer|min:0|max:7',
            'ScheduleSlots.*.time' => 'required_with:ScheduleSlots|date_format:H:i',
            'skip_auto_sessions' => 'nullable|boolean',
        ]);

        if ($data['ScheduleMode'] === 'date') {
            if (empty($data['settlement_day']) || (int) $data['settlement_day'] < 1 || (int) $data['settlement_day'] > 31) {
                return response()->json([
                    'message' => '月結制度必須填寫結算日（每月 1–31 號）',
                    'errors' => ['settlement_day' => ['月結時結算日為必填，且須為 1–31。']],
                ], 422);
            }
        }

        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
        if ($role === 'teacher') {
            $teacherId = $request->attributes->get('auth_teacher_id');
            if (!$teacherId || (int) $data['TeacherID'] !== (int) $teacherId) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        $studentCampusId = (int) (Student::where('id', $data['StudentID'])->value('CampusID') ?? 0);
        if (!empty($campusIds)) {
            $allowed = $studentCampusId > 0 && in_array($studentCampusId, $campusIds, true);
            if (!$allowed) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        if (!empty($campusIds) && !empty($data['room_id'])) {
            $roomCampusId = DB::table('rooms')->where('id', (int) $data['room_id'])->value('campus_id');
            if ($roomCampusId !== null && !in_array((int) $roomCampusId, array_merge($campusIds, TeachingCampus::sameSiteIds($studentCampusId)), true)) { // #5855: the student's site shares rooms
                return response()->json(['message' => '所選教室不屬於您可存取的分校'], 422);
            }
        }

        // ── Validate teacher is assigned to at least one accessible campus ──
        if (!empty($campusIds)) {
            $teacherHasCampus = UserCampus::where('UserID', (int) $data['TeacherID'])
                ->whereIn('CampusID', $campusIds)
                ->exists();
            if (!$teacherHasCampus) {
                return response()->json([
                    'message' => 'Teacher is not assigned to any of your accessible campuses. Please add the teacher to the branch first.',
                ], 422);
            }
        }

        // Store ISO weekdays (1-7) in week columns — DB convention is 7=Sunday, never 0.
        $scheduleSlots = array_map(function ($slot) {
            $slot['weekday'] = ContractSessionSchedule::isoWeekday($slot['weekday'] ?? 0);

            return $slot;
        }, $data['ScheduleSlots'] ?? []);
        $skipAutoSessions = (bool) ($data['skip_auto_sessions'] ?? false);

        if (!isset($data['Period'])) {
            $data['Period'] = 4;
        }

        if (!isset($data['ClassType'])) {
            $data['ClassType'] = 'regular';
        }

        if (!isset($data['TotalHours'])) {
            $data['TotalHours'] = 0;
        }

        if ($data['ScheduleMode'] === 'count' && !isset($data['RemainingSessions'])) {
            $data['RemainingSessions'] = $data['SessionCount'] ?? null;
        }

        return DB::transaction(function () use ($data, $scheduleSlots, $skipAutoSessions, $studentCampusId) {
            $createData = $this->mapScheduleSlots($data, $scheduleSlots);
            // Remove fields that may not exist as DB columns
            unset($createData['ScheduleSlots'], $createData['skip_auto_sessions']);

            try {
                $studentClass = StudentClass::create($createData);
            } catch (\Illuminate\Database\QueryException $e) {
                // If columns like SessionCount/RemainingSessions/ScheduleMode don't exist, retry without them
                if (str_contains($e->getMessage(), 'Unknown column')) {
                    preg_match("/Unknown column '([^']+)'/", $e->getMessage(), $m);
                    $badCol = $m[1] ?? '';
                    unset($createData[$badCol]);
                    // Try again, removing up to 5 missing columns
                    for ($retry = 0; $retry < 5; $retry++) {
                        try {
                            $studentClass = StudentClass::create($createData);
                            break;
                        } catch (\Illuminate\Database\QueryException $e2) {
                            if (str_contains($e2->getMessage(), 'Unknown column')) {
                                preg_match("/Unknown column '([^']+)'/", $e2->getMessage(), $m2);
                                unset($createData[$m2[1] ?? '__none']);
                            } else {
                                throw $e2;
                            }
                        }
                    }
                    if (!isset($studentClass)) {
                        throw $e;
                    }
                } else {
                    throw $e;
                }
            }

            $sessionDuration = $data['SessionDuration'] ?? 120;
            $sessions = [];

            if (!$skipAutoSessions && $data['ScheduleMode'] === 'date') {
                if (!empty($scheduleSlots) && !empty($data['EndDate'])) {
                    $sessions = ContractSessionSchedule::buildSessionsFromWeeklySchedule(
                        $studentClass->ID,
                        $data['StartDate'],
                        $data['EndDate'],
                        $scheduleSlots,
                        $sessionDuration
                    );
                }
            }

            if (!$skipAutoSessions && $data['ScheduleMode'] === 'count') {
                if (!empty($scheduleSlots) && !empty($data['SessionCount'])) {
                    $sessions = ContractSessionSchedule::buildSessionsForCount(
                        $studentClass->ID,
                        $data['StartDate'],
                        (int) $data['SessionCount'],
                        $scheduleSlots,
                        $sessionDuration
                    );
                }
            }

            // ── Server-side conflict detection ──────────────────────────
            if (!empty($sessions)) {
                $conflicts = $this->detectTeacherConflicts(
                    (int) ($data['TeacherID'] ?? 0),
                    $sessions,
                    (string) ($data['ClassType'] ?? 'one_on_one'),
                    !empty($data['room_id']) ? (int) $data['room_id'] : null,
                    $studentClass->teachingCampusId(),
                    (int) ($studentClass->ID ?? 0) ?: null,
                    (int) ($studentClass->StudentID ?? $data['StudentID'] ?? 0) ?: null
                );
                if (!empty($conflicts)) {
                    // Abort the transaction - rollback is automatic
                    throw new \Illuminate\Validation\ValidationException(
                        validator([], []),
                        response()->json([
                            'message' => $conflicts[0]['message'] ?? 'Teacher scheduling conflict detected',
                            'conflicts' => $conflicts,
                            'suggested_actions' => $conflicts[0]['suggested_actions'] ?? [],
                        ], 409)
                    );
                }

                // 逐筆建立 ClassSession 以取得 id，再建立對應 LearningRecord（ClassSessionID 不可為 null）
                $subjectName = DB::table('Subject')->where('id', $studentClass->SubjectID)->value('Subject_Name')
                    ?? DB::table('BaseData')->where('Name', '課程')->where('id', $studentClass->SubjectID)->value('Val')
                    ?? '評量';
                $teacherId = (int) ($data['TeacherID'] ?? 0);
                $today = Carbon::today()->toDateString();
                foreach ($sessions as $sess) {
                    $classSession = app(ClassSessionMaterializationService::class)->upsertSlot($sess)['session'];
                    // 今天以後還沒上的課不需要填寫評量表，不建立 pending LearningRecord
                    if ($sess['SessionDate'] <= $today) {
                        LearningRecord::create([
                            'StudentClassID' => $studentClass->ID,
                            'ClassSessionID' => $classSession->id,
                            'TeacherID' => $teacherId,
                            'CreatedByUserID' => null,
                            'Content' => '',
                            'Subject' => $subjectName,
                            'SessionDate' => $classSession->SessionDate,
                            'StartTime' => $classSession->StartTime,
                            'EndTime' => $classSession->EndTime,
                            'Status' => 'pending',
                        ]);
                    }
                }
            }

            return response()->json($studentClass, 201);
        });
    }

    public function update(Request $request, StudentClass $studentClass)
    {
        $chargeBeforeEdit = (int) ($studentClass->Charge ?? 0); // #5930 (b)
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
        $oldScheduleMode = (string) ($studentClass->ScheduleMode ?? 'count');

        if (!empty($campusIds)) {
            $allowed = Student::whereIn('CampusID', $campusIds)
                ->where('id', $studentClass->StudentID)
                ->exists();
            if (!$allowed) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        // Payment Gate (FR-3): 直接設 payment_status=paid 必須提供 paid_at（繳款日期）。
        // 前端一律透過 PaymentEntryModal 走 /api/v1/payment-reports/director-record，
        // 不應直接用 payment_status=paid 切換狀態，避免 PayDate 空白、帳務無從查核。
        $rawInput = $request->all();
        if (($rawInput['payment_status'] ?? null) === 'paid'
            && (!array_key_exists('paid_at', $rawInput) || empty($rawInput['paid_at']))) {
            return response()->json([
                'message' => '標記已繳費必須提供繳款日期',
                'code'    => 'paid_at_required',
            ], 422);
        }

        // Payment Gate (#799)：列表顯示的繳費狀態 = StudentClass.Paid OR 非作廢帳單付款。
        // 帳單仍有收款入帳時，改 Paid=0 只會在重新整理後被帳單蓋回「已繳費」（靜默失敗）。
        // 因此「改為未繳費」在有有效收款紀錄時直接 409 擋下並導引到收費頁作廢，
        // 涵蓋兩條降級路徑：顯式 payment_status=unpaid 與編輯表單清空 paid_at。
        $wantsUnpaid = ($rawInput['payment_status'] ?? null) === 'unpaid'
            || (array_key_exists('paid_at', $rawInput)
                && empty($rawInput['paid_at'])
                && ($rawInput['payment_status'] ?? null) !== 'paid');
        if ($wantsUnpaid) {
            $activePayment = DB::table('Invoice')
                ->join('Payment', 'Payment.InvoiceID', '=', 'Invoice.id')
                ->where('Invoice.StudentClassID', (int) $studentClass->getKey())
                ->where(function ($q) {
                    $q->whereNull('Invoice.Status')->orWhere('Invoice.Status', '!=', 'void');
                })
                ->selectRaw('COALESCE(SUM(Payment.Amount), 0) AS total_amount, MAX(Payment.PaidAt) AS last_paid_at')
                ->first();
            if ($activePayment && $activePayment->last_paid_at !== null) {
                $lastPaidDate = substr((string) $activePayment->last_paid_at, 0, 10);
                $this->auditEditBlocked($studentClass, 'payment_record_locked', 409);
                return response()->json([
                    'message' => "此課程在 {$lastPaidDate} 已有收款入帳紀錄，無法直接改為未繳費。"
                        . '若該筆收款是誤登錄，請至「收費」頁將該帳單作廢，狀態會自動恢復為未繳費。',
                    'code' => 'payment_record_locked',
                    'warnings' => [
                        'total_paid_amount' => (int) $activePayment->total_amount,
                        'last_paid_at' => $lastPaidDate,
                    ],
                ], 409);
            }
        }

        $mapped = $this->mapFrontendPayload($request);
        // #6627: only a monthly course shows an end-date field, so an empty end_date on a course that is and stays
        // lesson-count is a form default, not staff clearing the date. Keep the stored one.
        if (array_key_exists('end_date', $rawInput) && ($mapped['EndDate'] ?? null) === null
            && $oldScheduleMode === 'count' && ($mapped['ScheduleMode'] ?? 'count') === 'count') {
            unset($mapped['EndDate']);
        }
        // A committed close is reopened only through 恢復 (togglePause), which holds the rules for who may undo it; and an
        // ended course keeps its billing mode, or its close would read as an old monthly pause.
        if ($refusal = $this->closedCourseEditRefusal($studentClass, $mapped)) {
            return $refusal;
        }
        if (app(\App\Services\MonthlyContractBoundaryService::class)->extensionRequiresRenewal($studentClass, $mapped)) {
            return response()->json(['message' => '已收款月結課程不可直接延長期間，請選用或建立下一期未繳費合約。',
                'code' => 'monthly_paid_period_extension_requires_renewal', 'suggested_actions' => ['renew_monthly']], 422);
        }

        // #4765: usage already recorded fixes the period it belongs to; a date edit may not leave a taught lesson outside the contract.
        $dateOf = fn ($v) => $v ? ContractSessionSchedule::normalizeDateString($v) : null;
        $newStart = array_key_exists('StartDate', $mapped) ? $dateOf($mapped['StartDate']) : null;
        $newEnd = array_key_exists('EndDate', $mapped) ? $dateOf($mapped['EndDate']) : null;
        if (($newStart !== null && $newStart !== $dateOf($studentClass->StartDate)) || ($newEnd !== null && $newEnd !== $dateOf($studentClass->EndDate))) {
            // Only lessons this edit pushes out: one already outside (e.g. a makeup after the end) does not block other edits.
            $billing = app(\App\Services\MonthlyBillingService::class);
            $stranded = array_values(array_diff($billing->taughtLessonsOutsideContract(
                $studentClass, $newStart ?? $dateOf($studentClass->StartDate), $newEnd ?? $dateOf($studentClass->EndDate)),
                $billing->taughtLessonsOutsideContract($studentClass)));
            if ($stranded !== [] && (string) ($mapped['ScheduleMode'] ?? $oldScheduleMode) === 'date') {
                $this->auditEditBlocked($studentClass, 'contract_dates_strand_lessons', 422);
                return response()->json([
                    'message' => sprintf('這份合約已上過 %s 的課，合約日期必須包含這些日期。要開新一期請用「續報」。沒有修改任何資料。',
                        implode('、', array_map(fn (string $d) => Carbon::parse($d)->format('n/j'), $stranded))),
                    'code' => 'contract_dates_strand_lessons', 'lesson_dates' => $stranded,
                ], 422);
            }
        }

        // In-app #464: checked on the saved end state (after any session rebuild) inside the update transaction.
        $guardContractDates = (string) ($mapped['ScheduleMode'] ?? $oldScheduleMode) === 'date'
            && ($oldScheduleMode !== 'date'
                || ($newStart !== null && $newStart !== $dateOf($studentClass->StartDate))
                || ($newEnd !== null && $newEnd !== $dateOf($studentClass->EndDate)));

        if (array_key_exists('rate_unit', $mapped)) {
            $rateUnit = strtolower(trim((string) $mapped['rate_unit']));
            if (!in_array($rateUnit, ['session', 'hour'], true)) {
                return response()->json([
                    'message' => 'Invalid rate unit',
                    'errors' => ['rate_unit' => ['rate_unit 必須是 session 或 hour。']],
                ], 422);
            }
            $mapped['rate_unit'] = $rateUnit;
        }
        if (array_key_exists('scheduling_policy', $mapped)
            && !in_array($mapped['scheduling_policy'], ['auto_recurrence', ManualSessionBookingService::POLICY], true)
        ) {
            return response()->json(['message' => 'Invalid scheduling policy'], 422);
        }
        $effectivePolicy = (string) ($mapped['scheduling_policy'] ?? ($studentClass->scheduling_policy ?? 'auto_recurrence'));
        $effectiveScheduleMode = (string) ($mapped['ScheduleMode'] ?? ($studentClass->ScheduleMode ?? 'count'));
        if ($effectivePolicy === ManualSessionBookingService::POLICY
            && $effectiveScheduleMode !== 'count'
        ) {
            return response()->json([
                'message' => 'Manual occurrence scheduling requires a session course',
            ], 422);
        }
        $scheduleSlotsForRebuild = is_array($mapped['ScheduleSlots'] ?? null) ? $mapped['ScheduleSlots'] : [];

        if (array_key_exists('Memo', $mapped) && is_string($mapped['Memo'])) {
            $memoMax = StudentClass::MEMO_MAX_LENGTH;
            if (mb_strlen($mapped['Memo']) > $memoMax) {
                return response()->json([
                    'message' => "備註太長，請刪到 {$memoMax} 字以內再存。",
                    'code' => 'memo_too_long',
                ], 422);
            }
        }

        // Remove ScheduleSlots and ID references to prevent overwriting critical relationships
        unset($mapped['ScheduleSlots'], $mapped['StudentID'], $mapped['GradeID'], $mapped['by1']);

        // Past lessons are history: a subject change mid-contract must go through
        // the split (轉課) flow, otherwise taught sessions would be relabelled.
        $taughtSubjectChange = array_key_exists('SubjectID', $mapped)
            && (int) $mapped['SubjectID'] !== (int) $studentClass->getAttribute('SubjectID')
            && $this->subjectLabelForGuard((int) $mapped['SubjectID']) !== $this->subjectLabelForGuard((int) $studentClass->getAttribute('SubjectID'))
            && $this->courseHasPastOrTaughtSessions((int) $studentClass->getKey());
        // in-app #637: a trial is one lesson, so a wrong subject there is a typo and 轉課 cannot fix a finished
        // trial. The correction is allowed and audited below; every other contract still goes through 轉課.
        // Trial before and after this request, and a one-lesson contract: relabelling a regular contract as a trial
        // in the same save, or a multi-lesson contract, does not open the exemption.
        $isTrial = static fn ($type): bool => strtolower(trim((string) $type)) === 'trial';
        $trialSubjectCorrection = $taughtSubjectChange
            && $isTrial($studentClass->getAttribute('ClassType'))
            && (!array_key_exists('ClassType', $mapped) || $isTrial($mapped['ClassType']))
            && max((int) $studentClass->getAttribute('SessionCount'), (int) ($mapped['SessionCount'] ?? 0)) <= 1;
        if ($taughtSubjectChange && !$trialSubjectCorrection) {
            $this->auditEditBlocked($studentClass, 'subject_change_requires_transfer', 422);
            return $this->withTransferHint(response()->json([
                'message' => '此課程已有上過的堂次，直接改科目會讓過去的堂次也變成新科目。'
                    . '請改用「轉課／合約拆分」：舊合約保留已上堂次，剩餘堂數轉到新科目的新合約。',
                'code' => 'subject_change_requires_transfer',
                'suggested_actions' => ['split_contract'],
            ], 422), $studentClass, $mapped, $scheduleSlotsForRebuild);
        }
        $teacherEffectiveDate = $request->validate([
            'teacher_effective_date' => ['bail', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ], [
            'teacher_effective_date.date_format' => '請選擇有效的新老師生效日。',
            'teacher_effective_date.before_or_equal' => '新老師的生效日只能選今天或更早。若要更換未來某一堂的老師，請到該堂選「調課或換老師」。',
        ])['teacher_effective_date'] ?? null;

        if ($studentClass->isPartOfPackage()) {
            unset($mapped['RemainingSessions']);
        }

        // in-app #426: a trial target class type is accepted only on a trial course.
        $resultingClassType = (string) ($mapped['ClassType'] ?? $studentClass->getAttribute('ClassType') ?: 'one_on_one');
        $trialTarget = $mapped['trial_target_class_type'] ?? null;
        if ($trialTarget !== null && ($resultingClassType !== 'trial' || !in_array($trialTarget, StudentClass::TRIAL_TARGET_CLASS_TYPES, true))) {
            return response()->json([
                'message' => '試聽班型只能用於試聽課程，且須為一對一、一對二或一對三。',
                'code' => 'invalid_trial_target_class_type',
            ], 422);
        }
        if ($resultingClassType !== 'trial' && $studentClass->getAttribute('trial_target_class_type') !== null) {
            $mapped['trial_target_class_type'] = null;
        }

        // RFC non-standard duration: validate + guard the billing contract fields.
        if ($contractError = $this->guardBillingContractUpdate($studentClass, $mapped)) {
            return $this->withTransferHint($contractError, $studentClass, $mapped, $scheduleSlotsForRebuild);
        }

        $campusSchedule = app(TeachingCampusScheduleService::class);
        $reservedTeachers = $request->has('teaching_campus_id') ? $campusSchedule->teacherIdsForTransfer($studentClass, $mapped) : [];
        try {
        [$sessionSync, $billingModeConversion, $earlyResponse] = DB::transaction(function () use (
            &$studentClass,
            $mapped,
            $reservedTeachers,
            $campusSchedule,
            $role,
            $campusIds,
            $oldScheduleMode,
            $request,
            $rawInput,
            $scheduleSlotsForRebuild,
            $teacherEffectiveDate,
            $guardContractDates,
            $dateOf,
            $trialSubjectCorrection
        ) {
        // Enrollment & package writers acquire teacher/room locks in id order before StudentClass.
        if ($reservedTeachers) {
            DB::table('User')->whereIn('id', $reservedTeachers)->orderBy('id')->lockForUpdate()->pluck('id');
        }
        $needsRoomLock = $request->has('teaching_campus_id') || ContractSessionSchedule::scheduleFieldsPresentInMapped($mapped)
            || array_key_exists('trial_target_class_type', $mapped) || array_key_exists('room_id', $mapped);
        $preRoomId = (int) (array_key_exists('room_id', $mapped) ? $mapped['room_id'] : $studentClass->room_id) ?: null;
        if ($preRoomId && $needsRoomLock) {
            $this->scheduleGuardService->lockRoomForBooking($preRoomId);
        }
        // Lock course before the teacher-change branch's first plain read can pin an old RR view.
        // Wrapped in DeadlockRetry::ATTEMPTS together with validateUpcomingLessons() current-read locks.
        $lockedCourse = StudentClass::query()->whereKey($studentClass->getKey())->lockForUpdate()->firstOrFail();
        if ($refusal = $this->closedCourseEditRefusal($lockedCourse, $mapped)) { // again on the locked row: a close may have landed since
            return [[], null, $refusal];
        }
        // A rolled-back attempt may already have marked the edited Eloquent attributes clean.
        $studentClass = clone $lockedCourse;
        $previousStartDate = ContractSessionSchedule::normalizeDateString($lockedCourse->StartDate);
        $previousScheduleSlots = ContractSessionSchedule::resolveScheduleSlotsForRebuild($lockedCourse);
        $previousRecurringSlots = ContractSessionSchedule::recurringSlotsFor($previousScheduleSlots, $lockedCourse);
        $newRoomId = (int) (array_key_exists('room_id', $mapped) ? $mapped['room_id'] : $lockedCourse->room_id) ?: null;
        $roomChanged = (int) $newRoomId !== (int) $lockedCourse->room_id;
        $takesRoom = $roomChanged && $newRoomId !== null;
        if ($newRoomId && $newRoomId !== $preRoomId && ($takesRoom || $needsRoomLock)) {
            $this->scheduleGuardService->lockRoomForBooking($newRoomId);
        }

        // #5776: the teaching campus (NULL = the student's campus). Only a partner of the student's campus; the
        // teacher and room must then belong to it. NULL and unchanged = every check below runs as before.
        $billingCampusId = (int) (DB::table('Student')->where('id', (int) $studentClass->getAttribute('StudentID'))->value('CampusID') ?? 0);
        $oldTeachingCampusId = (int) ($studentClass->getAttribute('teaching_campus_id') ?? 0) ?: null;
        $newTeachingCampusId = $oldTeachingCampusId;
        if ($request->has('teaching_campus_id')) {
            [$newTeachingCampusId, $teachingRefusal] = TeachingCampus::requested($request->input('teaching_campus_id'), $billingCampusId, $role);
            if ($teachingRefusal !== null) {
                return [[], null, response()->json(['message' => $teachingRefusal, 'code' => 'teaching_campus_refused',
                    'errors' => ['teaching_campus_id' => [$teachingRefusal]]], 422)];
            }
        }
        $teachingCampusChanged = $newTeachingCampusId !== $oldTeachingCampusId;
        $teachingCampusRules = $newTeachingCampusId !== null || $teachingCampusChanged;
        $effectiveTeachingCampusId = $newTeachingCampusId ?? $billingCampusId;

        if (!$teachingCampusRules && !empty($campusIds) && !empty($mapped['room_id'])) {
            $roomCampusId = DB::table('rooms')->where('id', (int) $mapped['room_id'])->value('campus_id');
            if ($roomCampusId !== null && !in_array((int) $roomCampusId, array_merge($campusIds, TeachingCampus::sameSiteIds($billingCampusId)), true)) { // #5855: the student's site shares rooms
                return [[], null, response()->json(['message' => '所選教室不屬於您可存取的分校'], 422)];
            }
        }
        if ($teachingCampusRules) {
            $teacherChanged = array_key_exists('TeacherID', $mapped)
                && (int) ($mapped['TeacherID'] ?? 0) !== (int) ($studentClass->getAttribute('TeacherID') ?? 0);
            // A kept teaching campus whose partner pair was removed since: no new teacher or room on it.
            if (($roomChanged || $teacherChanged) && $newTeachingCampusId !== null
                && !TeachingCampus::arePartners($billingCampusId, $newTeachingCampusId)) {
                $pairRefusal = '這個分校已不是學生所屬分校的合作分校，不能再換老師或教室。沒有變更任何資料。';

                return [[], null, response()->json(['message' => $pairRefusal, 'code' => 'teaching_campus_refused',
                    'errors' => ['teaching_campus_id' => [$pairRefusal]]], 422)];
            }
            if (($roomChanged || $teachingCampusChanged)
                && ($roomRefusal = TeachingCampus::roomRefusal($newRoomId, $effectiveTeachingCampusId))) {
                return [[], null, response()->json(['message' => $roomRefusal, 'code' => 'teaching_campus_room_mismatch',
                    'errors' => ['room_id' => [$roomRefusal]]], 422)];
            }
        }

        $oldTeacherSnapshot = (int) ($studentClass->TeacherID ?? 0);

        // Course edits are another authoritative scheduling writer. Validate
        // the resulting recurring slots before mutating StudentClass; otherwise
        // a teacher/time edit can create the same one-on-one + shared-class
        // over-capacity state as a new enrollment (#253).
        $scheduleFieldsPresent = ContractSessionSchedule::scheduleFieldsPresentInMapped($mapped);
        $newTeacherId = array_key_exists('TeacherID', $mapped)
            ? (int) $mapped['TeacherID']
            : $oldTeacherSnapshot;
        $newClassType = (string) ($mapped['ClassType'] ?? $studentClass->getAttribute('ClassType') ?: 'one_on_one');
        // in-app #489 (#441 again): a course id once landed in TeacherID and was pinned onto past lessons as their teacher.
        // Same rule as the schedule writers: a teacher of a campus the caller manages (super_admin: any campus binding).
        $callerCampusIds = $request->attributes->get('auth_role') === 'super_admin' ? [] : (array) $request->attributes->get('auth_campus_ids', []);
        if ($teachingCampusRules) {
            // #5776: a cross-campus course's teacher belongs to the teaching campus, not to the caller's campuses.
            if (($newTeacherId !== $oldTeacherSnapshot || $teachingCampusChanged)
                && ($teacherRefusal = TeachingCampus::teacherRefusal($newTeacherId, $effectiveTeachingCampusId))) {
                return [[], null, response()->json(['message' => $teacherRefusal, 'code' => 'teaching_campus_teacher_not_bound',
                    'errors' => ['TeacherID' => [$teacherRefusal]]], 422)];
            }
        } elseif ($newTeacherId !== $oldTeacherSnapshot && ($refusal = app(\App\Services\SubstituteService::class)
            ->assignableTeacherRefusal($newTeacherId, $oldTeacherSnapshot, array_map('intval', $callerCampusIds)))) {
            return [[], null, response()->json(['message' => '所選老師不是您管理分校的老師，不能設成這門課的老師。沒有變更任何資料。', 'code' => $refusal['code']], 422)];
        }

        // in-app #426: a trial's target class type decides its slot rule, so changing it re-checks capacity.
        $oldTrialTarget = $studentClass->getAttribute('trial_target_class_type');
        $newTrialTarget = array_key_exists('trial_target_class_type', $mapped) ? $mapped['trial_target_class_type'] : $oldTrialTarget;
        $trialTargetChanged = $newClassType === 'trial' && $newTrialTarget !== $oldTrialTarget;

        if ($newTeacherId > 0 && $effectiveTeachingCampusId > 0) {
            $recurringWeekdays = [];
            $checkWeeklySlots = $scheduleFieldsPresent || $trialTargetChanged;
            if ($checkWeeklySlots || $teachingCampusChanged || $takesRoom) {
                $candidate = clone $studentClass;
                $candidate->fill($mapped);
                $slots = ContractSessionSchedule::resolveScheduleSlotsForRebuild($candidate, $scheduleSlotsForRebuild);
                $recurringSlots = ContractSessionSchedule::recurringSlotsFor($slots, $candidate);
                $recurringWeekdays = array_values(array_unique(array_column($recurringSlots, 'day_of_week')));
                // An edit that keeps the teacher, class type, room and weekly slots and only
                // narrows (or keeps) the active window adds no seat, so it cannot create an
                // over-capacity state; capacity conflicts from existing occupancy must not block
                // billing-only edits such as switching to 月結 on a full slot (in-app #406).
                $oldRoomId = $studentClass->getAttribute('room_id') ? (int) $studentClass->getAttribute('room_id') : null;
                $oldClassType = (string) ($studentClass->getAttribute('ClassType') ?: 'one_on_one');
                // The stored course must already hold its seat (same rule as
                // StudentClass::applyHoldsTemplateSeat); a used-up count course re-activated
                // as monthly would otherwise skip the check (#4089 review).
                $oldMode = $studentClass->getAttribute('ScheduleMode');
                $oldRemaining = $studentClass->getAttribute('RemainingSessions');
                $oldHoldsSeat = (int) ($studentClass->getAttribute('Stop') ?? 0) === 0
                    && ($oldMode === null || $oldMode !== 'count' || $oldRemaining === null || (int) $oldRemaining > 0);
                $addsNoLoad = $oldHoldsSeat
                    && !$trialTargetChanged
                    && !$teachingCampusChanged
                    && $newTeacherId === $oldTeacherSnapshot
                    && $newClassType === $oldClassType
                    && $newRoomId === $oldRoomId
                    && $this->sameRecurringSlots(
                        ContractSessionSchedule::recurringSlotsFor(ContractSessionSchedule::resolveScheduleSlotsForRebuild($studentClass), $studentClass),
                        $recurringSlots
                    )
                    && $this->activeWindowWithin($studentClass, $candidate);
                $recurringConflicts = $this->scheduleGuardService->validateRecurringCourse([
                    'teacher_id' => $newTeacherId,
                    'class_type' => $newClassType,
                    'trial_target_class_type' => $newTrialTarget,
                    'room_id' => $newRoomId,
                    'branch_id' => $effectiveTeachingCampusId,
                    'slots' => $recurringSlots,
                    'exclude_student_class_id' => (int) $studentClass->getAttribute('ID'),
                    'exclude_student_id' => (int) ($studentClass->getAttribute('StudentID') ?? 0) ?: null,
                    'start_date' => ContractSessionSchedule::normalizeDateString($candidate->getAttribute('StartDate')),
                    'end_date' => $candidate->getAttribute('ScheduleMode') === 'date'
                        ? ContractSessionSchedule::normalizeDateString($candidate->getAttribute('EndDate'))
                        : null,
                    // Same inputs syncFutureScheduledSessionTimes() gets, so the guard predicts its remap (#3502).
                    'contract_sync' => ['slots' => $slots, 'duration' => max(30, (int) ($candidate->getAttribute('SessionDuration') ?? 120))],
                ]);
                if ($takesRoom && !$teachingCampusChanged && !$checkWeeklySlots && $newTeacherId === $oldTeacherSnapshot && $newClassType === $oldClassType) {
                    $recurringConflicts = array_values(array_filter($recurringConflicts, fn ($c) => $c['type'] === 'room_capacity'));
                }
                if ($addsNoLoad) {
                    // No new seat: keep the course's own self-overlap check (a save can still
                    // materialize sessions), but don't block on occupancy that already exists.
                    $recurringConflicts = array_values(array_filter(
                        $recurringConflicts,
                        static fn ($c) => !in_array($c['type'] ?? '', ['teacher_capacity', 'room_capacity', 'cross_campus'], true)
                    ));
                }
                if (!empty($recurringConflicts)) {
                    return [[], null, response()->json([
                        'message' => $recurringConflicts[0]['message'] ?? '新排課時段與老師既有課程衝突或已達人數上限',
                        'code' => 'teacher_schedule_conflict',
                        'conflicts' => $recurringConflicts,
                        'suggested_actions' => $recurringConflicts[0]['suggested_actions'] ?? [],
                    ], 409)];
                }
            }
            if ($newTeacherId !== $oldTeacherSnapshot || $teachingCampusChanged) {
                $willForcePartialRebuild = $request->boolean('force_partial_rebuild', false)
                    && (string) ($mapped['scheduling_policy'] ?? $studentClass->getAttribute('scheduling_policy') ?? 'auto_recurrence') !== ManualSessionBookingService::POLICY;
                $lockedIds = $willForcePartialRebuild && $scheduleFieldsPresent && $recurringWeekdays !== []
                    ? array_keys(ContractSessionSchedule::lockedClassSessionIds((int) $studentClass->getAttribute('ID')))
                    : [];
                $futureSessions = DB::table('ClassSession')->where('StudentClassID', (int) $studentClass->getAttribute('ID'))
                    ->where('Status', 'scheduled')
                    ->whereDate('SessionDate', '>=', Carbon::today()->toDateString())
                    ->when($scheduleFieldsPresent && $recurringWeekdays !== [], fn ($q) => $willForcePartialRebuild
                        ? $q->where(fn ($sub) => $sub->where('IsContractException', 1)
                            ->when($lockedIds !== [], fn ($lockedQuery) => $lockedQuery->orWhereIn('id', $lockedIds)))
                        : $q->where(fn ($sub) => $sub->where('IsContractException', 1)->orWhereNotIn(DB::raw('WEEKDAY(SessionDate) + 1'), $recurringWeekdays)))
                    ->get(['SessionDate', 'StartTime', 'EndTime'])
                    ->map(fn ($session) => [
                        'SessionDate' => $session->SessionDate,
                        'StartTime' => $session->StartTime,
                        'EndTime' => $session->EndTime,
                    ])
                    ->all();
                $teacherConflicts = $this->detectTeacherConflicts(
                    $newTeacherId,
                    $futureSessions,
                    $newClassType,
                    $newRoomId,
                    $effectiveTeachingCampusId,
                    (int) $studentClass->getAttribute('ID'),
                    (int) ($studentClass->getAttribute('StudentID') ?? 0) ?: null
                );
                if (!empty($teacherConflicts)) {
                    return [[], null, response()->json([
                        'message' => $teacherConflicts[0]['message'] ?? '更換的新老師在該時段已有其他課程或已達人數上限',
                        'code' => 'teacher_schedule_conflict',
                        'conflicts' => $teacherConflicts,
                        'suggested_actions' => $teacherConflicts[0]['suggested_actions'] ?? [],
                    ], 409)];
                }
            }
        }

        $oldChargeSnapshot = (int) ($lockedCourse->Charge ?? 0);
        $oldRateSnapshot = (float) ($lockedCourse->Rate ?? 0);
        $oldTotalHoursSnapshot = (int) ($lockedCourse->TotalHours ?? 0);
        $oldSessionCountSnapshot = (int) ($lockedCourse->SessionCount ?? 0);
        $oldRemainingSessionsSnapshot = (int) ($lockedCourse->RemainingSessions ?? 0);
        $oldRateUnitSnapshot = strtolower(trim((string) ($lockedCourse->rate_unit ?? 'session')));
        if (!in_array($oldRateUnitSnapshot, ['session', 'hour'], true)) {
            $oldRateUnitSnapshot = 'session';
        }
        // A deduction may have committed while the edit was waiting for the course mutex.
        if ($contractError = $this->guardBillingContractUpdate($lockedCourse, $mapped)) {
            return [[], null, $this->withTransferHint($contractError, $lockedCourse, $mapped, $scheduleSlotsForRebuild)];
        }

        // TD-076 B2: flag on, pin taught past occurrences (D2 evidence) BEFORE TeacherID moves; replaces the legacy #207 pin below.
        $occurrencePinned = false;
        $pinNewTeacherId = (int) ($mapped['TeacherID'] ?? 0);
        if ($pinNewTeacherId > 0 && $pinNewTeacherId !== $oldTeacherSnapshot && $oldTeacherSnapshot > 0
            && OccurrenceAssignmentService::enabledFor((int) (Student::where('id', $studentClass->StudentID)->value('CampusID') ?? 0))) {
            $pinActor = $request->attributes->get('auth_user');
            ContractTeacherChangeCascade::pinTaughtOccurrencesBeforeContractTeacherChange(
                $studentClass, $pinNewTeacherId, $teacherEffectiveDate, (int) ($pinActor->id ?? 0) ?: null
            );
            $occurrencePinned = true;
        }

        if ($teachingCampusChanged) {
            // Not in $fillable: only this validated writer (and EnrollmentService::store) may set it.
            $studentClass->forceFill(['teaching_campus_id' => $newTeachingCampusId]);
        }
        $studentClass->fill($mapped);
        $retainPastSlots = $scheduleFieldsPresent && FixedWeekdayHistory::recordEdit(
            $lockedCourse, $studentClass, Carbon::today('Asia/Taipei')->toDateString(),
            fn () => $this->buildPackageFallbackDaysMap(StudentClass::where('PackageID', $lockedCourse->PackageID)
                ->where('StudentID', $lockedCourse->StudentID)->orderBy('ID')->get())[(int) $lockedCourse->ID] ?? []
        );
        $studentClass->save();
        $studentClass->refresh();
        $billingModeConversion = null;
        if (array_key_exists('ScheduleMode', $mapped)) {
            $newScheduleMode = (string) ($studentClass->ScheduleMode ?? 'count');
            if ($oldScheduleMode !== $newScheduleMode) {
                $actor = $request->attributes->get('auth_user');
                $billingModeConversion = $this->billingModeConversionArchive->archiveAfterScheduleModeChange(
                    $studentClass,
                    $oldScheduleMode,
                    $newScheduleMode,
                    $actor?->id
                );
            }
        }

        // #1811: manual SessionCount / RemainingSessions edits need who/when/old→new evidence.
        $sessionCountTouched = array_key_exists('SessionCount', $mapped)
            && (int) ($studentClass->SessionCount ?? 0) !== $oldSessionCountSnapshot;
        $remainingTouched = array_key_exists('RemainingSessions', $mapped)
            && (int) ($studentClass->RemainingSessions ?? 0) !== $oldRemainingSessionsSnapshot;
        if ($sessionCountTouched || $remainingTouched) {
            $actor = $request->attributes->get('auth_user');
            $campusId = (int) (optional($studentClass->student)->CampusID ?: 0) ?: null;
            SecurityAuditEvent::append(
                'student_class.session_balance_adjust',
                'success',
                [
                    'actor_type' => 'user',
                    'actor_id' => $actor?->id,
                    'subject_type' => 'student_class',
                    'subject_id' => $studentClass->getKey(),
                    'campus_id' => $campusId,
                ],
                [
                    'old_session_count' => $oldSessionCountSnapshot,
                    'new_session_count' => (int) ($studentClass->SessionCount ?? 0),
                    'old_remaining_sessions' => $oldRemainingSessionsSnapshot,
                    'new_remaining_sessions' => (int) ($studentClass->RemainingSessions ?? 0),
                    'reason_code' => 'manual_update',
                ]
            );
        }

        if ($trialSubjectCorrection) {
            // A manually booked lesson carries its own subject copy; the correction must reach it too.
            // The old subject comes from the locked row, so two corrections in a row each see the other's result.
            DB::table('ClassSession')->where('StudentClassID', $studentClass->getKey())->where('SubjectID', (int) $lockedCourse->getAttribute('SubjectID'))
                ->update(['SubjectID' => (int) $studentClass->SubjectID]);
            SecurityAuditEvent::append('student_class.trial_subject_corrected', 'success', [
                'actor_type' => 'user', 'actor_id' => $request->attributes->get('auth_user')?->id,
                'subject_type' => 'student_class', 'subject_id' => $studentClass->getKey(),
                'campus_id' => (int) (optional($studentClass->student)->CampusID ?: 0) ?: null,
            ], ['reason_code' => 'trial_taught_lesson']);
        }

        if (array_key_exists('TeacherID', $mapped)) {
            $newTeacherId = (int) ($studentClass->TeacherID ?? 0);
            $courseIdForTeacherSync = (int) $studentClass->ID;
            if ($newTeacherId > 0 && $newTeacherId !== $oldTeacherSnapshot) {
                // in-app #207: pin past attended/history to former teacher BEFORE
                // future schedule rows move to the new contract teacher.
                if (!$occurrencePinned) {
                    ContractTeacherChangeCascade::pinPastSessionsToFormerTeacherAfterContractTeacherChange(
                        $courseIdForTeacherSync,
                        $oldTeacherSnapshot,
                        $newTeacherId,
                        $teacherEffectiveDate
                    );
                }
                ContractTeacherChangeCascade::syncFutureScheduleTeachersAfterContractTeacherChange(
                    $courseIdForTeacherSync,
                    $oldTeacherSnapshot,
                    $newTeacherId
                );
            }
            if ($newTeacherId > 0) {
                // in-app #312: drop false #207 pins on untaught past slots so
                // calendar follows the live contract teacher (real substitutes kept).
                // A teacher change made now keeps pins before the effective date.
                ContractTeacherChangeCascade::clearUntaughtPastFalseHistoryPins(
                    $courseIdForTeacherSync,
                    $newTeacherId,
                    $newTeacherId !== $oldTeacherSnapshot ? ($teacherEffectiveDate ?: Carbon::today()->toDateString()) : null
                );
            }
            if ($newTeacherId > 0 && $newTeacherId !== $oldTeacherSnapshot) {
                // in-app #314 Option 2B: after false pins are cleared, align mutable
                // LR ownership to the new contract teacher.
                $actorUser = $request->attributes->get('auth_user');
                $actorId = (int) ($actorUser->id ?? 0);
                if ($actorId <= 0) {
                    $actorId = (int) ($request->attributes->get('auth_teacher_id') ?? 0);
                }
                ContractTeacherChangeCascade::alignMutableLearningRecordTeachersAfterContractTeacherChange(
                    $courseIdForTeacherSync,
                    $oldTeacherSnapshot,
                    $newTeacherId,
                    $actorId,
                    $teacherEffectiveDate ?: Carbon::today()->toDateString()
                );
            }
        }

        if (array_key_exists('paid_at', $rawInput)) {
            $this->syncLatestPaymentDateForCourse($studentClass, $rawInput['paid_at'] ?? null);
        }

        if (array_key_exists('Stop', $mapped) && (int) ($mapped['Stop'] ?? 0) === 1) {
            $this->cancelFutureScheduledSessions($studentClass, null);
            $studentClass->refresh();
        }

        // #798：改單價或堂數時，只有調整過單堂金額（session_charge）才保留舊差額。
        $previousLessonAdjustments = [];
        $unclampedCharge = 0;
        $hourQuantityChanged = $oldScheduleMode === 'count'
            && $this->syncUnbilledHourlyQuantity($studentClass, $mapped, $scheduleSlotsForRebuild);
        if ($hourQuantityChanged || isset($mapped['Rate']) || isset($mapped['SessionCount']) || array_key_exists('rate_unit', $mapped)) {
            $oldBase = $oldRateUnitSnapshot === 'hour'
                ? (int) round($oldRateSnapshot * $oldTotalHoursSnapshot)
                : (int) round($oldRateSnapshot * $oldSessionCountSnapshot);
            $rateUnit = $studentClass->rate_unit ?? 'session';
            $newBase = $studentClass->rateTimesQuantity();
            // #6879: an unchanged hourly form must not reset the precise fee before settle() checks recorded money.
            $sameHourlyTerms = $oldRateSnapshot === (float) $studentClass->Rate && $oldTotalHoursSnapshot === (int) $studentClass->TotalHours
                && $oldSessionCountSnapshot === (int) $studentClass->SessionCount && \App\Services\Billing\HourlyContractHours::governs($lockedCourse)
                && \App\Services\Billing\HourlyContractHours::governs($studentClass);
            if ($newBase > 0 && $lockedCourse->ScheduleMode === 'count' && $studentClass->ScheduleMode === 'count'
                && $oldRateUnitSnapshot === 'hour' && $rateUnit === 'hour' && $oldRateSnapshot > 0
                && (float) $studentClass->Rate > 0 && $oldRateSnapshot !== (float) $studentClass->Rate) {
                $previousLessonAdjustments = app(StudentClassPricingService::class)->scheduledHourlyAdjustments($lockedCourse);
                $unclampedCharge = $newBase + $oldChargeSnapshot - $oldBase;
            }
            $newCharge = !$sameHourlyTerms && $previousLessonAdjustments === []
                ? StudentClass::chargeAfterChange((int) $studentClass->getKey(), $oldChargeSnapshot, $oldBase, $newBase, $lockedCourse)
                : null;
            // in-app #551 (Founder 2026-11-16, choice A): the unit price was changed to 0 on a contract with no money
            // on it yet (not paid, no live bill, no payment report, not a shared-package member): the fee follows to 0,
            // as amount = price x quantity does everywhere else. With money on it the fee stays; that is a correction.
            if ($newCharge === null && isset($mapped['Rate']) && $oldRateSnapshot > 0 && (float) $studentClass->Rate <= 0 && $oldChargeSnapshot > 0
                // Money evidence as it was under the lock (an edit cannot un-pay and zero the fee in one request), incl. the legacy columns.
                && (int) ($lockedCourse->Paid ?? 0) !== 1 && (int) ($lockedCourse->Pay ?? 0) <= 0 && empty($lockedCourse->PayDate)
                && (int) ($studentClass->Paid ?? 0) !== 1 && !$studentClass->isPartOfPackage()
                && !Invoice::courseHasLiveBill((int) $studentClass->getKey())
                // A bill can name the course only on a line (package / sibling bills): that is a bill too.
                && !Invoice::query()->scopes('notVoided')->whereIn('id', InvoiceItem::query()->where('StudentClassID', (int) $studentClass->getKey())->select('InvoiceID'))->exists()
                && !\App\Models\PaymentReport::query()->where('StudentClassID', (int) $studentClass->getKey())->whereIn('status', ['pending', 'confirmed'])->exists()) {
                $newCharge = 0;
            }
            if ($newCharge !== null) {
                $studentClass->update(['Charge' => $newCharge]);
                $studentClass->refresh();
            }
        }

        $finishCourseEdit = function () use ($studentClass, $teachingCampusChanged, $takesRoom, $campusSchedule, $reservedTeachers, $guardContractDates, $dateOf, $previousLessonAdjustments, $unclampedCharge): void {
            if ($teachingCampusChanged || $takesRoom) {
                $campusSchedule->validateUpcomingLessons($studentClass, $reservedTeachers, $teachingCampusChanged);
            }
            if ($guardContractDates) {
                $studentClass->refresh();
                $effStart = $dateOf($studentClass->StartDate);
                $effEnd = $dateOf($studentClass->EndDate);
                $outside = $effStart && $effEnd ? ClassSession::query()->where('StudentClassID', $studentClass->ID)->whereRaw("LOWER(RTRIM(Status)) = 'scheduled'")
                    ->where(fn ($q) => $q->whereDate('SessionDate', '<', $effStart)->orWhereDate('SessionDate', '>', $effEnd))
                    ->pluck('SessionDate')->map(fn ($d) => substr((string) $d, 0, 10))->unique()->sort()->values()->all() : [];
                if ($outside !== []) {
                    $fmt = fn (string $d) => Carbon::parse($d)->format('n/j');
                    $after = array_values(array_filter($outside, fn (string $d) => $d > $effEnd));
                    throw new \App\Exceptions\ContractDatesExcludeLessonsException($outside, $after !== []
                            ? sprintf('月結合約的結束日 %s 之後還有 %s 的課。請把結束日改到最後一堂（%s）或之後，或先取消這些堂次。沒有修改任何資料。',
                                $fmt($effEnd), implode('、', array_map($fmt, $after)), $fmt(end($after)))
                            : sprintf('月結合約的開始日 %s 之前還有 %s 的課。請把開始日改到第一堂（%s）或之前，或先取消這些堂次。沒有修改任何資料。',
                                $fmt($effStart), implode('、', array_map($fmt, $outside)), $fmt($outside[0])),
                    );
                }
            }
            if ($previousLessonAdjustments !== []) {
                $charge = app(StudentClassPricingService::class)->applyScheduledHourlyPrices($studentClass, $previousLessonAdjustments, $unclampedCharge);
                $studentClass->update(['Charge' => $charge]);
            }
            // #6879: last, once the lessons are final: an hourly count contract is priced on the hours of its lessons.
            app(\App\Services\Billing\HourlyContractHours::class)->settleAndRefresh($studentClass);
        };

        // 若 SessionCount 被縮減，取消超出新堂數的 scheduled 堂次；若增加，補建新堂次。
        // 如果堂數未變但只是調整固定時段，先讓後面的 schedule sync 處理，避免互相覆蓋。
        if (array_key_exists('SessionCount', $mapped)
            && (string) ($studentClass->ScheduleMode ?? 'count') === 'count'
        ) {
            $newCount = max(0, (int) ($studentClass->SessionCount ?? 0));
            if ($newCount > 0) {
                $sessionCountChanged = $newCount !== $oldSessionCountSnapshot;
                // A round-trip edit (for example memo/payment metadata) may
                // carry the same SessionCount without changing the schedule.
                // Only an actual count change is allowed to cancel/extend
                // projected sessions; otherwise saving a note can pre-plan new
                // lessons unexpectedly (#231).
                if ($sessionCountChanged) {
                    $this->contractSchedule->cancelExcessScheduledSessions((int) $studentClass->ID, $newCount);
                    if ((string) ($studentClass->scheduling_policy ?? 'auto_recurrence') !== ManualSessionBookingService::POLICY) {
                        $this->contractSchedule->extendSessionsIfNeeded($studentClass, $newCount);
                    }
                }
            }
        }

        // 主任「強制重建未上堂次」：直接執行安全部分重建，不走完整重建流程
        if ($request->boolean('force_partial_rebuild', false)) {
            if ((string) ($studentClass->scheduling_policy ?? 'auto_recurrence') === ManualSessionBookingService::POLICY) {
                $finishCourseEdit(); // returns without syncing
                return [null, null, response()->json(array_merge($studentClass->fresh()->toArray(), [
                    'session_sync' => [
                        'rebuilt' => false,
                        'reason' => 'manual_occurrence_policy',
                    ],
                ]))];
            }
            $slots = ContractSessionSchedule::resolveScheduleSlotsForRebuild($studentClass, $scheduleSlotsForRebuild);
            if (!empty($slots)) {
                $durationMinutes = max(30, (int) ($studentClass->SessionDuration ?? 120));
                $updatedCount = $this->contractSchedule->syncFutureScheduledSessionTimes(
                    (int) $studentClass->ID,
                    $slots,
                    $durationMinutes,
                    $previousScheduleSlots
                );
                if ($newTeacherId !== $oldTeacherSnapshot) {
                    $remaining = DB::table('ClassSession')->where('StudentClassID', (int) $studentClass->ID)
                        ->where('Status', 'scheduled')->whereDate('SessionDate', '>=', Carbon::today()->toDateString())
                        ->get(['SessionDate', 'StartTime', 'EndTime'])->map(fn ($s) => (array) $s)->all();
                    if ($postSyncConflicts = $this->detectTeacherConflicts(
                        $newTeacherId, $remaining, $newClassType, $newRoomId, $effectiveTeachingCampusId,
                        (int) $studentClass->ID, (int) ($studentClass->StudentID ?? 0) ?: null
                    )) {
                        throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                            'message' => $postSyncConflicts[0]['message'] ?? '更換的新老師在該時段已有其他課程或已達人數上限',
                            'code' => 'teacher_schedule_conflict',
                            'conflicts' => $postSyncConflicts,
                            'suggested_actions' => $postSyncConflicts[0]['suggested_actions'] ?? [],
                        ], 409));
                    }
                }
                $finishCourseEdit(); // after the sync: it may remap lessons into the new dates
                return [null, null, response()->json(array_merge($studentClass->fresh()->toArray(), [
                    'session_sync' => [
                        'rebuilt'                 => false,
                        'reason'                  => 'force_partial_rebuild',
                        'updated_future_sessions' => $updatedCount,
                        'reconcile_skipped'       => true,
                    ],
                ]))];
            }
        }

        $sessionSync = $this->maybeRebuildSessionsAfterUpdate(
            $studentClass,
            $previousStartDate,
            $mapped,
            $scheduleSlotsForRebuild,
            (bool) $request->boolean('force_rebuild_if_mismatch', false),
            $previousScheduleSlots,
            $retainPastSlots
                || ($newTeacherId === $oldTeacherSnapshot && $request->boolean('force_rebuild_if_mismatch'))
        );

        // When the request explicitly carries fixed schedule fields, those
        // fields are the contract source of truth. Future ClassSession rows may
        // be sparse near the end of a course (e.g. only one Wednesday remains),
        // so reverse-reconciling from them would erase newly edited weekdays.
        // Pricing depends on the stored weekday durations even when every remaining
        // lesson on a weekday is an exception and cannot reconstruct that standard.
        $preserveHourlyPriceSchedule = (isset($mapped['Rate']) || $sessionCountTouched || isset($mapped['rate_unit']))
            && $studentClass->rate_unit === 'hour' && $studentClass->ScheduleMode === 'count'
            && ContractSessionSchedule::resolveScheduleSlotsForRebuild($lockedCourse) !== [];
        if ($scheduleFieldsPresent) {
            $unalignedFuture = $this->contractSchedule->countUnalignedFutureContractSessions($studentClass);
            $sessionSync['unaligned_future_sessions'] = $unalignedFuture;
            if ($unalignedFuture > 0) {
                $sessionSync['reconcile_skipped'] = true;
                $sessionSync['warning'] = "固定時段已儲存，但仍有 {$unalignedFuture} 筆未來堂次與新時段不同。請在堂次列表確認狀態。";
            } elseif (($sessionSync['reason'] ?? '') === 'history_exists'
                && !$this->sameRecurringSlots(
                    $previousRecurringSlots,
                    ContractSessionSchedule::recurringSlotsFor(ContractSessionSchedule::resolveScheduleSlotsForRebuild($studentClass), $studentClass)
                )
            ) {
                // #4435: zero rows moved is not a lock. Re-sending an unchanged
                // slot (e.g. a 堂數制→月結 switch) moves nothing and leaves
                // nothing behind, so it is skipped above. When the slots did
                // change, warn only for upcoming lessons whose status kept them
                // off the saved slots.
                $statusLockedFuture = $this->contractSchedule->countStatusLockedFutureContractSessions($studentClass);
                if ($statusLockedFuture > 0) {
                    $sessionSync['status_locked_future_sessions'] = $statusLockedFuture;
                    $sessionSync['reconcile_skipped'] = true;
                    $sessionSync['warning'] = "有 {$statusLockedFuture} 筆未來堂次因狀態鎖定未更新時間，課程主檔已儲存新時段但這些堂次仍為舊時段，請檢查堂次狀態。";
                }
            }
        } elseif (!$preserveHourlyPriceSchedule && (string) ($studentClass->scheduling_policy ?? 'auto_recurrence') !== ManualSessionBookingService::POLICY) {
            $this->contractSchedule->reconcileWeekTimeFieldsFromSessions($studentClass);
        }

        // in-app #512: a rebuild just planned exactly SessionCount lessons (sliced); topping up by date range here would
        // add the period's extra weekday (4 bought, 5 Sundays). Every other edit (e.g. extending EndDate) still tops up.
        $monthlySessionSync = !empty($sessionSync['rebuilt'])
            ? ['created_sessions' => 0, 'reason' => 'rebuilt_to_session_count']
            : $this->contractSchedule->ensureMonthlyFutureScheduledSessions(
                $studentClass, $scheduleSlotsForRebuild, ($sessionSync['reason'] ?? '') === 'past_schedule_preserved'
            );
        if (($monthlySessionSync['created_sessions'] ?? 0) > 0) {
            $sessionSync['monthly_future_sessions_created'] = (int) $monthlySessionSync['created_sessions'];
        }

        $finishCourseEdit();
        return [$sessionSync, $billingModeConversion, null];
        }, DeadlockRetry::ATTEMPTS);
        } catch (\App\Exceptions\ContractDatesExcludeLessonsException $e) {
            $this->auditEditBlocked($studentClass, 'contract_dates_exclude_scheduled_lessons', 422);
            return response()->json(['message' => $e->getMessage(), 'code' => 'contract_dates_exclude_scheduled_lessons', 'lesson_dates' => $e->lessonDates], 422);
        }

        if ($earlyResponse !== null) {
            return $earlyResponse;
        }

        $payload = $studentClass->toArray();
        $payload['session_sync'] = $sessionSync;
        if ($billingModeConversion !== null) {
            $payload['billing_mode_conversion'] = $billingModeConversion;
        }

        $gradeId = (int) ($studentClass->GradeID ?? Student::where('id', $studentClass->StudentID)->value('ClassID') ?? 0);
        $scopeResult = TeacherScopeService::check(
            (int) $studentClass->TeacherID,
            (int) $studentClass->SubjectID,
            $gradeId ?: null
        );
        if (!empty($scopeResult['warnings'])) {
            $payload['scope_warning'] = implode(' ', $scopeResult['warnings']);
        }
        // #5930 (b), Founder 2026-12-06: a fee edit never reprices an issued bill. When this edit leaves the course's live bill
        // at another amount and 更正帳單 can fix it, say so now instead of letting staff find it later (course 5197 was closed for it).
        // Same test as the close hold (#5931): only when 更正帳單's own preview would accept this bill (no lock, no write).
        if ((int) ($studentClass->Charge ?? 0) !== $chargeBeforeEdit
            && ($billId = \App\Services\Billing\BillCorrection::correctableInvoiceId((int) $studentClass->ID)) !== null
            && app(\App\Services\Billing\BillCorrection::class)->preview($billId, ['new_total' => (int) $studentClass->Charge, 'reason' => ''],
                ['id' => 0, 'role' => 'super_admin', 'campus_ids' => []])['status'] === 200) {
            $billTotal = (int) Invoice::query()->whereKey($billId)->value('TotalAmount');
            $payload['bill_behind_fee'] = [
                'invoice_id' => $billId,
                'bill_total' => $billTotal,
                'fee' => (int) $studentClass->Charge,
                'message' => sprintf('學費改成 NT$%d 了，但這門課已經開的帳單還是 NT$%d，帳單不會自己跟著改。要讓帳單變成新學費，請到學生帳務按「更正帳單」。',
                    (int) $studentClass->Charge, $billTotal),
            ];
        }

        return response()->json($payload);
    }

    /**
     * POST /api/v1/student-classes/sync
     * Accepts an array of Supabase courses and upserts them into MySQL so that
     * LearningRecord deduction and dashboard queries can work with matching IDs.
     */
    public function sync(Request $request)
    {
        return response()->json([
            'message' => 'Legacy schedule sync retired. Use POST /api/v1/class-sessions/batch with explicit dates.',
            'code' => 'legacy_schedule_sync_retired',
        ], 410);

        $courses = $request->input('courses', []);
        if (!is_array($courses) || empty($courses)) {
            return response()->json(['synced' => 0]);
        }

        // Build a per-course exception map from the frontend payload (Supabase schedules).
        // Keys: (string) student_course_id → ['leave' => Set, 'scheduled' => Set]
        $exceptionsByCourse = [];
        foreach ($request->input('exceptions', []) as $ex) {
            $cid = (string) ($ex['student_course_id'] ?? '');
            $sd  = $ex['schedule_date'] ?? null;
            $st  = $ex['status'] ?? null;
            if (!$cid || !$sd || !$st) continue;
            if (!isset($exceptionsByCourse[$cid])) {
                $exceptionsByCourse[$cid] = ['leave' => [], 'scheduled' => []];
            }
            if ($st === 'leave' || $st === 'rescheduled') {
                $exceptionsByCourse[$cid]['leave'][$sd] = true;
            } elseif ($st === 'scheduled') {
                $exceptionsByCourse[$cid]['scheduled'][$sd] = true;
            }
        }

        $subjectMap = [
            'Chinese' => '國文', 'English' => '英文', 'Math' => '數學',
            'Physics' => '物理', 'Chemistry' => '化學', 'Science' => '理化', 'Biology' => '生物', 'Social' => '社會',
        ];

        $synced = 0;
        foreach ($courses as $c) {
            $id = $c['id'] ?? null;
            if ($id === null || $id === '') continue;

            $studentId = $c['student_id'] ?? null;
            $supabaseTeacherId = $c['teacher_id'] ?? null;
            $teacherEmail = $c['teacher_email'] ?? null;
            $teacherId = null;
            if ($teacherEmail) {
                $teacherId = DB::table('User')->where('LoginName', $teacherEmail)->value('id');
            }
            if (!$teacherId && $supabaseTeacherId) {
                $teacherId = DB::table('User')->where('id', $supabaseTeacherId)->value('id');
            }

            $frontendSubject = $c['subject'] ?? 'Math';
            $subjectName = $subjectMap[$frontendSubject] ?? $frontendSubject;
            $subjectId = DB::table('Subject')->where('Subject_Name', 'like', "%{$subjectName}%")->value('id')
                ?? DB::table('BaseData')->where('Name', '課程')->where('Val', 'like', "%{$subjectName}%")->value('id')
                ?? 1;

            $paymentType = $c['payment_type'] ?? 'session';
            $scheduleMode = $paymentType === 'session' ? 'count' : 'date';
            $sessionCount = (int) ($c['sessions_purchased'] ?? 0);
            $remaining = $c['remaining_sessions'] ?? null;
            $startDate = $c['first_class_date'] ?? null;
            $daysOfWeek = $c['days_of_week'] ?? [];
            $classType = $c['class_type'] ?? 'one_on_one';
            $startTime = $c['start_time'] ?? null;

            $weekFields = ['week' => null, 'week1' => null, 'week2' => null, 'week3' => null, 'week4' => null, 'week5' => null, 'week6' => null];
            if (is_array($daysOfWeek) && !empty($daysOfWeek)) {
                $weekFields['week'] = (int) $daysOfWeek[0];
                foreach ($daysOfWeek as $idx => $dow) {
                    if ($idx < 6) $weekFields['week' . ($idx + 1)] = (int) $dow;
                }
            }

            $row = [
                'StudentID' => $studentId,
                'TeacherID' => $teacherId,
                'SubjectID' => $subjectId,
                'ClassType' => $classType,
                'ScheduleMode' => $scheduleMode,
                'SessionCount' => $sessionCount > 0 ? $sessionCount : null,
                'StartDate' => $startDate,
                'time' => $startTime ? substr($startTime, 0, 5) . ':00' : null,
                'MDate' => now(),
                'Stop' => 0,
            ] + $weekFields;

            if ($remaining !== null) {
                $row['RemainingSessions'] = (int) $remaining;
            }

            try {
                $existing = StudentClass::find($id);
                if ($existing) {
                    $updateRow = $row;
                    unset($updateRow['RemainingSessions']);
                    $existing->fill($updateRow);
                    $existing->save();
                } else {
                    $row['ID'] = (int) $id;
                    $row['GradeID'] = 1;
                    $row['Period'] = 4;
                    $row['TotalHours'] = 0;
                    $by1Map = ['one_on_one' => 1, 'one_on_two' => 2, 'one_on_three' => 3, 'tutoring' => 4, 'trial' => 1];
                    $row['by1'] = $by1Map[$classType] ?? 1;
                    if ($remaining !== null) {
                        $row['RemainingSessions'] = (int) $remaining;
                    } elseif ($sessionCount > 0) {
                        $row['RemainingSessions'] = $sessionCount;
                        $row['UsedSessions'] = 0;
                    }
                    DB::statement('SET @old_auto_increment = (SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "StudentClass")');
                    DB::table('StudentClass')->insert($row);
                    $maxId = (int) DB::table('StudentClass')->max('ID');
                    if ($maxId >= (int) $id) {
                        DB::statement('ALTER TABLE StudentClass AUTO_INCREMENT = ' . ($maxId + 1));
                    }
                }
                $synced++;

                // Incrementally create ClassSessions + pending LearningRecords using exceptions from payload
                if ($startDate && $sessionCount > 0 && is_array($daysOfWeek) && !empty($daysOfWeek)) {
                    $intDays = array_map('intval', $daysOfWeek);
                    $courseExceptions = $exceptionsByCourse[(string) $id] ?? ['leave' => [], 'scheduled' => []];
                    $leaveSet = $courseExceptions['leave'];
                    $scheduledSet = $courseExceptions['scheduled'];

                    $dates = ContractSessionSchedule::computeEffectiveSessionDates($startDate, $sessionCount, $intDays, $leaveSet, $scheduledSet);
                    $validDatesSet = array_flip($dates);
                    $today = Carbon::today()->toDateString();
                    $sTime = $startTime ? substr($startTime, 0, 5) : '16:00';
                    $eTime = date('H:i', strtotime($sTime . ' +2 hours'));

                    // Only remove ClassSessions/LRs for explicit leave dates.
                    // Never delete ClassSessions that have approved LRs — they are permanent records.
                    $existingSessions = ClassSession::where('StudentClassID', (int) $id)->get();
                    foreach ($existingSessions as $cs) {
                        $csDate = Carbon::parse($cs->SessionDate)->toDateString();
                        if (!isset($validDatesSet[$csDate]) && isset($leaveSet[$csDate])) {
                            $hasApproved = LearningRecord::where('StudentClassID', (int) $id)
                                ->where('SessionDate', $csDate)
                                ->where('Status', 'approved')
                                ->exists();
                            if (!$hasApproved) {
                                LearningRecord::where('StudentClassID', (int) $id)
                                    ->where('SessionDate', $csDate)
                                    ->where('Status', 'pending')
                                    ->get()->each->delete();
                                $cs->delete();
                            }
                        }
                    }

                    // Remove orphaned pending LRs only for explicit leave dates (not for unknown dates)
                    $allPendingLrDates = LearningRecord::where('StudentClassID', (int) $id)
                        ->where('Status', 'pending')
                        ->pluck('SessionDate')
                        ->map(fn($d) => Carbon::parse($d)->toDateString())
                        ->unique()
                        ->all();
                    foreach ($allPendingLrDates as $lrDate) {
                        if (!isset($validDatesSet[$lrDate]) && isset($leaveSet[$lrDate])) {
                            LearningRecord::where('StudentClassID', (int) $id)
                                ->where('SessionDate', $lrDate)
                                ->where('Status', 'pending')
                                ->get()->each->delete();
                        }
                    }

                    // Fetch existing ClassSession dates after cleanup
                    $existingCsDates = ClassSession::where('StudentClassID', (int) $id)
                        ->pluck('SessionDate')
                        ->map(fn($d) => Carbon::parse($d)->toDateString())
                        ->flip()
                        ->all();

                    foreach ($dates as $sessionDate) {
                        if (isset($existingCsDates[$sessionDate])) continue;
                        $cs = app(ClassSessionMaterializationService::class)->upsertSlot([
                            'StudentClassID' => (int) $id,
                            'SessionDate' => $sessionDate,
                            'StartTime' => $sTime,
                            'EndTime' => $eTime,
                            'Status' => $sessionDate <= $today ? 'completed' : 'scheduled',
                        ])['session'];
                        if ($sessionDate <= $today && $teacherId) {
                            $lrExists = LearningRecord::where('ClassSessionID', $cs->id)
                                ->active()->exists();
                            if (!$lrExists) {
                                LearningRecord::create([
                                    'StudentClassID' => (int) $id,
                                    'ClassSessionID' => $cs->id,
                                    'TeacherID' => (int) $teacherId,
                                    'Subject' => $subjectName,
                                    'Content' => '',
                                    'SessionDate' => $cs->SessionDate,
                                    'StartTime' => $cs->StartTime,
                                    'EndTime' => $cs->EndTime,
                                    'Status' => 'pending',
                                ]);
                            }
                        }
                    }

                    $classForCounters = StudentClass::find((int) $id);
                    if ($classForCounters) {
                        SessionDeductionService::syncCounters($classForCounters);
                    }
                }
            } catch (\Throwable $e) {
                continue;
            }
        }

        return response()->json(['synced' => $synced]);
    }

    /**
     * Correct an unpaid count-based contract after deduction history exists.
     *
     * The ordinary update endpoint deliberately remains locked once history is
     * present. This named endpoint is the auditable exception for a count that
     * was entered incorrectly before collection.
     */
    public function billingCorrection(Request $request, StudentClass $studentClass)
    {
        if ($accessError = $this->authorizeStudentClassAccess($studentClass)) {
            return $accessError;
        }

        $payload = $request->validate([
            'new_session_count' => ['required', 'integer', 'min:1'],
            'new_charge' => ['required', 'integer', 'min:0'],
            'new_end_date' => ['nullable', 'date'],
            'reason' => ['required', 'string', 'max:255'],
            'preview' => ['nullable', 'boolean'],
            'with_schedule' => ['sometimes', 'boolean'],
            'confirmation_token' => ['nullable', 'string', 'size:64'],
        ]);

        if ($marked = $this->freeGiftMarkedRefusal($studentClass, 'billing_correction_free_gift_locked')) {
            return $marked;
        }
        if ((string) ($studentClass->ScheduleMode ?? 'count') === 'date') {
            // A count-mode preview or confirmation must never fall through to the one-step date writer.
            if (!empty($payload['preview']) || !empty($payload['with_schedule']) || isset($payload['confirmation_token'])) {
                return response()->json([
                    'message' => '課程計費方式已變更，請重新整理後再操作。',
                    'code' => 'billing_correction_confirmation_stale',
                ], 409);
            }
            return $this->correctUnpaidDateModeContract($studentClass, $payload);
        }

        $result = app(BillingCorrection::class)->correctCountMode(
            $studentClass, $payload, $request->boolean('preview'),
            request()->attributes->get('auth_user')?->id,
            fn (string $code, int $status) => $this->auditEditBlocked($studentClass, $code, $status)
        );

        return response()->json($result['body'], $result['status']);
    }

    /** #4798: a director marks a 待核對 course 已核對 when nothing is owed and every lesson month has a bill. */
    public function paymentReviewCheck(Request $request, StudentClass $studentClass)
    {
        if ($accessError = $this->authorizeStudentClassAccess($studentClass)) {
            return $accessError;
        }
        $actorId = $request->attributes->get('auth_user')?->id;

        return DB::transaction(function () use ($studentClass, $actorId) {
            $course = StudentClass::lockForUpdate()->findOrFail($studentClass->ID);
            $id = (int) $course->ID;
            $status = app(BillingPayableResolver::class)->courseStatusesByStudentClassIds([$id], [$course])[$id];
            if (($status['status'] ?? null) !== 'review_required') {
                return response()->json(['message' => '這門課目前不在待核對。', 'code' => 'payment_review_not_pending'], 422);
            }
            $periods = collect($status['periods'] ?? []);
            if ($periods->isEmpty() || $status['source'] !== 'invoice' || (int) ($status['uncovered_sessions'] ?? 0) > 0
                || $periods->contains(fn ($p) => ($p['status'] ?? null) === 'review_required')) {
                return response()->json(['message' => '還有上過課的月份沒有帳單，請先開帳單再核對。', 'code' => 'payment_review_check_unbilled'], 409);
            }
            if ((int) $status['outstanding'] > 0) {
                return response()->json(['message' => '這門課還有欠款，收完款才能標記已核對。', 'code' => 'payment_review_check_owed'], 409);
            }
            $course->review_checked_signature = $status['review_signature'];
            if ($course->getAttribute('closed_reason') === 'settled_pending') {
                $course->closed_reason = 'settled'; // mirrors payment confirm
            }
            $course->save();
            $after = app(BillingPayableResolver::class)->courseStatusesByStudentClassIds([$id], [$course->fresh()])[$id];
            if (empty($after['review_checked'])) {
                // e.g. zero-value bills only: the resolver never settles those, so roll back instead of reporting success.
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'message' => '這門課的帳單狀態無法用「已核對」結清，請打開繳費明細處理。', 'code' => 'payment_review_check_not_settleable'], 409));
            }
            SecurityAuditEvent::append('payment_review_checked', 'success', [
                'campus_id' => $studentClass->student?->CampusID, 'actor_type' => 'user', 'actor_id' => $actorId,
                'subject_type' => 'student_class', 'subject_id' => $id,
            ], [
                // Only scalar allow-listed keys survive SecurityAuditEvent::metadata(): reasons as one code string, the signature as reason_hash.
                'reason_code' => implode(',', $status['review_reasons']), 'reason_hash' => $status['review_signature'],
                'row_count' => $periods->pluck('invoice_ids')->flatten()->count(), 'outcome' => 'success',
            ], required: true); // no audit row, no check: the transaction rolls back

            return response()->json(['message' => '已標記為已核對。', 'status' => $after['status'], 'review_checked' => $after['review_checked']]);
        });
    }

    /**
     * Correct an unpaid date-mode contract when a materialized attended session
     * was moved across the monthly boundary. The correction keeps the session
     * row and payment history intact, then synchronizes the contract boundary,
     * count, charge, counters, and any still-open invoice in one transaction.
     */
    private function correctUnpaidDateModeContract(StudentClass $studentClass, array $payload)
    {
        if ($studentClass->isPartOfPackage()) {
            $this->auditEditBlocked($studentClass, 'billing_correction_package_forbidden', 422);
            return response()->json([
                'message' => '共用課程包請使用方案調整流程，不可單獨更正月結課程。',
                'code' => 'billing_correction_package_forbidden',
            ], 422);
        }

        if ((int) ($studentClass->Paid ?? 0) === 1) {
            $this->auditEditBlocked($studentClass, 'billing_correction_paid_locked', 409);
            return response()->json([
                'message' => '此課程已標記收款，請先走帳務更正／作廢流程。',
                'code' => 'billing_correction_paid_locked',
            ], 409);
        }

        $classId = (int) $studentClass->getKey();
        $activePayment = ContractMoneyState::hasActivePayment($classId);
        if ($activePayment) {
            $this->auditEditBlocked($studentClass, 'billing_correction_payment_locked', 409);
            return response()->json([
                'message' => '此課程已有有效收款紀錄，請先至帳務流程作廢或更正帳單。',
                'code' => 'billing_correction_payment_locked',
            ], 409);
        }

        if (PaymentReport::query()
            ->where('StudentClassID', $classId)
            ->whereIn('status', ['pending', 'confirmed'])
            ->exists()) {
            $this->auditEditBlocked($studentClass, 'billing_correction_payment_report_locked', 409);
            return response()->json([
                'message' => '此課程已有待處理或已確認的繳費回報，請先完成或作廢該筆回報。',
                'code' => 'billing_correction_payment_report_locked',
            ], 409);
        }

        $newCount = (int) $payload['new_session_count'];
        $newCharge = (int) $payload['new_charge'];
        $oldCount = (int) ($studentClass->SessionCount ?? 0);
        $oldCharge = (int) ($studentClass->Charge ?? 0);
        $oldEndDate = $studentClass->EndDate ? Carbon::parse($studentClass->EndDate)->toDateString() : null;
        $newEndDate = !empty($payload['new_end_date'])
            ? Carbon::parse($payload['new_end_date'])->toDateString()
            : $oldEndDate;
        $rateUnit = strtolower(trim((string) ($studentClass->rate_unit ?? 'session')));
        $rate = (float) ($studentClass->getAttribute('Rate') ?? 0);
        $expectedCharge = (int) round($rate * $newCount);
        if ($rateUnit !== 'session') {
            $this->auditEditBlocked($studentClass, 'billing_correction_session_rate_only', 422);
            return response()->json([
                'message' => '只有按堂計費課程可以使用此更正流程。',
                'code' => 'billing_correction_session_rate_only',
            ], 422);
        }
        // #4430: Rate 0 × count = 0 passes the charge match, and would rewrite the open bill to an unmarked NT$0 (#3991).
        if ($newCharge === 0) {
            $this->auditEditBlocked($studentClass, 'billing_correction_zero_forbidden', 422);
            return response()->json(BillingCorrection::zeroChargeRefusal(), 422);
        }
        if ($newCharge !== $expectedCharge) {
            $this->auditEditBlocked($studentClass, 'billing_correction_charge_mismatch', 422);
            return response()->json([
                'message' => "更正金額必須等於單堂 {$rate} × {$newCount} 堂 = {$expectedCharge} 元。",
                'code' => 'billing_correction_charge_mismatch',
                'expected_charge' => $expectedCharge,
            ], 422);
        }

        $usageDiagnostic = SessionDeductionService::batchExpectedUsedSessionDiagnostics([$classId])[$classId] ?? [];
        $observedUsed = max(
            (int) ($usageDiagnostic['expected_used'] ?? 0),
            (int) ($usageDiagnostic['uncapped_used'] ?? 0)
        );
        if ($newCount < $observedUsed) {
            $this->auditEditBlocked($studentClass, 'billing_correction_below_observed_usage', 422);
            return response()->json([
                'message' => "更正後堂數（{$newCount}）不可少於已使用 {$observedUsed} 堂；已發生的扣堂紀錄不會被改寫。",
                'code' => 'billing_correction_below_observed_usage',
                'observed_used_sessions' => $observedUsed,
            ], 422);
        }

        $latestBillableDate = ClassSession::query()
            ->where('StudentClassID', $classId)
            ->whereIn('Status', ClassSession::HELD_STATUSES)
            ->max('SessionDate');
        if ($latestBillableDate && $newEndDate && Carbon::parse($newEndDate)->lt(Carbon::parse($latestBillableDate))) {
            $this->auditEditBlocked($studentClass, 'billing_correction_end_before_billable_session', 422);
            return response()->json([
                'message' => '合約結束日不可早於已發生的計費堂次。',
                'code' => 'billing_correction_end_before_billable_session',
                'latest_billable_session_date' => Carbon::parse($latestBillableDate)->toDateString(),
            ], 422);
        }

        $result = DB::transaction(function () use ($classId, $newCount, $newCharge, $newEndDate, $oldCount, $oldCharge, $oldEndDate, $payload, $studentClass, $observedUsed) {
            $locked = StudentClass::query()->where('ID', $classId)->lockForUpdate()->first();
            if (!$locked) {
                abort(404);
            }
            if ($locked->ScheduleMode !== 'date') {
                abort(response()->json([
                    'message' => '課程計費方式已變更，請重新整理後再操作。',
                    'code' => 'billing_correction_confirmation_stale',
                ], 409));
            }
            if ((int) ($locked->Paid ?? 0) === 1) {
                abort(response()->json([
                    'message' => '此課程在處理期間已被標記收款，請重新整理後再操作。',
                    'code' => 'billing_correction_paid_locked',
                ], 409));
            }

            $locked->SessionCount = $newCount;
            $locked->Charge = $newCharge;
            if ($newEndDate !== null) {
                $locked->EndDate = $newEndDate;
            }
            $locked->save();

            $adjustedInvoiceCount = 0;
            $openInvoices = Invoice::query()
                ->where('StudentClassID', $classId)
                ->where(function ($q) {
                    $q->whereNull('Status')->orWhereNotIn('Status', ['void']);
                })
                ->lockForUpdate()
                ->get();
            foreach ($openInvoices as $invoice) {
                if ((int) ($invoice->PaidAmount ?? 0) !== 0) {
                    abort(response()->json([
                        'message' => '此課程已有有效收款紀錄，請先至帳務流程作廢或更正帳單。',
                        'code' => 'billing_correction_payment_locked',
                    ], 409));
                }
                $invoice->TotalAmount = $newCharge;
                $invoice->save();
                InvoiceItem::query()
                    ->where('InvoiceID', $invoice->id)
                    ->where('StudentClassID', $classId)
                    ->update(['Amount' => $newCharge]);
                $adjustedInvoiceCount++;
            }

            SessionDeductionService::recomputeCounters($classId);
            $fresh = $locked->fresh();
            SecurityAuditEvent::append(
                'student_class.billing_contract_correction',
                'success',
                [
                    'campus_id' => $studentClass->student?->CampusID,
                    'actor_type' => 'user',
                    'actor_id' => request()->attributes->get('auth_user')?->id,
                    'subject_type' => 'student_class',
                    'subject_id' => $classId,
                ],
                [
                    'old_session_count' => $oldCount,
                    'new_session_count' => $newCount,
                    'old_charge' => $oldCharge,
                    'new_charge' => $newCharge,
                    'old_end_date' => $oldEndDate,
                    'new_end_date' => $newEndDate,
                    'observed_used_sessions' => $observedUsed,
                    'reason_hash' => hash('sha256', (string) $payload['reason']),
                    'reason_code' => 'date_mode_transfer_billing_reconciliation',
                    'outcome' => 'success',
                ]
            );

            return [
                'student_class_id' => $classId,
                'old_session_count' => $oldCount,
                'new_session_count' => $newCount,
                'old_charge' => $oldCharge,
                'new_charge' => $newCharge,
                'old_end_date' => $oldEndDate,
                'new_end_date' => $newEndDate,
                'observed_used_sessions' => $observedUsed,
                'remaining_sessions' => (int) ($fresh->RemainingSessions ?? 0),
                'payment_status' => 'unpaid',
                'reason' => $payload['reason'],
                'adjusted_invoice_count' => $adjustedInvoiceCount,
            ];
        });

        return response()->json($result);
    }

    /**
     * Correct the stored charge for an unpaid date-mode course after sessions
     * already exist. Date-mode billing is based on billable occurrences, so the
     * count-based billingCorrection() contract cannot safely be reused here.
     * This endpoint deliberately changes no session, ledger, or entitlement
     * fields; it only synchronizes the course charge and its unpaid invoices.
     */
    /** #3991 / #4657: a live 免費／贈送 or 全額折扣 bill must be voided first, or a corrected charge would sit on a bill that refuses payment. */
    private function freeGiftMarkedRefusal(StudentClass $studentClass, string $code): ?\Illuminate\Http\JsonResponse
    {
        if (($label = Invoice::markedZeroBillLabel((int) $studentClass->getKey())) === null) {
            return null;
        }
        $this->auditEditBlocked($studentClass, $code, 409);

        return response()->json(['message' => '此課程有「' . $label . '」帳單，請先在帳務作廢該帳單再更正費用。', 'code' => $code], 409);
    }

    public function chargeCorrection(Request $request, StudentClass $studentClass)
    {
        if ($accessError = $this->authorizeStudentClassAccess($studentClass)) {
            return $accessError;
        }

        $payload = $request->validate([
            'new_charge' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        if ($marked = $this->freeGiftMarkedRefusal($studentClass, 'charge_correction_free_gift_locked')) {
            return $marked;
        }
        // #4017: correcting to NT$0 would rewrite the open bill into an unmarked zero bill, which #3991 forbids.
        if ((int) $payload['new_charge'] === 0) {
            $this->auditEditBlocked($studentClass, 'charge_correction_zero_forbidden', 422);
            return response()->json([
                'message' => '費用不能更正成 0 元，沒有變更任何資料。這張帳單若不該收，請到學生帳務作廢；有設定費用的課程不能改成「免費／贈送」。',
                'code' => 'charge_correction_zero_forbidden',
            ], 422);
        }
        if ((string) ($studentClass->ScheduleMode ?? 'count') !== 'date') {
            $this->auditEditBlocked($studentClass, 'charge_correction_date_mode_only', 422);
            return response()->json([
                'message' => '只有月結（date）課程可以使用費用更正。',
                'code' => 'charge_correction_date_mode_only',
            ], 422);
        }

        if ($studentClass->isPartOfPackage()) {
            $this->auditEditBlocked($studentClass, 'charge_correction_package_forbidden', 422);
            return response()->json([
                'message' => '共用課程包請使用方案調整流程，不可單獨更正課程費用。',
                'code' => 'charge_correction_package_forbidden',
            ], 422);
        }

        if ((int) ($studentClass->Paid ?? 0) === 1) {
            $this->auditEditBlocked($studentClass, 'charge_correction_paid_locked', 409);
            return response()->json([
                'message' => '此課程已標記收款，請先走帳務更正／作廢流程。',
                'code' => 'charge_correction_paid_locked',
            ], 409);
        }

        $classId = (int) $studentClass->getKey();
        $activePayment = ContractMoneyState::hasActivePayment($classId);
        if ($activePayment) {
            $this->auditEditBlocked($studentClass, 'charge_correction_payment_locked', 409);
            return response()->json([
                'message' => '此課程已有有效收款紀錄，請先至帳務流程作廢或更正帳單。',
                'code' => 'charge_correction_payment_locked',
            ], 409);
        }

        if (PaymentReport::query()
            ->where('StudentClassID', $classId)
            ->whereIn('status', ['pending', 'confirmed'])
            ->exists()) {
            $this->auditEditBlocked($studentClass, 'charge_correction_payment_report_locked', 409);
            return response()->json([
                'message' => '此課程已有待處理或已確認的繳費回報，請先完成或作廢該筆回報。',
                'code' => 'charge_correction_payment_report_locked',
            ], 409);
        }

        $newCharge = (int) $payload['new_charge'];
        $oldCharge = (int) ($studentClass->Charge ?? 0);
        $reasonHash = hash('sha256', (string) $payload['reason']);

        $result = DB::transaction(function () use ($classId, $newCharge, $oldCharge, $reasonHash, $payload, $studentClass) {
            $locked = StudentClass::query()->where('ID', $classId)->lockForUpdate()->first();
            if (!$locked) {
                abort(404);
            }
            if ((int) ($locked->Paid ?? 0) === 1) {
                abort(response()->json([
                    'message' => '此課程在處理期間已被標記收款，請重新整理後再操作。',
                    'code' => 'charge_correction_paid_locked',
                ], 409));
            }

            $openInvoices = Invoice::query()
                ->where('StudentClassID', $classId)
                ->where(function ($q) {
                    $q->whereNull('Status')->orWhere('Status', '!=', 'void');
                })
                ->lockForUpdate()
                ->get();
            foreach ($openInvoices as $invoice) {
                if ($invoice->isMarkedFreeGift() || $invoice->isFullDiscount()) { // #4657: re-read under the lock
                    abort(response()->json([
                        'message' => '此課程有「' . Invoice::markedZeroBillLabel($classId) . '」帳單，請先在帳務作廢該帳單再更正費用。',
                        'code' => 'charge_correction_free_gift_locked',
                    ], 409));
                }
                if ((int) ($invoice->PaidAmount ?? 0) !== 0
                    || Payment::query()
                        ->where('InvoiceID', $invoice->id)
                        ->where('Amount', '>', 0)
                        ->where(function ($q) {
                            $q->whereNull('Method')->orWhere('Method', '!=', 'void');
                        })
                        ->exists()) {
                    abort(response()->json([
                        'message' => '此課程已有有效收款紀錄，請先至帳務流程作廢或更正帳單。',
                        'code' => 'charge_correction_payment_locked',
                    ], 409));
                }
                $invoice->TotalAmount = $newCharge;
                $invoice->save();
                InvoiceItem::query()
                    ->where('InvoiceID', $invoice->id)
                    ->where('StudentClassID', $classId)
                    ->update(['Amount' => $newCharge]);
            }

            $locked->Charge = $newCharge;
            $locked->save();

            $actor = request()->attributes->get('auth_user');
            SecurityAuditEvent::append(
                'student_class.date_mode_charge_correction',
                'success',
                [
                    'campus_id' => $studentClass->student?->CampusID,
                    'actor_type' => 'user',
                    'actor_id' => $actor?->id,
                    'subject_type' => 'student_class',
                    'subject_id' => $classId,
                ],
                [
                    'old_charge' => $oldCharge,
                    'new_charge' => $newCharge,
                    'reason_hash' => $reasonHash,
                    'reason_code' => 'unpaid_date_mode_charge_correction',
                    'outcome' => 'success',
                ]
            );

            $fresh = $locked->fresh();
            return [
                'student_class_id' => $classId,
                'old_charge' => $oldCharge,
                'new_charge' => $newCharge,
                'used_sessions' => (int) ($fresh->UsedSessions ?? 0),
                'remaining_sessions' => (int) ($fresh->RemainingSessions ?? 0),
                'payment_status' => 'unpaid',
                'reason' => $payload['reason'],
                'adjusted_invoice_count' => $openInvoices->count(),
            ];
        });

        return response()->json($result);
    }

    /** Shared validation; any of subject/teacher/slots switches split-contract to 轉課 (cutover by start_date). */
    private function validateSplitRequest(Request $request, bool $withReason): array
    {
        $isTransfer = $request->filled('subject_id') || $request->filled('subject')
            || $request->filled('teacher_id') || $request->filled('slots');
        $data = $request->validate([
            'session_ids' => [$isTransfer ? 'nullable' : 'required', 'array', $isTransfer ? 'min:0' : 'min:1', 'max:100'],
            'session_ids.*' => ['integer'],
            'start_date' => ['required', 'date'],
            'reason' => [$withReason ? 'required' : 'nullable', 'string', 'max:255'],
            'subject_id' => ['nullable', 'integer', 'exists:Subject,id'],
            'subject' => ['nullable', 'string', 'max:64'],
            'teacher_id' => ['nullable', 'integer', 'exists:User,id'],
            'slots' => ['nullable', 'array', 'min:1', 'max:6'],
            'slots.*.weekday' => ['required_with:slots', 'integer', 'between:1,7'],
            'slots.*.time' => ['required_with:slots', 'date_format:H:i'],
            'slots.*.duration_minutes' => ['required_with:slots', 'integer', 'between:30,480'],
        ]);
        if (empty($data['subject_id']) && !empty($data['subject'])) {
            $data['subject_id'] = FrontendSubjectIdResolver::resolve((string) $data['subject'])
                ?? abort(response()->json(['message' => '找不到指定的科目。', 'code' => 'transfer_subject_unknown'], 422));
        }
        $data['is_transfer'] = $isTransfer;

        return $data;
    }

    public function splitContractPreview(Request $request, StudentClass $studentClass)
    {
        if ($accessError = $this->authorizeStudentClassAccess($studentClass)) {
            return $accessError;
        }
        $data = $this->validateSplitRequest($request, false);
        if ($data['is_transfer']) {
            return $this->transferByCutover($studentClass, $data, true);
        }
        return response()->json($this->splitContractPreviewPayload(
            $this->prepareSplitContractPlan($studentClass, $data)
        ));
    }
    public function splitContract(Request $request, StudentClass $studentClass)
    {
        if ($accessError = $this->authorizeStudentClassAccess($studentClass)) {
            return $accessError;
        }
        $data = $this->validateSplitRequest($request, true);
        if ($data['is_transfer']) {
            return $this->transferByCutover($studentClass, $data, false);
        }
        return DB::transaction(function () use ($studentClass, $data) {
            $source = StudentClass::query()->where('ID', $studentClass->getAttribute('ID'))
                ->lockForUpdate()
                ->first();
            if (!$source) { abort(404); }
            $plan = $this->prepareSplitContractPlan($source, $data, true);
            $duplicate = app(ContractRenewal::class)->findDuplicatePurchaseBatch(
                $source,
                $plan['start_date'],
                $plan['new_session_count']
            );
            if ($duplicate !== null) {
                return response()->json([
                    'message' => '偵測到相同學生、科目、開課日與堂數的既有批次，請先確認是否已拆分過。',
                    'code' => 'split_contract_duplicate',
                    'duplicate_course_id' => (int) $duplicate->ID,
                ], 409);
            }
            $newCourse = $this->createStudentClassRecordResilient(
                $this->buildSplitContractPayload($source, $plan)
            );
            $slots = ContractSessionSchedule::resolveScheduleSlotsForRebuild($source);
            if (empty($slots)) {
                $fallbackTime = ContractSessionSchedule::normalizeSessionTime($source->getAttribute('time'), '16:00');
                $slots = [[
                    'weekday' => (int) Carbon::parse($plan['start_date'])->dayOfWeekIso,
                    'time' => substr($fallbackTime, 0, 5),
                    'duration_minutes' => max(30, (int) ($source->getAttribute('SessionDuration') ?? 120)),
                ]];
            }
            $futureSessions = ContractSessionSchedule::buildSessionsForCount(
                (int) $newCourse->getAttribute('ID'),
                $plan['start_date'],
                $plan['future_session_count'],
                $slots,
                max(30, (int) ($source->getAttribute('SessionDuration') ?? 120))
            );
            $lastFutureDate = null;
            foreach ($futureSessions as $sessionData) {
                $upsert = app(ClassSessionMaterializationService::class)->upsertSlot($sessionData);
                $date = $sessionData['SessionDate'] ?? null;
                if ($date !== null && ($lastFutureDate === null || $date > $lastFutureDate)) {
                    $lastFutureDate = $date;
                }
            }
            $selectedSessions = ClassSession::query()
                ->where('StudentClassID', $source->getAttribute('ID'))
                ->whereIn('id', $plan['session_ids'])
                ->lockForUpdate()
                ->get();
            foreach ($selectedSessions as $session) {
                $session->setAttribute('StudentClassID', $newCourse->getAttribute('ID'));
                $session->save();
            }
            LearningRecord::query()->whereIn('ClassSessionID', $plan['session_ids'])
                ->update(['StudentClassID' => $newCourse->getAttribute('ID')]);
            StudentSignIn::query()->whereIn('ClassSessionID', $plan['session_ids'])
                ->update(['StudentClassID' => $newCourse->getAttribute('ID')]);
            $oldSourceCount = (int) ($source->getAttribute('SessionCount') ?? 0);
            $oldSourceCharge = (int) ($source->getAttribute('Charge') ?? 0);
            $source->setAttribute('SessionCount', $plan['source_session_count']);
            $source->setAttribute('Charge', $plan['source_charge']);
            $source->save();
            $adjustedInvoiceCount = 0;
            $openInvoices = Invoice::query()
                ->where('StudentClassID', $source->getAttribute('ID'))
                ->where(function ($query) {
                    $query->whereNull('Status')->orWhere('Status', '!=', 'void');
                })
                ->lockForUpdate()
                ->get();
            foreach ($openInvoices as $invoice) {
                if ((int) ($invoice->PaidAmount ?? 0) !== 0) {
                    abort(response()->json([
                        'message' => '此課程已有有效收款紀錄，請先至帳務流程作廢或更正帳單。',
                        'code' => 'billing_correction_payment_locked',
                    ], 409));
                }
                $invoice->TotalAmount = $plan['source_charge'];
                $invoice->save();
                InvoiceItem::query()
                    ->where('InvoiceID', $invoice->id)
                    ->where('StudentClassID', $source->getAttribute('ID'))
                    ->update(['Amount' => $plan['source_charge']]);
                $adjustedInvoiceCount++;
            }
            $this->contractSchedule->cancelExcessScheduledSessions((int) $source->getAttribute('ID'), $plan['source_session_count']);
            SessionDeductionService::recomputeCounters((int) $source->getAttribute('ID'));
            SessionDeductionService::recomputeCounters((int) $newCourse->getAttribute('ID'));
            $source = $source->fresh();
            $newCourse = $newCourse->fresh();
            if ($lastFutureDate !== null) {
                $newCourse->setAttribute('EndDate', $lastFutureDate);
                $newCourse->save();
                $newCourse->refresh();
            }
            SecurityAuditEvent::append(
                'student_class.contract_split',
                'success',
                [
                    'campus_id' => $source->student?->CampusID,
                    'actor_type' => 'user',
                    'actor_id' => request()->attributes->get('auth_user')?->id,
                    'subject_type' => 'student_class',
                    'subject_id' => (int) $source->getAttribute('ID'),
                ],
                [
                    'old_session_count' => $oldSourceCount,
                    'new_source_session_count' => (int) $source->getAttribute('SessionCount'),
                    'new_contract_session_count' => (int) $newCourse->getAttribute('SessionCount'),
                    'old_charge' => $oldSourceCharge,
                    'new_source_charge' => (int) $source->getAttribute('Charge'),
                    'new_contract_charge' => (int) $newCourse->getAttribute('Charge'),
                    'transferred_session_count' => $plan['selected_session_count'],
                    'reason_hash' => hash('sha256', (string) $data['reason']),
                    'reason_code' => 'unpaid_contract_split',
                    'outcome' => 'success',
                ]
            );
            return response()->json([
                'message' => '合約拆分完成：已搬移堂次、建立新合約並同步更正未收款金額。',
                'adjusted_invoice_count' => $adjustedInvoiceCount,
                'source_course' => [
                    'id' => (int) $source->getAttribute('ID'),
                    'session_count' => (int) $source->getAttribute('SessionCount'),
                    'charge' => (int) $source->getAttribute('Charge'),
                    'remaining_sessions' => (int) ($source->getAttribute('RemainingSessions') ?? 0),
                    'transferred_session_count' => $plan['selected_session_count'],
                ],
                'new_course' => [
                    'id' => (int) $newCourse->getAttribute('ID'),
                    'session_count' => (int) $newCourse->getAttribute('SessionCount'),
                    'charge' => (int) $newCourse->getAttribute('Charge'),
                    'remaining_sessions' => (int) ($newCourse->getAttribute('RemainingSessions') ?? 0),
                    'transferred_session_count' => $plan['selected_session_count'],
                    'future_session_count' => $plan['future_session_count'],
                ],
            ], 201);
        });
    }

    public function confirmPayment(StudentClass $studentClass)
    {
        $auth = $this->authorizeStudentClassAccess($studentClass);
        if ($auth !== null) {
            return $auth;
        }

        if (strtolower(trim((string) ($studentClass->ClassType ?? ''))) === 'tutoring') {
            return response()->json([
                'message' => '輔導課無須繳費，不能確認付款。請先檢查課程帳務資料。',
                'code' => 'tutoring_no_payment_obligation',
            ], 422);
        }

        // Re-read under lock so a concurrent 確認不收 cannot slip between the check and the write.
        return DB::transaction(function () use ($studentClass) {
            $locked = StudentClass::query()->whereKey($studentClass->getKey())->lockForUpdate()->first();
            if (!$locked instanceof StudentClass) {
                return response()->json(['message' => '找不到此課程'], 404);
            }
            if ($refusal = ContractMoneyState::waivedRefusal($locked, '此合約已確認不收，不能標記已繳', 'course_waived')) {
                return $refusal;
            }
            $locked->setAttribute('Paid', 1);
            $locked->setAttribute('PayDate', now()->toDateString());
            $locked->save();

            return response()->json(['message' => '已確認繳費', 'class_id' => $locked->getKey()]);
        });
    }

    /** Founder GO #286: a new zero-obligation tutoring term, never a paid renewal. */
    public function continueTutoring(Request $request, StudentClass $studentClass)
    {
        $data = $request->validate([
            'start_date' => 'required|date|after_or_equal:today',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'sessions' => 'nullable|integer|min:1|max:500',
        ]);
        // No client-supplied identity, price, payment or continuity group is accepted.
        if (array_diff(array_keys($request->all()), ['start_date', 'end_date', 'sessions'])) {
            abort(422, '只可設定下一期的日期與堂數。');
        }

        return DB::transaction(function () use ($request, $studentClass, $data) {
            $source = StudentClass::query()->where('ID', $studentClass->getAttribute('ID'))->lockForUpdate()->first();
            if (!$source instanceof StudentClass) abort(404, '課程不存在。');
            $student = Student::query()->where('id', $source->getAttribute('StudentID'))->lockForUpdate()->first();
            if (!$student instanceof Student) abort(404, '學生不存在。');
            $campusId = (int) $student->getAttribute('CampusID');
            $role = $request->attributes->get('auth_role');
            $campusIds = array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
            if (!in_array($role, ['director', 'admin', 'super_admin'], true)
                || $campusId <= 0 || ($role !== 'super_admin' && !in_array($campusId, $campusIds, true))) {
                abort(403, '無權延續此分校的課程。');
            }
            if (strtolower(trim((string) $source->getAttribute('ClassType'))) !== 'tutoring' || $source->isPartOfPackage()) {
                abort(422, '此功能只適用於非共用方案的輔導課；付費課請使用原續報流程。');
            }

            $member = \App\Models\CourseContractGroupMember::query()->where('student_class_id', $source->getAttribute('ID'))->first();
            $group = $member ? \App\Models\CourseContractGroup::query()->whereKey($member->group_id)->lockForUpdate()->first() : null;
            if ($member && !$group instanceof \App\Models\CourseContractGroup) abort(409, '課程關聯不存在，請先確認。');
            if ($group) {
                $members = $group->activeMembers()->orderBy('sequence')->get();
                if ($member->unlinked_at !== null || !$members->last()
                    || (int) $members->last()->student_class_id !== (int) $source->getAttribute('ID')
                    || $members->contains(fn ($m) => !in_array($m->relation_type, ['original', 'renewal'], true))) {
                    abort(409, '此課程已有下一期或關聯不明確，請從最新一期延續；不會重複建立。');
                }
            }

            $start = Carbon::parse($data['start_date'])->toDateString();
            $sourceEnd = ContractSessionSchedule::normalizeDateString($source->getAttribute('EndDate'));
            $lastSession = ClassSession::query()->where('StudentClassID', $source->getAttribute('ID'))
                ->where('Status', '!=', 'cancelled')->max('SessionDate');
            $lastDate = max($sourceEnd ?: '', ContractSessionSchedule::normalizeDateString($lastSession) ?: '');
            if (!$lastDate || $start <= $lastDate) {
                abort(422, '下一期須在原課程結束日及最後堂次之後；請先確認原課程日期。');
            }
            $mode = (string) ($source->getAttribute('ScheduleMode') ?: 'count');
            if (!in_array($mode, ['count', 'date'], true)
                || ($mode === 'count' && empty($data['sessions']))
                || ($mode === 'date' && empty($data['end_date']))) {
                abort(422, '堂數制請填下一期堂數；期間制請填下一期結束日。');
            }
            if ($mode === 'date' && Carbon::parse($data['end_date'])->gt(Carbon::parse($start)->addYears(2))) {
                abort(422, '下一期期間最多兩年。');
            }
            $slots = ContractSessionSchedule::resolveScheduleSlotsForRebuild($source);
            $policy = $source->getAttribute('scheduling_policy') ?: 'auto_recurrence';
            if (!in_array($policy, ['auto_recurrence', 'manual_occurrence'], true)) {
                abort(422, '原課程排課方式不明，請先確認設定。');
            }
            $manual = $source->getAttribute('scheduling_policy') === 'manual_occurrence';
            if ($manual && $mode !== 'count') {
                abort(422, '逐堂手動排課僅支援堂數制課程。');
            }
            if (!$slots && !$manual) {
                abort(422, '原課程沒有固定排課設定，請先設定上課時段再延續。');
            }
            $firstDate = Carbon::parse($start);
            if (!$manual && $mode === 'count') {
                $weekdays = array_map('intval', array_column($slots, 'weekday'));
                for ($offset = 0; $offset < 7 && !in_array($firstDate->dayOfWeekIso, $weekdays, true); $offset++) {
                    $firstDate->addDay();
                }
                if (!in_array($firstDate->dayOfWeekIso, $weekdays, true)) {
                    abort(422, '原課程固定星期設定無效。');
                }
            }

            // Explicit copy: no legacy paid flags, balances, package, closure or ledger state.
            $payload = $source->only([
                'StudentID', 'GradeID', 'SubjectID', 'TeacherID', 'by1', 'Period',
                'week', 'time', 'week1', 'time1', 'week2', 'time2', 'week3', 'time3',
                'week4', 'time4', 'week5', 'time5', 'week6', 'time6',
                'duration1', 'duration2', 'duration3', 'duration4', 'duration5', 'duration6',
                'SessionDuration', 'Rate', 'rate_unit', 'LearnTimeID', 'room_id', 'Memo',
                'standard_lesson_minutes', 'deduction_basis',
            ]);
            $duration = max(30, (int) ($source->getAttribute('SessionDuration') ?: 120));
            $payload = array_merge($payload, [
                'ClassType' => 'tutoring', 'ScheduleMode' => $mode, 'StartDate' => $start,
                'EndDate' => $mode === 'date' ? Carbon::parse($data['end_date'])->toDateString() : null,
                'Charge' => 0, 'Pay' => 0, 'Paid' => 0, 'PayDate' => null,
                'Stop' => 0, 'UsedSessions' => 0, 'SessionCount' => 0,
                'RemainingSessions' => 0, 'TotalHours' => 0, 'MDate' => now(),
            ]);
            if ($teachingRefusal = TeachingCampus::successorRefusal($source)) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json(['message' => $teachingRefusal,
                    'code' => 'teaching_campus_refused', 'errors' => ['teaching_campus_id' => [$teachingRefusal]]], 422));
            }
            $new = new StudentClass($payload);
            $new->save();
            TeachingCampus::carry($source, $new); // #5776: the next period is taught where this one is
            $new->setAttribute('scheduling_policy', $manual ? 'manual_occurrence' : 'auto_recurrence');
            $rows = $manual ? [] : ($mode === 'count'
                ? ContractSessionSchedule::buildSessionsForCount((int) $new->getAttribute('ID'), $firstDate->toDateString(), (int) $data['sessions'], $slots, $duration)
                : ContractSessionSchedule::buildSessionsFromWeeklySchedule((int) $new->getAttribute('ID'), $start, $payload['EndDate'], $slots, $duration));
            if ((!$rows && !$manual) || count($rows) > 500) {
                abort(422, '下一期須包含 1 至 500 堂課，請調整期間或堂數。');
            }
            if (!$manual && $mode === 'count' && count($rows) !== (int) $data['sessions']) {
                abort(422, '下一期堂數超出兩年內可排課範圍，請減少堂數。');
            }
            $new->setAttribute('SessionCount', $manual ? (int) $data['sessions'] : count($rows));
            $new->setAttribute('RemainingSessions', $new->getAttribute('SessionCount'));
            $new->setAttribute('TotalHours', (int) round(array_sum(array_map(static function ($row) {
                return Carbon::parse($row['StartTime'])->diffInMinutes(Carbon::parse($row['EndTime']));
            }, $rows)) / 60));
            if ($mode === 'count' && !$manual) {
                $new->setAttribute('EndDate', $rows[count($rows) - 1]['SessionDate']);
            }
            $new->save();
            foreach ($rows as $row) {
                $conflicts = $this->teacherCapacityConflictsForSession($new, (string) $row['SessionDate'], $row['StartTime'], $row['EndTime']);
                if ($conflicts) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['schedule' => '下一期時段有衝突，請先調整原課程固定時段。']);
                }
                app(ClassSessionMaterializationService::class)->upsertSlot($row);
            }
            SessionDeductionService::syncCounters($new);
            $new->refresh();
            $scope = ['mode' => $role === 'super_admin' ? 'all' : 'scoped', 'campus_ids' => $campusIds];
            $actor = $request->attributes->get('auth_user');
            $actorId = $actor ? (int) $actor->id : null;
            $continuity = app(\App\Services\CourseContinuityService::class);
            $nextMember = [
                'student_class_id' => (int) $new->getAttribute('ID'), 'relation_type' => 'renewal',
                'effective_from' => $start, 'decision_reason' => '輔導課下一期：費用 0，不建立付款義務',
            ];
            if ($group) {
                $continuity->addMember($group, $nextMember, $actorId, $scope);
            } else {
                $group = $continuity->createGroup([
                    'student_id' => (int) $source->getAttribute('StudentID'), 'campus_id' => $campusId,
                    'subject_id' => (int) $source->getAttribute('SubjectID'),
                    'members' => [['student_class_id' => (int) $source->getAttribute('ID'), 'relation_type' => 'original'], $nextMember],
                ], $actorId, $scope);
            }
            return response()->json([
                'message' => '已建立下一期輔導課並保留前後期關聯；費用 0 元，無須繳費。',
                'source_course_id' => (int) $source->getAttribute('ID'), 'continuity_group_id' => (int) $group->id,
                'new_course' => ['id' => (int) $new->getAttribute('ID'), 'charge' => 0,
                    'start_date' => $start, 'end_date' => ContractSessionSchedule::normalizeDateString($new->getAttribute('EndDate')),
                    'created_sessions' => count($rows)],
                'next_actions' => ['view_new_course'],
            ], 201);
        });
    }

    /**
     * 續報預覽：只回傳將發生的課程 / 帳單 / 排課影響，不寫入資料。
     * POST /api/v1/student-classes/{studentClass}/renewal-preview
     */
    public function renewalPreview(Request $request, StudentClass $studentClass)
    {
        $auth = $this->authorizeStudentClassAccess($studentClass);
        if ($auth !== null) {
            return $auth;
        }
        if ($request->has('discount') && !$this->canApplyTransactionDiscount($request)) {
            return response()->json(['message' => 'Only financial-authorized staff may set transaction discounts.'], 403);
        }

        $data = $request->validate([
            'mode'       => 'required|in:purchase_batch,renew_monthly',
            'sessions'   => 'nullable|integer|min:1|max:500',
            'price_per_session' => 'nullable|numeric|min:0|prohibited_unless:mode,purchase_batch',
            'start_date' => 'nullable|date',
            'end_date'   => 'nullable|date',
            'months'     => 'nullable|integer|min:1|max:24',
            'discount' => 'nullable|array',
            'discount.type' => 'required_with:discount|in:NONE,FIXED_AMOUNT,PERCENTAGE',
            'discount.value' => 'required_with:discount|string',
            'discount.reason' => 'nullable|string|max:500',
        ] + $this->purchaseSlotRules());

        if ($request->has('discount') && !$this->canApplyTransactionDiscount($request)) {
            return response()->json(['message' => 'Only financial-authorized staff may set transaction discounts.'], 403);
        }

        if (strtolower(trim((string) ($studentClass->ClassType ?? ''))) === 'tutoring') {
            return response()->json([
                'message' => '輔導課無須繳費，不能建立收費續報。請先檢查課程資料。',
                'code' => 'tutoring_no_payment_obligation',
            ], 422);
        }

        // in-app #374: mirror purchaseBatch/renewMonthly so preview never advertises an unconfirmable trial renewal.
        if (strtolower(trim((string) ($studentClass->ClassType ?? ''))) === 'trial') {
            return response()->json([
                'message' => '試聽課程不能直接續課，請使用「轉為正式課程」。',
                'code' => 'trial_use_convert',
            ], 422);
        }

            $preview = app(ContractRenewal::class)->preview($studentClass, $data, $this->currentActorId(), (string) $request->attributes->get('auth_role'));
            $preview = app(ContractRenewal::class)->redactRenewalDiscount($preview, $this->canApplyTransactionDiscount($request));

            return response()->json($preview, $preview['severity'] === 'blocked' ? 422 : 200);
    }

    /**
     * 續報確認：重新計算 preview，state 沒變才委派既有續報邏輯。
     * POST /api/v1/student-classes/{studentClass}/renewal-confirm
     */
    public function renewalConfirm(Request $request, StudentClass $studentClass)
    {
        $auth = $this->authorizeStudentClassAccess($studentClass);
        if ($auth !== null) {
            return $auth;
        }
        $rawPayload = $request->input('payload');
        if (is_array($rawPayload) && array_key_exists('discount', $rawPayload) && !$this->canApplyTransactionDiscount($request)) {
            return response()->json(['message' => 'Only financial-authorized staff may set transaction discounts.'], 403);
        }

        $data = $request->validate([
            'preview_id' => 'required|string|max:128',
            'state_hash' => 'required|string|max:128',
            'mode'       => 'required|in:purchase_batch,renew_monthly',
            'payload'    => 'required|array',
        ]);
        $request->validate([
            'payload.price_per_session' => 'nullable|numeric|min:0|prohibited_unless:mode,purchase_batch',
        ] + $this->purchaseSlotRules('payload.'));

        if (!empty($data['payload']['discount']) && !$this->canApplyTransactionDiscount($request)) {
            return response()->json(['message' => 'Only financial-authorized staff may set transaction discounts.'], 403);
        }

        $execute = function (string $mode, array $payload, array $preview, StudentClass $lockedStudentClass) use ($request) {
            if ($mode === 'purchase_batch') {
                $originalInput = $request->all();
                $request->replace([
                    'sessions'   => $payload['sessions'] ?? null,
                    'start_date' => $payload['start_date'] ?? null,
                    'mode'       => 'new_purchase',
                    'class_type' => $lockedStudentClass->ClassType ?: 'one_on_one',
                    'day_time_slots' => $payload['day_time_slots'] ?? null,
                    'teacher_id' => $payload['teacher_id'] ?? null,
                    'price_per_session' => $payload['price_per_session'] ?? null,
                    'discount'   => $payload['discount'] ?? null,
                ]);
                try {
                    return $this->purchaseBatch($request, $lockedStudentClass);
                } finally {
                    $request->replace($originalInput);
                }
            } else {
                $originalInput = $request->all();
                $request->replace([
                    'end_date' => $preview['proposed_course']['end_date'] ?? ($payload['end_date'] ?? null),
                    'months'   => $payload['months'] ?? null,
                    'discount' => $payload['discount'] ?? null,
                ]);
                try {
                    return $this->renewMonthly($request, $lockedStudentClass);
                } finally {
                    $request->replace($originalInput);
                }
            }
        };

        return app(ContractRenewal::class)->confirm(
            $studentClass, $data, $this->currentActorId(), (string) $request->attributes->get('auth_role'),
            $this->canApplyTransactionDiscount($request), $execute,
            array_map('intval', (array) $request->attributes->get('auth_campus_ids', []))
        );
    }

    /**
     * 月結制課程續約：建立新一期課程，舊課程結算。
     * POST /api/v1/student-classes/{studentClass}/renew-monthly
     */
    public function renewMonthly(Request $request, StudentClass $studentClass)
    {
        $auth = $this->authorizeStudentClassAccess($studentClass);
        if ($auth !== null) {
            return $auth;
        }

        if (strtolower(trim((string) ($studentClass->ClassType ?? ''))) === 'tutoring') {
            return response()->json([
                'message' => '輔導課無須繳費，不能建立收費續報。請先檢查課程資料。',
                'code' => 'tutoring_no_payment_obligation',
            ], 422);
        }

        // in-app #374: renewing a trial must not create another trial period.
        if (strtolower(trim((string) ($studentClass->ClassType ?? ''))) === 'trial') {
            return response()->json([
                'message' => '試聽課程不能直接續約，請到課程管理使用「轉為正式課程」。',
                'code' => 'trial_use_convert',
            ], 422);
        }

        if ((string) ($studentClass->ScheduleMode ?? 'count') === 'count') {
            return response()->json([
                'message' => '此課程為堂數制，請使用「續課」功能。',
                'errors' => ['mode' => ['堂數制課程不支援月結續約，請使用 purchase-batch 端點。']],
            ], 422);
        }
        if ($request->has('discount') && !$this->canApplyTransactionDiscount($request)) {
            return response()->json(['message' => 'Only financial-authorized staff may set transaction discounts.'], 403);
        }

        $data = $request->validate([
            'end_date'    => 'required|date|after:today',
            'months'      => 'nullable|integer|min:1|max:24',
            'discount' => 'nullable|array',
            'discount.type' => 'required_with:discount|in:NONE,FIXED_AMOUNT,PERCENTAGE',
            'discount.value' => 'required_with:discount|string',
            'discount.reason' => 'nullable|string|max:500',
        ]);

        if ($request->has('discount') && !$this->canApplyTransactionDiscount($request)) {
            return response()->json(['message' => 'Only financial-authorized staff may set transaction discounts.'], 403);
        }

        $newEndDate = Carbon::parse($data['end_date'])->toDateString();

        $discountInput = $data['discount'] ?? null;
        $actor = $request->attributes->get('auth_user');
        $actorId = (int) ($actor->id ?? 0);
        $actorRole = (string) $request->attributes->get('auth_role');

        $result = app(ContractRenewal::class)->renewMonthly($studentClass, $newEndDate, $discountInput, $actorId, $actorRole);

        return response()->json($result['body'], $result['status']);
    }

    /**
     * FR-007：回傳月結課程的逐期帳單列表。
     * GET /api/v1/student-classes/{studentClass}/invoices
     */
    public function invoices(Request $request, StudentClass $studentClass)
    {
        $auth = $this->authorizeStudentClassAccess($studentClass);
        if ($auth !== null) {
            return $auth;
        }

        // account_last5 (匯款後五碼) follows the same PII-minimization precedent as
        // PaymentReportController::index() — director/super_admin only, not teacher.
        $role = $request->attributes->get('auth_role');
        $canSeeAccountLast5 = $role !== 'teacher';

        // GET /payment-reports/{id}/receipt lives in the role:director-only route
        // group (routes/api.php ~line 260) — teacher is never in that group, so a
        // teacher's receipt fetch always 403s regardless of anything computed here.
        // Expose that as an explicit, authoritative capability instead of letting the
        // frontend infer permission from account_last5 or any other unrelated field.
        $canViewReceipt = $role !== 'teacher';

        $invoices = Invoice::where('StudentClassID', $studentClass->ID)
            ->notVoided()
            ->with(['items', 'payments' => function ($query) {
                $query->select(['id', 'InvoiceID', 'Amount', 'PaidAt', 'Method', 'Note', 'payment_report_id', 'receipt_url'])
                    ->orderBy('PaidAt')
                    ->orderBy('id');
            }])
            ->orderByRaw("COALESCE(billing_period, DATE_FORMAT(IssueDate, '%Y-%m')) DESC")
            ->get(['id', 'StudentClassID', 'billing_period', 'IssueDate', 'DueDate', 'TotalAmount', 'PaidAmount', 'Status', 'Note']);

        $payments = $invoices->flatMap(fn ($invoice) => $invoice->payments);
        $restatedPaymentIds = \App\Services\Billing\PaymentReversalRestatement::recordedDispositionIds($payments);
        $paymentIds = $payments->pluck('id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $reportIds = $payments->pluck('payment_report_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $reports = empty($paymentIds) && empty($reportIds)
            ? collect()
            : PaymentReport::query()
                ->where(function ($query) use ($paymentIds, $reportIds) {
                    if (!empty($paymentIds)) {
                        $query->whereIn('payment_id', $paymentIds);
                    }
                    if (!empty($reportIds)) {
                        $method = empty($paymentIds) ? 'whereIn' : 'orWhereIn';
                        $query->{$method}('id', $reportIds);
                    }
                })
                ->get(['id', 'payment_id', 'status', 'payment_date', 'account_last5']);
        $reportsByPaymentId = $reports->whereNotNull('payment_id')->keyBy('payment_id');
        $reportsById = $reports->keyBy('id');

        return response()->json([
            'invoices' => $invoices->map(function ($inv) use ($restatedPaymentIds, $reportsByPaymentId, $reportsById, $studentClass, $canSeeAccountLast5, $canViewReceipt) {
                $effectivePayments = $inv->payments
                    ->filter(fn ($payment) => (int) ($payment->Amount ?? 0) > 0 && (string) ($payment->Method ?? '') !== 'void')
                    ->values();
                $voidPayments = $inv->payments
                    ->filter(fn ($payment) => (int) ($payment->Amount ?? 0) < 0 || (string) ($payment->Method ?? '') === 'void')
                    ->values();
                $reconciliation = $this->invoiceAmounts->resolve($inv, $studentClass);
                $netApplied = (int) $reconciliation['net_applied'];
                $storedTotalAmount = (int) $reconciliation['stored_total_amount'];
                $totalAmount = (int) $reconciliation['total_amount'];
                $computedTotalAmount = $reconciliation['computed_total_amount'];
                $amountSource = $reconciliation['amount_source'];
                $amountDiscrepancy = $reconciliation['amount_discrepancy'];
                $periodSessions = $reconciliation['period_sessions'];
                $periodStart = $reconciliation['period_start'];
                $periodEnd = $reconciliation['period_end'];
                $appliedAmount = min($totalAmount, $netApplied);
                $outstandingAmount = max(0, $totalAmount - $appliedAmount);
                $status = (string) ($inv->Status ?? '');
                $ledgerStatus = $status ?: 'unknown';
                $ledgerLabel = null;
                $ledgerAnomalies = [];

                if (in_array($status, ['unpaid', 'partial'], true) && $totalAmount > 0 && $outstandingAmount === 0) {
                    $ledgerStatus = 'open_status_without_balance';
                    $ledgerLabel = '已收足額 · 狀態待修復';
                    $ledgerAnomalies[] = 'open_status_without_balance';
                } elseif ($status === 'paid' && $outstandingAmount > 0) {
                    $ledgerStatus = 'paid_status_with_balance';
                    $ledgerLabel = '已繳狀態 · 仍有餘額';
                    $ledgerAnomalies[] = 'paid_status_with_balance';
                } elseif ((int) ($inv->PaidAmount ?? 0) !== $appliedAmount) {
                    $ledgerStatus = 'paid_amount_mismatch';
                    $ledgerLabel = '金額待修復';
                    $ledgerAnomalies[] = 'paid_amount_mismatch';
                }
                $paidAt = $effectivePayments
                    ->map(fn ($payment) => $payment->PaidAt ? substr((string) $payment->PaidAt, 0, 10) : null)
                    ->filter()
                    ->sort()
                    ->last();

                return [
                    'id'             => (int) $inv->id,
                    'invoice_no'     => \App\Services\Billing\InvoiceNumber::for($inv),
                    'course_ref'     => 'COURSE-' . str_pad((string) $inv->StudentClassID, 6, '0', STR_PAD_LEFT),
                    'billing_period' => $inv->billing_period,
                    'issue_date'     => $inv->IssueDate ? substr((string) $inv->IssueDate, 0, 10) : null,
                    'due_date'       => $inv->DueDate   ? substr((string) $inv->DueDate, 0, 10)   : null,
                    'paid_at'        => $paidAt,
                    'payment_count'  => $effectivePayments->count(),
                    'payments'       => $inv->payments->map(function ($payment) use ($restatedPaymentIds, $reportsByPaymentId, $reportsById, $canSeeAccountLast5, $canViewReceipt) {
                        $report = $reportsByPaymentId->get((int) $payment->id)
                            ?? ($payment->payment_report_id ? $reportsById->get((int) $payment->payment_report_id) : null);
                        $isVoid = (int) ($payment->Amount ?? 0) < 0 || (string) ($payment->Method ?? '') === 'void' || isset($restatedPaymentIds[(int) $payment->id]);

                        return [
                            'id'                => (int) $payment->id,
                            'paid_at'           => $payment->PaidAt ? substr((string) $payment->PaidAt, 0, 10) : null,
                            'amount'            => (int) $payment->Amount,
                            'method'            => (string) ($payment->Method ?? ''),
                            'note'              => (string) ($payment->Note ?? ''),
                            'is_void'           => $isVoid,
                            'report_id'         => $report ? (int) $report->id : null,
                            'receipt_no'        => $report ? 'RCPT-' . ($report->payment_date ? $report->payment_date->format('Ym') : 'LEGACY') . '-' . str_pad((string) $report->id, 6, '0', STR_PAD_LEFT) : null,
                            'status'            => $report ? (string) $report->status : null,
                            'account_last5'     => ($canSeeAccountLast5 && $report) ? $report->account_last5 : null,
                            'can_view_receipt'  => $canViewReceipt && $report && $report->status === 'confirmed',
                        ];
                    })->values()->all(),
                    'total_amount'   => $totalAmount,
                    'stored_total_amount' => $storedTotalAmount,
                    'computed_total_amount' => $computedTotalAmount,
                    'amount_source' => $amountSource,
                    'amount_discrepancy' => $amountDiscrepancy,
                    'period_sessions' => $periodSessions,
                    'period_start' => $periodStart,
                    'period_end' => $periodEnd,
                    'paid_amount'    => (int) $inv->PaidAmount,
                    'status'         => $inv->Status,
                    'ledger_status'  => $ledgerStatus,
                    'ledger_label'   => $ledgerLabel,
                    'ledger_anomalies' => $ledgerAnomalies,
                    'calculated_paid_amount' => $appliedAmount,
                    'outstanding_amount' => $outstandingAmount,
                ];
            })->values()->all(),
        ]);
    }

    /**
     * 新增堂數批次（不併入舊課程）。
     * POST /api/v1/student-classes/{studentClass}/purchase-batch
     */
    public function purchaseBatch(Request $request, StudentClass $studentClass)
    {
        $auth = $this->authorizeStudentClassAccess($studentClass);
        if ($auth !== null) {
            return $auth;
        }

        if (strtolower(trim((string) ($studentClass->ClassType ?? ''))) === 'tutoring') {
            return response()->json([
                'message' => '輔導課無須繳費，不能建立收費續報。請先檢查課程資料。',
                'code' => 'tutoring_no_payment_obligation',
            ], 422);
        }

        // in-app #374: a trial must become a regular course via convert-trial, never a new trial batch.
        // convertTrial reuses this method; the flag is a server-side request attribute, not client input.
        if (strtolower(trim((string) ($studentClass->ClassType ?? ''))) === 'trial'
            && $request->attributes->get('trial_conversion') !== true) {
            return response()->json([
                'message' => '試聽課程不能直接續課，請使用「轉為正式課程」。',
                'code' => 'trial_use_convert',
            ], 422);
        }

        // 月結制課程不支援加購堂數，應使用 renew-monthly 端點
        if ((string) ($studentClass->ScheduleMode ?? 'count') !== 'count') {
            return response()->json([
                'message' => '月結制課程請使用「月結續約」功能延長課程，不支援堂數制「續課」。',
                'errors'  => ['mode' => ['月結制課程不支援此操作，請使用 renew-monthly 端點。']],
            ], 422);
        }
        if ($request->has('discount') && !$this->canApplyTransactionDiscount($request)) {
            return response()->json(['message' => 'Only financial-authorized staff may set transaction discounts.'], 403);
        }

        $data = $request->validate([
            'sessions' => 'required|integer|min:1|max:500',
            'start_date' => 'required|date',
            'mode' => 'nullable|in:new_purchase',
            'class_type' => 'nullable|in:one_on_one,one_on_two,one_on_three,tutoring',
            'price_per_session' => 'nullable|numeric|min:0',
            'discount' => 'nullable|array',
            'discount.type' => 'required_with:discount|in:NONE,FIXED_AMOUNT,PERCENTAGE',
            'discount.value' => 'required_with:discount|string',
            'discount.reason' => 'nullable|string|max:500',
        ] + $this->purchaseSlotRules());

        if ($request->has('discount') && !$this->canApplyTransactionDiscount($request)) {
            return response()->json(['message' => 'Only financial-authorized staff may set transaction discounts.'], 403);
        }

        $mode = (string) ($data['mode'] ?? 'new_purchase');
        if ($mode !== 'new_purchase') {
            return response()->json([
                'message' => '僅支援新增購買批次（new_purchase）',
                'errors' => [
                    'mode' => ['目前僅支援 new_purchase，舊有 split 模式已停用。'],
                ],
            ], 422);
        }

        $sessions = (int) $data['sessions'];
        $startDate = Carbon::parse($data['start_date'])->toDateString();
        $newClassType = (string) ($data['class_type'] ?? $studentClass->getAttribute('ClassType') ?: 'one_on_one');

        $discountInput = $data['discount'] ?? null;
        $actor = $request->attributes->get('auth_user');
        $actorId = (int) ($actor->id ?? 0);
        $actorRole = (string) $request->attributes->get('auth_role');

        $pricePerSession = isset($data['price_per_session']) ? (float) $data['price_per_session'] : null;
        $result = app(ContractRenewal::class)->purchaseBatch(
            $studentClass, $sessions, $startDate, $mode, $newClassType, $discountInput, $actorId, $actorRole,
            $pricePerSession, $data['day_time_slots'] ?? [], isset($data['teacher_id']) ? (int) $data['teacher_id'] : null,
            array_map('intval', (array) $request->attributes->get('auth_campus_ids', []))
        );

        return response()->json($result['body'], $result['status']);
    }

    public function convertTrial(Request $request, StudentClass $studentClass)
    {
        if ($auth = $this->authorizeStudentClassAccess($studentClass)) {
            return $auth;
        }

        $data = $request->validate([
            'admission_inquiry_id' => 'sometimes|required|integer|min:1',
            'sessions' => 'required|integer|min:1|max:500',
            'start_date' => 'required|date',
            'class_type' => 'nullable|in:one_on_one,one_on_two,one_on_three,tutoring',
        ]);

        if (strtolower((string) ($studentClass->getAttribute('ClassType') ?? '')) !== 'trial') {
            return response()->json([
                'message' => '只有試聽課程可以使用「轉為正式課程」。',
                'code' => 'not_a_trial_course',
            ], 422);
        }
        if (!empty($studentClass->getAttribute('trial_converted_to_id'))) {
            return response()->json([
                'message' => '這筆試聽已轉為正式課程，請直接開啟既有正式課程。',
                'code' => 'trial_already_converted',
                'new_course_id' => (int) $studentClass->getAttribute('trial_converted_to_id'),
            ], 409);
        }

        $sessions = (int) $data['sessions'];
        $startDate = Carbon::parse($data['start_date'])->toDateString();
        $newClassType = (string) ($data['class_type'] ?? 'one_on_one');

        $actor = $request->attributes->get('auth_user');
        $convert = fn () => app(ContractRenewal::class)->convertTrial(
            $studentClass, $sessions, $startDate, $newClassType,
            (int) ($actor->id ?? 0), (string) $request->attributes->get('auth_role'),
            fn (...$args) => $this->detectTeacherConflicts(...$args),
            fn (StudentClass $locked) => $this->authorizeStudentClassAccess($locked)
        );
        $result = isset($data['admission_inquiry_id'])
            ? AdmissionEnrollment::convert($request, (int) $data['admission_inquiry_id'], $studentClass, $convert)
            : $convert();

        return response()->json($result['body'], $result['status']);
    }

    /** Preview and save must use the same slot, duration and ended-time rule. */
    private function addSessionInput(Request $request, StudentClass $studentClass)
    {
        $auth = $this->authorizeStudentClassAccess($studentClass);
        if ($auth !== null) {
            return $auth;
        }

        $data = $request->validate([
            'session_date' => 'required|date',
            'start_time' => 'nullable|date_format:H:i',
            'duration_minutes' => 'nullable|integer|min:30|max:480',
            'end_time' => 'nullable|date_format:H:i',
            'teacher_id' => 'nullable|integer',
            // Manual lessons must never mint an automatic leave-tail creation receipt.
            'note' => ['nullable', 'string', 'max:255', 'not_regex:/' . CourseLeaveCascadeService::NOTE_AUTO_EXTENDED . '/i'],
            'auto_approve' => 'nullable|boolean',
            'expected_is_ended' => 'sometimes|boolean',
        ]);

        $sessionDate = Carbon::parse($data['session_date'])->toDateString();
        $startTime = ContractSessionSchedule::normalizeSessionTime($data['start_time'] ?? null, $studentClass->time ?: '16:00');

        $globalDur = (int) ($studentClass->SessionDuration ?? 120);
        $isoDow = (int) Carbon::parse($sessionDate)->dayOfWeekIso;
        $perDayDur = $this->resolvePerDayDuration($studentClass, $isoDow);
        $durationMinutes = (int) ($data['duration_minutes'] ?? ($perDayDur ?: $globalDur));
        if (!empty($data['end_time'])) {
            $endTime = ContractSessionSchedule::normalizeSessionTime($data['end_time'], '18:00');
            $durationMinutes = Carbon::createFromFormat('H:i:s', $startTime)
                ->diffInMinutes(Carbon::createFromFormat('H:i:s', $endTime), false);
            if ($durationMinutes <= 0) {
                $durationMinutes += 24 * 60;
            }
            $durationMinutes = max(30, $durationMinutes);
        } else {
            $endTime = Carbon::createFromFormat('H:i:s', $startTime)->addMinutes(max(30, $durationMinutes))->format('H:i:s');
        }
        // in-app #489: 22:00 + 120 min wrapped to 00:00, a lesson the calendar cannot draw. A lesson ends the same day.
        [$h, $m] = array_map('intval', explode(':', $startTime));
        if ($h * 60 + $m + max(30, $durationMinutes) >= 24 * 60) {
            return response()->json(['message' => "這堂課從 " . substr($startTime, 0, 5) . " 開始上 " . max(30, $durationMinutes) . " 分鐘，會上到過了半夜。請改早一點的開始時間。沒有新增任何課。",
                'code' => 'session_crosses_midnight'], 422);
        }

        $isEnded = ContractSessionSchedule::sessionEndedByEndTime($sessionDate, $endTime);
        return [$data, $sessionDate, $startTime, $endTime, $isEnded];
    }

    /**
     * 課程管理加課／補登（不增加總堂數）。
     * POST /api/v1/student-classes/{studentClass}/add-session
     */
    public function addSession(Request $request, StudentClass $studentClass)
    {
        $input = $this->addSessionInput($request, $studentClass);
        if (!is_array($input)) return $input;
        [$data, $sessionDate, $startTime, $endTime] = $input;
        $expectedEnded = $data['expected_is_ended'] ?? null;
        // Adding/making up a session must not silently approve an assessment
        // merely because the selected time is in the past. Approval is an
        // explicit director choice; omitted input fails closed to pending.
        $autoApprove = array_key_exists('auto_approve', $data) ? (bool) $data['auto_approve'] : false;
        $selectedTeacher = $data['teacher_id'] ?? null;
        if ($request->attributes->get('auth_role') === 'teacher') {
            // 2026-11-17 route audit: a teacher may add a lesson, but it waits for a director and stays on the course's own teacher.
            $autoApprove = false;
            $selectedTeacher = null;
        }
        $note = trim((string) ($data['note'] ?? ''));

        return DB::transaction(function () use (
            $studentClass,
            $sessionDate,
            $startTime,
            $endTime,
            $expectedEnded,
            $autoApprove,
            $selectedTeacher,
            $note
        ) {
            StudentScheduleLock::acquire((int) $studentClass->StudentID);
            // Keep the locking read for empty slots too. A retry must reload every row (#3593, #4939).
            $classId = (int) $studentClass->getKey();
            $lockedSlots = $this->addSessionSlot($classId, $sessionDate, $startTime)->lockForUpdate()->get();
            $studentClass = StudentClass::query()->whereKey($classId)->where('StudentID', $studentClass->StudentID)->lockForUpdate()->first();
            if (!$studentClass) {
                return response()->json(['message' => '找不到此課程，可能已被刪除'], 404);
            }
            $packageId = (int) $studentClass->getAttribute('PackageID');
            if ($packageId > 0) {
                CoursePackage::query()
                    ->where('id', $packageId)
                    ->where('student_id', (int) $studentClass->getAttribute('StudentID'))
                    ->lockForUpdate()
                    ->first();
            }
            // A wait for the slot or a transaction retry can itself cross the end of the lesson.
            $isEnded = ContractSessionSchedule::sessionEndedByEndTime($sessionDate, $endTime);
            if ($expectedEnded !== null && (bool) $expectedEnded !== $isEnded) {
                return response()->json(['error_code' => 'SESSION_TIME_CHANGED', 'message' => '這堂課的下課狀態已改變，請重新檢查後再送出。'], 409);
            }
            // Resolve the course teacher from the current row on every attempt, including a new slot with no ID.
            $teacherId = (int) ($selectedTeacher ?? $studentClass->TeacherID ?? 0);
            if ($refusal = ClassSessionContractReassigner::refusalForTeacher($studentClass, $teacherId)) { // #6530
                return response()->json(['code' => AttendanceSubjectGuard::CODE, 'message' => $refusal], 422);
            }
            $authUser = request()->attributes->get('auth_user');
            $authUserId = is_object($authUser) ? (int) ($authUser->id ?? 0) : 0;
            $hasLearningRecordSessionDeducted = Schema::hasColumn('LearningRecord', 'SessionDeducted');
            // Date-mode monthly contracts are bounded by StartDate/EndDate and
            // billed from actual attendance. Legacy rows may still carry a
            // positive SessionCount, but that field must not turn a monthly
            // contract into a prepaid capacity check (renewMonthly creates
            // exactly such rows).
            $isSessionMode = $this->usesPurchasedSessionCount($studentClass);
            $sessionCount = max(0, (int) ($studentClass->SessionCount ?? 0));
            $movedFromDate = null;
            $todayYmd = Carbon::now()->toDateString();
            $nowTime = Carbon::now()->format('H:i:s');

            $conflict = $this->detectAddSessionConflict(
                $classId, $sessionDate, $startTime, $isSessionMode, $sessionCount,
                $todayYmd, $nowTime,
                $isEnded, $studentClass, $lockedSlots
            );

            if ($conflict['conflict_type'] !== 'none') {
                \Illuminate\Support\Facades\Log::info('add_session_conflict', [
                    'student_class_id' => $classId,
                    'session_date' => $sessionDate,
                    'start_time' => $startTime,
                    'conflict_type' => $conflict['conflict_type'],
                    'error_code' => $conflict['error_code'],
                ]);
                return response()->json($conflict, 409);
            }

            $existing = $conflict['_existing_session'];
            $adds = !$existing || $existing->Status === SessionStatus::CANCELLED; // not an edit

            if ($studentClass->existingSessionNeedsCapacityCheck($existing)) {
                $teacherConflicts = $this->teacherCapacityConflictsForSession(
                    $studentClass,
                    $sessionDate,
                    $startTime,
                    $endTime
                );
                if (!empty($teacherConflicts)) {
                    return response()->json([
                        'message' => $teacherConflicts[0]['message'] ?? '老師此時段已有其他課程或已達人數上限，無法加課。',
                        'error_code' => 'TEACHER_CAPACITY_CONFLICT',
                        'conflict_type' => 'teacher_capacity',
                        'conflicts' => $teacherConflicts,
                        'suggested_actions' => $teacherConflicts[0]['suggested_actions'] ?? [
                            '在行事曆切到對應週次，並確認授課老師／分校篩選是否與衝突來源一致',
                            '到課程管理搜尋提示中的學生／科目，確認是否為舊合約未結束、代課或調課列',
                            '依情況改期、請假、結束舊合約，或改選其他時段後再排',
                        ],
                    ], 409);
                }
            }

            // Founder 2026-12-04: recording a lesson that already ended is a taught lesson, so a used-up contract or shared
            // plan refuses it here, before the lesson is marked completed. The course row is locked above.
            if ($isEnded && ($refusal = app(SharedPackagePlanningService::class)->lessonRefusal($studentClass, $existing?->id))) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json(AttendanceSubjectGuard::response($refusal), 422));
            }

            if ($existing) {
                $activatingDormant = $studentClass->existingSessionNeedsCapacityCheck($existing);
                $classSession = $existing;
                $classSession->EndTime = $endTime;
                $classSession->Status = $isEnded ? 'completed' : 'scheduled';
                if ($studentClass->isCompletedMakeupEligibleCourse()) {
                    $classSession->Note = $studentClass->noteForUpdatedMakeupSession($classSession->Note, $note !== '' ? $note : $classSession->Note, $isEnded ? '系統補登加課' : '系統加課');
                } elseif ($note !== '') {
                    $classSession->Note = $note;
                }
                if ($activatingDormant) {
                    app(ClassSessionMaterializationService::class)->assertStudentSlotAvailableForSession($classSession);
                }
                $classSession->save();
            } else {
                $movableSession = $conflict['_movable_session'];

                if ($isSessionMode && $movableSession) {
                    $movedFromDate = ContractSessionSchedule::normalizeDateString($movableSession->SessionDate);
                    $movedFrom = clone $movableSession;
                    $classSession = $movableSession;
                    $classSession->SessionDate = $sessionDate;
                    $classSession->StartTime = $startTime;
                    $classSession->EndTime = $endTime;
                    $classSession->Status = $isEnded ? 'completed' : 'scheduled';
                    $suffix = $movedFromDate ? ("系統調整堂次（原 {$movedFromDate}）") : '系統調整堂次';
                    // #6442: a typed note replaces the old note but never the marker, so a later 補排 leaves this lesson alone.
                    $baseNote = $note !== '' ? $note : trim((string) ($classSession->Note ?? ''));
                    $combinedNote = $baseNote === '' ? $suffix : ($baseNote . '; ' . $suffix);
                    // Note is varchar(255); repeated moves would otherwise grow this
                    // unbounded and trip a DB truncation error (Sentry PHP-LARAVEL-29).
                    // Keep the tail so the most recent adjustments survive truncation.
                    $classSession->Note = mb_strlen($combinedNote) > 255 ? mb_substr($combinedNote, -255) : $combinedNote;
                    $classSession->save();
                } else {
                    // #6442: the marker survives a typed note (tail kept, like the move branch), so a later 補排 never moves this lesson.
                    $marker = $isEnded ? '系統補登加課' : '系統加課';
                    $createdNote = $note === '' ? $marker : mb_substr($note . '; ' . $marker, -255);
                    $classSession = app(ClassSessionMaterializationService::class)->upsertSlot([
                        'StudentClassID' => $classId,
                        'SessionDate' => $sessionDate,
                        'StartTime' => $startTime,
                        'EndTime' => $endTime,
                        'Status' => $isEnded ? 'completed' : 'scheduled',
                        'Note' => $createdNote,
                    ])['session'];
                }
            }

            if ($adds) ReleasedClassSession::take($studentClass, $classSession, $movedFrom ?? null); // #6686

            // R84: ClassSessionObserver::updating() auto-recomputes this for the
            // $existing/$movableSession branches above (already-persisted rows).
            // It deliberately does NOT fire on create (ambiguous intent — see
            // observer docblock), so the upsertSlot() branch's brand-new row
            // needs one explicit recompute here; harmless no-op for the other
            // two branches since the observer already set the correct value.
            app(ContractScheduleMatcher::class)->applyExceptionFlag($classSession);
            if ($classSession->isDirty('IsContractException')) {
                $classSession->save();
            }

            LearningRecordResurrectionPolicy::restoreEligibleForSession($classSession);
            $record = LearningRecord::where('ClassSessionID', (int) $classSession->id)->active()->first();
            $approved = false;
            $deducted = false;

            if ($autoApprove && $isEnded) {
                $record = $record ?: LearningRecord::create([
                    'StudentClassID' => (int) $studentClass->ID,
                    'ClassSessionID' => (int) $classSession->id,
                    'TeacherID' => $teacherId,
                    'CreatedByUserID' => $authUserId > 0 ? $authUserId : null,
                    'Content' => '（系統補登加課）',
                    'Subject' => DB::table('Subject')->where('id', $studentClass->SubjectID)->value('Subject_Name')
                        ?? DB::table('BaseData')->where('Name', '課程')->where('id', $studentClass->SubjectID)->value('Val')
                        ?? '評量',
                    'SessionDate' => $sessionDate,
                    'StartTime' => $startTime,
                    'EndTime' => $endTime,
                    'Status' => 'approved',
                    'ApprovedBy' => $authUserId > 0 ? $authUserId : null,
                    'ApprovedAt' => now(),
                ]);

                if ($record->Status !== 'approved') {
                    $record->Status = 'approved';
                    if ($authUserId > 0) {
                        $record->ApprovedBy = $authUserId;
                    }
                    $record->ApprovedAt = now();
                }
                $record->TeacherID = $teacherId ?: $record->TeacherID;
                $record->SessionDate = $sessionDate;
                $record->StartTime = $startTime;
                $record->EndTime = $endTime;
                $record->save();
                $approved = true;

                $alreadyDeducted = $hasLearningRecordSessionDeducted && (bool) ($record->SessionDeducted ?? false);
                // In-app #502: the approve pipeline also writes the sign-in that part-time payroll reads.
                ApprovalSessionSyncService::syncOnApprove($record, $studentClass, $authUserId);
                if (!$alreadyDeducted && ApprovalSessionSyncService::hasDeductedSignIn((int) $classSession->id)) {
                    if ($hasLearningRecordSessionDeducted) {
                        $record->SessionDeducted = true;
                        $record->save();
                    }
                    $deducted = true;
                }
            } elseif ($isEnded) {
                if (!$record) {
                    LearningRecord::create([
                        'StudentClassID' => (int) $studentClass->ID,
                        'ClassSessionID' => (int) $classSession->id,
                        'TeacherID' => $teacherId,
                        'Content' => '',
                        'Subject' => DB::table('Subject')->where('id', $studentClass->SubjectID)->value('Subject_Name')
                            ?? DB::table('BaseData')->where('Name', '課程')->where('id', $studentClass->SubjectID)->value('Val')
                            ?? '評量',
                        'SessionDate' => $sessionDate,
                        'StartTime' => $startTime,
                        'EndTime' => $endTime,
                        'Status' => 'pending',
                    ]);
                } else {
                    $record->TeacherID = $teacherId ?: $record->TeacherID;
                    $record->SessionDate = $sessionDate;
                    $record->StartTime = $startTime;
                    $record->EndTime = $endTime;
                    $record->save();
                }
            } elseif ($record && (string) ($record->Status ?? '') !== 'approved') {
                $record->TeacherID = $teacherId ?: $record->TeacherID;
                $record->SessionDate = $sessionDate;
                $record->StartTime = $startTime;
                $record->EndTime = $endTime;
                $record->save();
            }

            $message = $approved
                ? '已補登加課並扣堂'
                : ($isEnded ? '已補登堂次，待老師填寫評量' : '已調整加課堂次');
            if ($studentClass->ScheduleMode === 'date') {
                $message = $approved
                    ? '已補登月結堂次，評量已核准'
                    : ($isEnded ? '已補登月結堂次，待老師填寫評量' : '已調整月結堂次');
            }

            return response()->json([
                'message' => $message,
                'student_class_id' => (int) $studentClass->ID,
                'class_session_id' => (int) $classSession->id,
                'session_date' => $sessionDate,
                'start_time' => substr($startTime, 0, 5),
                'end_time' => substr($endTime, 0, 5),
                'auto_approved' => $approved,
                'deducted' => $deducted,
                'moved_from_date' => $movedFromDate,
                'no_total_increase' => $movedFromDate !== null || !$isSessionMode,
                'package_planning' => $conflict['_package_planning'] ?? null,
            ], 201);
        }, DeadlockRetry::ATTEMPTS); // #4939: a deadlocked add-session re-runs instead of a 500
    }

    /**
     * Dry-run conflict check for add-session (no DB writes).
     * POST /api/v1/student-classes/{studentClass}/add-session/check
     */
    public function checkAddSession(Request $request, StudentClass $studentClass)
    {
        $input = $this->addSessionInput($request, $studentClass);
        if (!is_array($input)) return $input;
        [$data, $sessionDate, $startTime, $endTime, $isEnded] = $input;
        $classId = (int) $studentClass->ID;
        $isSessionMode = $this->usesPurchasedSessionCount($studentClass);
        $sessionCount = max(0, (int) ($studentClass->SessionCount ?? 0));
        $todayYmd = Carbon::now()->toDateString();
        $nowTime = Carbon::now()->format('H:i:s');

        $result = $this->detectAddSessionConflict(
            $classId, $sessionDate, $startTime, $isSessionMode, $sessionCount,
            $todayYmd, $nowTime,
            $isEnded, $studentClass
        );

        $canAdd = $result['conflict_type'] === 'none';

        $teacherId = $request->attributes->get('auth_role') === 'teacher'
            ? (int) $studentClass->TeacherID : (int) ($data['teacher_id'] ?? $studentClass->TeacherID);
        if ($canAdd && ($refusal = ClassSessionContractReassigner::refusalForTeacher($studentClass, $teacherId))) { // #6530
            $canAdd = false;
            $result['conflict_type'] = AttendanceSubjectGuard::CODE;
            $result['error_code'] = AttendanceSubjectGuard::CODE;
            $result['message'] = $refusal;
            $result['suggested_actions'] = [$refusal];
        }

        if ($canAdd && $studentClass->existingSessionNeedsCapacityCheck($result['_existing_session'] ?? null)) {
            $teacherConflicts = $this->teacherCapacityConflictsForSession(
                $studentClass,
                $sessionDate,
                $startTime,
                $endTime
            );
            if (!empty($teacherConflicts)) {
                $canAdd = false;
                $result['conflict_type'] = 'teacher_capacity';
                $result['error_code'] = 'TEACHER_CAPACITY_CONFLICT';
                $result['message'] = $teacherConflicts[0]['message'] ?? '老師此時段已有其他課程或已達人數上限，無法加課。';
                $result['teacher_conflicts'] = $teacherConflicts;
                $result['suggested_actions'] = $teacherConflicts[0]['suggested_actions'] ?? [
                    '在行事曆切到對應週次，並確認授課老師／分校篩選是否與衝突來源一致',
                    '到課程管理搜尋提示中的學生／科目，確認是否為舊合約未結束、代課或調課列',
                    '依情況改期、請假、結束舊合約，或改選其他時段後再排',
                ];
            }
        }

        return response()->json([
            'can_add' => $canAdd,
            'conflict_type' => $result['conflict_type'],
            'error_code' => $result['error_code'] ?? null,
            'message' => $result['message'],
            'has_attendance' => $result['has_attendance'] ?? false,
            'has_approved_learning_record' => $result['has_approved_learning_record'] ?? false,
            'conflict_session_id' => $result['conflict_session_id'] ?? null,
            // A scheduled occurrence at the requested slot is an idempotent
            // update target, not a new reservation. Expose it so the director
            // can understand why this action will not increase the contract.
            'existing_session_id' => isset($result['_existing_session']) && $result['_existing_session']
                ? (int) $result['_existing_session']->id
                : null,
            'suggested_actions' => $result['suggested_actions'] ?? [],
            'package_planning' => $result['_package_planning'] ?? null,
            'conflicts' => $result['teacher_conflicts'] ?? null,
            // R-quickadd-confirm: this slot's end time has already passed —
            // add-session will silently mark it completed + auto-approve the
            // evaluation when auto_approve stays true. FE must confirm explicitly
            // (in-app #197 follow-up / 黃奕暟 7/28 mis-add incident, 2026-07-29).
            'is_ended' => $isEnded,
        ]);
    }

    /**
     * Dry-run check for the formal one-occurrence-at-a-time scheduling flow.
     * POST /api/v1/student-classes/{studentClass}/manual-sessions/check
     */
    public function checkManualSession(Request $request, StudentClass $studentClass)
    {
        if ($auth = $this->authorizeManualSessionAccess($studentClass)) {
            return $auth;
        }

        $data = $request->validate([
            'session_date' => 'required|date',
            'start_time' => 'required|date_format:H:i',
        ]);

        $result = app(ManualSessionBookingService::class)->check(
            $studentClass,
            Carbon::parse($data['session_date'])->toDateString(),
            $data['start_time']
        );

        return response()->json($result, $result['can_add'] ? 200 : 422);
    }

    /**
     * Create exactly one future occurrence. Repeated requests for the same
     * course/date/start slot are idempotent.
     * POST /api/v1/student-classes/{studentClass}/manual-sessions
     */
    public function createManualSession(Request $request, StudentClass $studentClass)
    {
        if ($auth = $this->authorizeManualSessionAccess($studentClass)) {
            return $auth;
        }

        $data = $request->validate([
            'session_date' => 'required|date',
            'start_time' => 'required|date_format:H:i',
            'expected_gives_up' => 'nullable|array',
            'expected_gives_up.*.id' => 'required|integer|min:1',
            'expected_gives_up.*.session_date' => 'required|date_format:Y-m-d',
            'expected_gives_up.*.start_time' => 'required|date_format:H:i',
        ]);

        $authUser = $request->attributes->get('auth_user');
        $operatorId = is_object($authUser) ? (int) ($authUser->id ?? 0) : null;
        $expectedGivesUp = $request->has('expected_gives_up') ? ($data['expected_gives_up'] ?? []) : null;
        $result = app(ManualSessionBookingService::class)->create(
            $studentClass,
            Carbon::parse($data['session_date'])->toDateString(),
            $data['start_time'],
            null,
            $operatorId ?: null,
            $request->header('Idempotency-Key'),
            $expectedGivesUp
        );

        if (!$result['can_add']) {
            $status = in_array($result['conflict_type'] ?? null, ['student_conflict', 'schedule_conflict', 'gives_up_changed'], true)
                ? 409
                : 422;
            return response()->json($result, $status);
        }

        $session = $result['session'] ?? null;
        return response()->json(array_merge($result, [
            'session' => $session ? [
                'id' => (int) $session->id,
                'student_class_id' => (int) $session->StudentClassID,
                'session_date' => Carbon::parse($session->SessionDate)->toDateString(),
                'start_time' => substr((string) $session->StartTime, 0, 5),
                'end_time' => substr((string) $session->EndTime, 0, 5),
                'status' => (string) $session->Status,
            ] : null,
        ]), $result['created'] ?? false ? 201 : 200);
    }

    private function authorizeManualSessionAccess(StudentClass $studentClass): ?\Illuminate\Http\JsonResponse
    {
        $role = request()->attributes->get('auth_role');
        if (!in_array($role, ['director', 'admin', 'super_admin'], true)) {
            return response()->json(['message' => 'Only directors and administrators may book manual occurrences'], 403);
        }

        $campusIds = $role === 'super_admin' ? [] : request()->attributes->get('auth_campus_ids', []);
        if (!empty($campusIds) && !Student::whereIn('CampusID', $campusIds)
            ->where('id', $studentClass->StudentID)->exists()) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return null;
    }

    /**
     * Return teacher/room conflicts for one new ClassSession.
     * ClassSession writes are authoritative for quick-add; the schedule table
     * alone is not sufficient because a course can already have a materialized
     * session with no matching schedule exception.
     *
     * @return array<int, array<string, mixed>>
     */
    private function teacherCapacityConflictsForSession(
        StudentClass $studentClass,
        string $sessionDate,
        string $startTime,
        string $endTime
    ): array {
        $teacherId = (int) ($studentClass->getAttribute('TeacherID') ?? 0);
        $branchId = $studentClass->teachingCampusId();
        if ($teacherId <= 0 || $branchId <= 0) {
            return [];
        }

        return $this->scheduleGuardService->validateCourseOccurrence($studentClass, $branchId, $sessionDate, substr($startTime, 0, 5), substr($endTime, 0, 5));
    }

    private function usesPurchasedSessionCount(StudentClass $course): bool
    {
        return (string) ($course->ScheduleMode ?? 'count') === 'count';
    }

    /** @return \Illuminate\Database\Eloquent\Builder<ClassSession> */
    private function addSessionSlot(int $classId, string $sessionDate, string $startTime): \Illuminate\Database\Eloquent\Builder
    {
        // SessionDate is DATE. Exact equality lets the slot index limit the locking range.
        return ClassSession::where('StudentClassID', $classId)
            ->where('SessionDate', $sessionDate)->where('StartTime', $startTime)->orderBy('id');
    }

    /**
     * Shared conflict detection for add-session and its check endpoint.
     * Returns a structured array; when conflict_type === 'none' the caller
     * may proceed with the write. Internal keys prefixed with '_' are
     * for caller use only and stripped from API responses.
     *
     * @param \Illuminate\Database\Eloquent\Collection<int,ClassSession>|null $lockedSlots
     */
    private function detectAddSessionConflict(
        int $classId,
        string $sessionDate,
        string $startTime,
        bool $isSessionMode,
        int $sessionCount,
        string $todayYmd,
        string $nowTime,
        bool $ended,
        ?StudentClass $studentClass = null,
        ?\Illuminate\Database\Eloquent\Collection $lockedSlots = null
    ): array {
        [$lockedSessionIdMap, $approved, $attendance] = $this->addSessionLocks($classId);
        if ($studentClass && ($closureBlockMsg = $studentClass->addSessionClosureBlockMessage($isSessionMode)) !== null) {
            return ['conflict_type' => 'course_closed', 'error_code' => 'COURSE_CLOSED_NO_ADD_SESSION', 'message' => $closureBlockMsg, 'suggested_actions' => ['查看課程帳務紀錄'], '_existing_session' => null, '_movable_session' => null];
        }
        // 月結 bills only the lessons inside the contract dates (MonthlyBillingService), so a lesson added outside
        // them would be saved as taught on this contract and never billed. Same rule as ManualSessionBookingService.
        if ($studentClass && (string) ($studentClass->ScheduleMode ?? 'count') === 'date'
            && $studentClass->getAttribute('StartDate') && $studentClass->getAttribute('EndDate')) {
            $from = Carbon::parse($studentClass->getAttribute('StartDate'))->toDateString();
            $to = Carbon::parse($studentClass->getAttribute('EndDate'))->toDateString();
            if ($sessionDate < $from || $sessionDate > $to) {
                return [
                    'conflict_type' => 'outside_contract',
                    'error_code' => 'OUTSIDE_CONTRACT_PERIOD',
                    'message' => "這堂課的日期不在這份月結合約的期間內（{$from}～{$to}）。請改到那一期的課程補登。",
                    'suggested_actions' => ['改到包含這一天的那一期月結課程補登', '沒有那一期的課程時，先建立那一期的合約'],
                    '_existing_session' => null,
                    '_movable_session' => null,
                ];
            }
        }

        $sessions = $lockedSlots ?? $this->addSessionSlot($classId, $sessionDate, $startTime)->get();
        $leave = $sessions->first(fn ($row) => SessionStatus::isLeaveLike($row->Status));
        $cancelledIds = $sessions->where('Status', SessionStatus::CANCELLED)->pluck('id');
        // Later note edits keep a cancellation in effect. A restore followed by a system
        // cancellation supersedes the older named cancellation and can use the normal reuse path.
        $cancellation = $cancelledIds->isEmpty() ? null : ScheduleAuditLog::query()
            ->whereIn('session_id', $cancelledIds)
            ->where(fn ($q) => $q->where('action_type', 'create')
                ->orWhere(fn ($update) => $update->where('action_type', 'update')
                    ->whereColumn('old_data->Status', '!=', 'new_data->Status')))
            ->latest('id')->get(['id', 'session_id', 'action_type', 'operator_id', 'old_data', 'new_data'])->unique('session_id')
            ->first(fn (ScheduleAuditLog $audit) => $audit->recordsNamedCancellation());
        if ($leave || $cancellation) {
            $message = '這堂課已請假。';
            if (!$leave) {
                $latestUpdate = ScheduleAuditLog::where('session_id', $cancellation->session_id)
                    ->where('action_type', 'update')->max('id');
                $message = $cancellation->recordsRestorableCancellation() && (int) $latestUpdate === (int) $cancellation->id
                    ? '這堂課已取消，可復原。'
                    : '這堂課已取消，無法直接復原。';
            }
            return [
                'conflict_type' => 'original_session',
                'error_code' => 'USE_ORIGINAL_SESSION',
                'conflict_session_id' => (int) ($leave->id ?? $cancellation->session_id),
                'message' => $message,
                'suggested_actions' => ['查看本課程堂次'],
            ];
        }
        $existing = $sessions->first(fn ($row) => isset($lockedSessionIdMap[(int) $row->id]))
            ?? $sessions->first(fn ($row) => $row->Status !== SessionStatus::CANCELLED)
            ?? $sessions->first();

        if ($existing && isset($lockedSessionIdMap[(int) $existing->id])) {
            $sid = (int) $existing->id;
            $hasAttendance = isset($attendance[$sid]);
            $hasApprovedLr = isset($approved[$sid]);
            $suggestions = ['改選其他時段'];
            if ($hasAttendance) {
                $suggestions[] = '先處理原堂次（調課或請假）';
            }
            return [
                'conflict_type' => 'locked_existing',
                'error_code' => 'SESSION_LOCKED',
                'message' => '該時段已有已點名或已核准堂次，請改選其他時段，或先處理原堂次（調課／請假）。',
                'conflict_session_id' => $sid,
                'has_attendance' => $hasAttendance,
                'has_approved_learning_record' => $hasApprovedLr,
                'suggested_actions' => $suggestions,
                '_existing_session' => $existing,
                '_movable_session' => null,
            ];
        }

        $movableSession = null;
        if ($existing && $isSessionMode && !$ended && $studentClass && $studentClass->existingSessionNeedsCapacityCheck($existing) && ($pkgId = (int) $studentClass->getAttribute('PackageID')) > 0) {
            $pkg = CoursePackage::query()->where('id', $pkgId)->where('student_id', (int) $studentClass->getAttribute('StudentID'))->first();
            $planning = app(SharedPackagePlanningService::class);
            if ($pkg && $planning->isSharedPackage($pkg) && $planning->overPlanIfAdded($pkg, $sessionDate, $startTime)) {
                return ['conflict_type' => 'full_capacity', 'error_code' => 'SESSIONS_FULL', 'message' => '共用方案可用堂數已排滿，請先續課（增加方案總堂數），或調課、請假後再排。', 'suggested_actions' => ['續課', '調課', '請假'], '_existing_session' => null, '_movable_session' => null];
            }
        }
        if (!$existing) {
            $movableQuery = ClassSession::where('StudentClassID', $classId)
                ->where('Status', 'scheduled')
                ->where(function ($q) use ($todayYmd, $nowTime) {
                    $q->whereDate('SessionDate', '>', $todayYmd)
                        ->orWhere(function ($q2) use ($todayYmd, $nowTime) {
                            $q2->whereDate('SessionDate', $todayYmd)
                                ->where('EndTime', '>', $nowTime);
                        });
                });
            if (!empty($lockedSessionIdMap)) {
                $movableQuery->whereNotIn('id', array_keys($lockedSessionIdMap));
            }
            // #6442: only a lesson nobody placed by hand may be pulled here. One a person already placed
            // (made up, moved, or set off the fixed schedule) stays put, so a second 補排 cannot undo the first.
            // #6686: while a cancelled lesson waits to be booked again, 補排 adds that lesson instead of pulling another one here.
            $awaitsBooking = $studentClass && ReleasedClassSession::awaitsBooking($studentClass);
            $movable = $movableQuery->orderBy('SessionDate', 'desc')->orderBy('StartTime', 'desc')->get()
                ->filter(fn (ClassSession $row) => $this->systemMayMoveSession($row));
            $movableSession = $awaitsBooking ? null : $movable->first();

            $packageHasCapacity = true;
            $isSharedPackage = false;
            $packageId = $studentClass ? (int) $studentClass->getAttribute('PackageID') : 0;
            $package = null;
            if ($studentClass && $packageId > 0) {
                $package = CoursePackage::query()
                    ->where('id', $packageId)
                    ->where('student_id', (int) $studentClass->getAttribute('StudentID'))
                    ->first();
                $isSharedPackage = $package !== null
                    && app(SharedPackagePlanningService::class)->isSharedPackage($package);
                if ($isSharedPackage) {
                    // Founder 2026-12-04: a new future lesson past what the shared plan has left waits for the renewal.
                    // A past lesson being recorded is judged in addSession, where it is marked taught.
                    // Only a lesson that has already ended is exempt here (a lesson still running is a planned one).
                    $full = app(SharedPackagePlanningService::class)->overPlanIfAdded($package, $sessionDate, $startTime);
                    $packageHasCapacity = $ended || !$full;
                    // Another entry may have filled a release. A move is safe only if it frees the original slot.
                    if ($full || ($ended && !$awaitsBooking)) {
                        $movableSession = $movable->first(fn (ClassSession $row) => !ReleasedClassSession::sharesGroupSlot($studentClass, $row));
                    }
                } elseif ($package) {
                    $memberIds = StudentClass::query()->where('PackageID', $packageId)->pluck('ID');
                    $reserved = (int) ClassSession::query()->whereIn('StudentClassID', $memberIds)
                        ->whereDate('SessionDate', '>=', $todayYmd)
                        ->whereNotIn('Status', SessionStatus::futureReservationExclusionStatuses())->count();
                    $packageHasCapacity = $reserved < max(0, $package->computeRemainingFromLedger());
                }
            }

            // A projected date fills a vacancy first. Moving an existing lesson instead would
            // leave the course one short and project the date we just moved away from (#6790, #6791).
            $standaloneFull = false;
            if ($isSessionMode && $packageId <= 0 && $sessionCount > 0) {
                // Approved leave does not hold a slot. A deducted sign-in without a lesson does.
                $rows = ClassSession::where('StudentClassID', $classId)->get();
                $standaloneFull = !$studentClass
                    || (ContractScheduleQuota::roomForNewLessons([$studentClass], $rows)[$classId] ?? 0) <= 0;
                if (!$standaloneFull) {
                    $movableSession = null;
                }
            }

            if ($isSessionMode && !$movableSession) {
                // Only set false above when the course belongs to a package.
                if (!$packageHasCapacity) {
                    return [
                    'conflict_type' => 'full_capacity',
                        'error_code' => 'SESSIONS_FULL',
                        'message' => '共用方案可用堂數已排滿，請先續課（增加方案總堂數），或調課、請假後再排。',
                        'suggested_actions' => ['續課', '調課', '請假'],
                        '_existing_session' => null,
                        '_movable_session' => null,
                    ];
                }
                if ($standaloneFull && !$awaitsBooking) { // a released lesson still counts as held, so the course can read full while one is owed
                    return [
                        'conflict_type' => 'full_capacity',
                        'error_code' => 'SESSIONS_FULL',
                        'message' => '此課程堂次已排滿且無可調整的未來堂次。請先調課、請假，或續課。',
                        'suggested_actions' => ['調課', '請假', '續課'],
                        '_existing_session' => null,
                        '_movable_session' => null,
                    ];
                }
            }
        }

        $packagePlanning = null;
        $packageId = $studentClass ? (int) $studentClass->getAttribute('PackageID') : 0;
        if ($studentClass && $packageId > 0) {
            $package = CoursePackage::query()
                ->where('id', $packageId)
                ->where('student_id', (int) $studentClass->getAttribute('StudentID'))
                ->first();
            if ($package) {
                $isFuturePlan = $sessionDate > $todayYmd
                    || ($sessionDate === $todayYmd && $startTime > $nowTime);
                $additionalPlanned = $isFuturePlan && !$existing && !$movableSession ? 1 : 0;
                $packagePlanning = app(SharedPackagePlanningService::class)
                    ->summarize($package, $additionalPlanned);
            }
        }

        return [
            'conflict_type' => 'none',
            'error_code' => null,
            'message' => '可加課',
            '_package_planning' => $packagePlanning,
            '_existing_session' => $existing,
            '_movable_session' => $movableSession,
        ];
    }

    /**
     * A lesson nobody has placed by hand: on the fixed schedule and not added or moved by this endpoint (its note
     * markers survive a typed note). A lesson moved with calendar 調課 onto a fixed slot carries no marker (TD).
     */
    private function systemMayMoveSession(ClassSession $row): bool
    {
        $note = (string) $row->Note;

        return !$row->IsContractException && !in_array($note, ['逐堂手動排課', 'auto-materialized-from-schedule'], true)
            && !str_contains($note, '系統調整堂次') && !str_contains($note, '系統加課');
    }

    /**
     * @return array{array<int, true>, array<int, true>, array<int, true>} All locks, active approvals and attendance by session ID.
     */
    private function addSessionLocks(int $classId): array
    {
        $locked = [];
        $activeApproved = [];
        $records = LearningRecord::where('StudentClassID', $classId)
            ->whereNotNull('ClassSessionID')
            ->get(['ClassSessionID', 'Status', 'VoidedAt', 'VoidReason']);

        foreach ($records as $record) {
            $sessionId = (int) $record->ClassSessionID;
            if ($sessionId <= 0) {
                continue;
            }

            if (!$record->isVoided()) {
                if ((string) $record->Status === 'approved') {
                    $locked[$sessionId] = true;
                    $activeApproved[$sessionId] = true;
                }
                continue;
            }

            if (!LearningRecordResurrectionPolicy::isEligibleForResurrect(
                $record->VoidReason,
                'completed'
            )) {
                // Preserve a manual/non-cascade void decision and avoid the
                // ClassSessionID unique key turning it into an internal error.
                $locked[$sessionId] = true;
            }
        }

        $attendance = [];
        $ids = StudentSignIn::where('StudentClassID', $classId)->active()->whereNotNull('ClassSessionID')->pluck('ClassSessionID');
        foreach ($ids as $id) {
            if ((int) $id > 0) $attendance[(int) $id] = true;
        }

        return [$locked + $attendance, $activeApproved, $attendance];
    }

    /**
     * 轉移堂次紀錄到另一門課程（interim workaround for in-app #1901/#1902/#1904）。
     *
     * 只搬「已存在的 ClassSession 及其評量／點名紀錄」。月結課程拒絕走此
     * records-only 路徑，必須改走可同步帳務邊界的 billing correction。
     * 堂數制仍完全不動任一課程的
     * SessionCount／Charge／standard_lesson_minutes 等計費鎖定欄位 —— 那些欄位
     * 一旦有扣堂紀錄就由 BillingContractLockGuard 鎖死（RFC_NONSTANDARD_SESSION_
     * DURATION_BILLING，Founder-gated），此端點不繞過、也不嘗試重新詮釋。
     * 金額/堂數對帳仍是既有的人工流程；本端點只解決「評量表要重填」這個痛點。
     * POST /api/v1/student-classes/{studentClass}/transfer-sessions
     */
    public function transferSessions(Request $request, StudentClass $studentClass)
    {
        $auth = $this->authorizeStudentClassAccess($studentClass);
        if ($auth !== null) {
            return $auth;
        }

        $data = $request->validate([
            'session_ids' => 'required|array|min:1|max:100',
            'session_ids.*' => 'integer',
            'target_student_class_id' => 'required|integer',
        ]);

        try {
            return DB::transaction(function () use ($studentClass, $data) {
            // The same ascending course order as shared-invoice payment and reversal.
            $courses = StudentClass::whereIn('ID', [$studentClass->ID, $data['target_student_class_id']])
                ->orderBy('ID')->lockForUpdate()->get();
            $source = $courses->findOrFail((int) $studentClass->ID);
            $target = $courses->findOrFail((int) $data['target_student_class_id']);

            // Caller must have write authority over the TARGET course too, not just the
            // source — otherwise a caller could smuggle session/evaluation records into
            // any course id belonging to the same student, including one on a campus or
            // under a teacher they have no access to (IDOR).
            $authTarget = $this->authorizeStudentClassAccess($target);
            if ($authTarget !== null) {
                return $authTarget;
            }

            if ($source->isTerminalMoneyClosure() || $target->isTerminalMoneyClosure()
                || ($source->hasDeductionHistory() && (string) $source->getAttribute('closed_reason') === 'usage_settled')) {
                return response()->json([
                    'message' => '來源課程已提前結清，堂次與紀錄已鎖定，無法轉移。',
                ], 422);
            }
            if ((int) $target->ID === (int) $source->ID) {
                return response()->json([
                    'message' => '來源課程與目標課程不可相同。',
                ], 422);
            }
            if ((int) $target->StudentID !== (int) $source->StudentID) {
                return response()->json([
                    'message' => '目標課程與來源課程的學生不一致，拒絕轉移。',
                ], 422);
            }
            if ((int) ($target->SubjectID ?? 0) !== (int) ($source->SubjectID ?? 0)) {
                return response()->json([
                    'message' => '目標課程與來源課程的科目不一致，拒絕轉移。',
                ], 422);
            }
            if (strtolower((string) ($source->ScheduleMode ?? 'count')) === 'date'
                || strtolower((string) ($target->ScheduleMode ?? 'count')) === 'date') {
                return response()->json([
                    'code' => 'monthly_leave_period_review_required',
                    'message' => '月結課程不可只搬點名／評量紀錄。請先到帳務中心核對本期實上堂數與跨期歸屬；本次未移動任何堂次。',
                    'next_step' => 'open_tuition_collection',
                    'next_actions' => [[
                        'code' => 'open_tuition_collection',
                        'label' => '前往帳務中心',
                        'available' => true,
                    ]],
                ], 422);
            }

            $sessions = ClassSession::where('StudentClassID', $source->ID)
                ->whereIn('id', $data['session_ids'])
                ->get();
            $foundIds = $sessions->pluck('id')->all();
            $missing = array_diff($data['session_ids'], $foundIds);
            if (!empty($missing)) {
                return response()->json([
                    'message' => '部分堂次不存在於來源課程，未執行任何轉移。',
                    'errors' => ['session_ids' => ['不存在的堂次 id: ' . implode(',', $missing)]],
                ], 422);
            }

            $movableStatuses = ClassSession::HELD_STATUSES;
            $blockedSessions = $sessions->filter(function (ClassSession $session) use ($movableStatuses): bool {
                return !in_array(
                    strtolower((string) $session->getAttribute('Status')),
                    $movableStatuses,
                    true
                );
            });
            if ($blockedSessions->isNotEmpty()) {
                return response()->json([
                    'message' => '只能轉移已上課的堂次；未上課、請假或缺席堂次請留在原合約處理。',
                    'errors' => [
                        'session_ids' => ['不可轉移堂次：' . $blockedSessions->pluck('id')->implode(', ')],
                    ],
                ], 422);
            }
            \App\Support\LearningRecordMutableOwnership::assertTransferAllowed($sessions->pluck('id'), (int) $target->TeacherID); // #3824

            // A transfer consumes entitlement in the target contract. Do this
            // preflight before moving any row so a count-based target cannot
            // silently become over capacity. Package courses use their shared
            // package boundary and are intentionally handled by the package
            // workflow instead of this per-course count check.
            if (!$target->isPartOfPackage()
                && strtolower((string) ($target->ScheduleMode ?? 'count')) === 'count') {
                // Capacity is an entitlement check, so use the same
                // authoritative used-session calculation as the counters and
                // billing surfaces. A scheduled ClassSession is only a future
                // reservation; it must not consume the target's used quota.
                $targetDiagnostic = SessionDeductionService::batchExpectedUsedSessionDiagnostics([(int) $target->ID])[(int) $target->ID] ?? null;
                $targetCommitted = (int) ($targetDiagnostic['expected_used'] ?? 0);
                $targetCapacity = max(0, (int) ($target->SessionCount ?? 0));
                $transferCount = count($foundIds);
                if ($targetCapacity <= 0 || $targetCommitted + $transferCount > $targetCapacity) {
                    // in-app #379: plain wording + the next step (buy sessions on the target first). Never auto-adds sessions.
                    $available = max(0, $targetCapacity - $targetCommitted);
                    $message = $targetCapacity <= 0
                        ? '目標課程還沒有購買堂數。請先在目標課程加買堂數，再轉課。'
                        : ($available === 0
                            ? "目標課程堂數已滿（{$targetCommitted}/{$targetCapacity}）。請先在目標課程加買堂數，再轉課。"
                            : "目標課程只剩 {$available} 堂可用（{$targetCommitted}/{$targetCapacity}），這次要轉 {$transferCount} 堂。請先在目標課程加買堂數，再轉課。");
                    return response()->json([
                        'code' => 'target_capacity_exceeded',
                        'message' => $message,
                        'target_session_count' => $targetCapacity,
                        'target_committed_sessions' => $targetCommitted,
                        'transfer_count' => $transferCount,
                        'available_sessions' => $available,
                        'next_actions' => [[
                            'code' => 'open_target_purchase',
                            'label' => '前往目標課程續課',
                            'available' => true,
                            'student_class_id' => (int) $target->ID,
                        ]],
                    ], 422);
                }
            }

            // The production unique index rejects two active rows in the same
            // target course/date/start-time slot.  Check before changing any
            // source row so a normal data conflict is reported as a useful 422
            // instead of bubbling up as a generic 500 after the first save.
            $targetSlotConflicts = DB::table('ClassSession')
                ->where('StudentClassID', $target->ID)
                ->where(function ($query) {
                    $query->whereNull('Status')->orWhere('Status', '!=', 'cancelled');
                })
                ->where(function ($query) use ($sessions) {
                    foreach ($sessions as $index => $session) {
                        $method = $index === 0 ? 'where' : 'orWhere';
                        $query->{$method}(function ($slot) use ($session) {
                            $slot->whereDate('SessionDate', $session->SessionDate)
                                ->where('StartTime', $session->StartTime);
                        });
                    }
                })
                ->get(['id', 'SessionDate', 'StartTime'])
                ->map(fn ($row) => [
                    'session_id' => (int) $row->id,
                    'date' => substr((string) $row->SessionDate, 0, 10),
                    'start_time' => substr((string) $row->StartTime, 0, 5),
                ]);

            if ($targetSlotConflicts->isNotEmpty()) {
                $dates = $targetSlotConflicts->pluck('date')->unique()->values()->implode('、');
                return response()->json([
                    'code' => 'target_slot_conflict',
                    'message' => "目標課程已有 {$dates} 的同時段堂次，未執行任何轉移。請先處理目標課程的重複堂次，或選擇沒有相同時段的目標課程。",
                    'conflicts' => $targetSlotConflicts->values()->all(),
                ], 422);
            }

            // Preserve the source contract's scheduled commitment without
            // changing any billing/entitlement fields. Capture the tail
            // before moving rows: when the selected rows include the current
            // tail, their historical dates remain the anchor and are never
            // recreated as future sessions.
            $sourceTail = ClassSession::query()->where('StudentClassID', (int) $source->getAttribute('ID'))
                ->orderByDesc('SessionDate')
                ->orderByDesc('StartTime')
                ->orderByDesc('id')
                ->first();
            $sourceCommitted = ClassSession::query()
                ->where('StudentClassID', (int) $source->ID)
                ->where(function ($query) {
                    $query->whereNull('Status')
                        ->orWhereNotIn('Status', ['cancelled', 'leave', 'leave_adjusted', 'excused']);
                })
                ->count();
            $sourceCapacity = max(0, (int) ($source->SessionCount ?? 0));
            $replacementCount = min(
                count($foundIds),
                max(0, $sourceCapacity - max(0, $sourceCommitted - count($foundIds)))
            );
            $replacementPlan = $this->planSourceScheduleTail(
                $source,
                $replacementCount,
                $sourceTail?->SessionDate,
                (int) $target->ID
            );

            foreach ($sessions as $session) {
                $session->StudentClassID = $target->ID;
                $session->save(); // fires assertCourseIsMutable() against the TARGET course
            }

            LearningRecord::whereIn('ClassSessionID', $foundIds)->update(['StudentClassID' => $target->ID]);
            StudentSignIn::whereIn('ClassSessionID', $foundIds)->update(['StudentClassID' => $target->ID]);
            // A transfer changes the entitlement owner as well as the display
            // owner.  Leaving ledger rows on the source makes both courses
            // report contradictory usage and blocks safe settlement.
            SessionDeductionLedger::query()->whereIn('class_session_id', $foundIds)->update([
                'student_class_id' => $target->ID,
                'updated_at' => now(),
            ]);
            SessionDeductionService::recomputeCounters((int) $source->ID);
            SessionDeductionService::recomputeCounters((int) $target->ID);

            $replenishedIds = [];
            foreach ($replacementPlan as $replacement) {
                $upsert = app(ClassSessionMaterializationService::class)->upsertSlot($replacement);
                if ($upsert['created']) {
                    $replenishedIds[] = (int) $upsert['session']->id;
                }
            }

            return response()->json([
                'message' => "已轉移 " . count($foundIds) . " 堂課程紀錄（含評量／點名／扣堂台帳），兩邊堂數已同步；來源合約補回 " . count($replenishedIds) . " 堂未來排程。",
                'transferred_session_ids' => $foundIds,
                'replenished_source_session_ids' => $replenishedIds,
                'replenished_source_session_count' => count($replenishedIds),
                'source_course_id' => (int) $source->ID,
                'target_course_id' => (int) $target->ID,
            ]);
            });
        } catch (QueryException $exception) {
            // A concurrent writer can create the target slot after the
            // preflight.  Keep the unique-index guard, but translate that
            // expected race into the same actionable response.
            $message = (string) $exception->getMessage();
            if ((string) $exception->getCode() === '23000'
                && (str_contains($message, 'uq_class_session_slot') || str_contains($message, 'Duplicate entry'))) {
                return response()->json([
                    'code' => 'target_slot_conflict',
                    'message' => '目標課程剛新增了相同日期／時段的堂次，未執行任何轉移。請重新整理後處理重複堂次，或選擇其他目標課程。',
                ], 422);
            }

            throw $exception;
        }
    }

    /**
     * Plan only the replacement tail for a completed session transfer.
     *
     * The transfer endpoint moves historical rows but must not reinterpret
     * SessionCount/RemainingSessions or invoke the broad gap filler. This
     * planner requires an active count-mode automatic recurrence, uses the
     * source's explicit fixed schedule fields, and starts strictly after the
     * last source row that existed before the move.
     *
     * @return array<int, array<string, mixed>>
     */
    private function planSourceScheduleTail(
        StudentClass $source,
        int $replacementCount,
        mixed $tailDate,
        int $targetId
    ): array {
        if ($replacementCount <= 0
            || (int) ($source->Stop ?? 0) === 1
            || strtolower((string) ($source->ScheduleMode ?? 'count')) !== 'count'
            || (string) ($source->getAttribute('scheduling_policy') ?? 'auto_recurrence') === ManualSessionBookingService::POLICY
        ) {
            return [];
        }

        $slots = ContractSessionSchedule::resolveScheduleSlotsForRebuild($source);
        if (empty($slots)) {
            return [];
        }

        $anchor = ContractSessionSchedule::normalizeDateString($tailDate)
            ?: ContractSessionSchedule::normalizeDateString($source->getAttribute('StartDate'))
            ?: Carbon::today()->toDateString();
        $anchorDate = Carbon::parse($anchor)->startOfDay();
        $today = Carbon::today()->startOfDay();
        if ($anchorDate->lt($today)) {
            $anchorDate = $today;
        }

        $slotsByWeekday = ContractSessionSchedule::buildSlotsByWeekdayMap(
            $slots,
            max(30, (int) ($source->SessionDuration ?? 120))
        );
        if (empty($slotsByWeekday)) {
            return [];
        }

        $occupied = [];
        $existing = ClassSession::query()->where('StudentClassID', (int) $source->getAttribute('ID'))
            ->get(['SessionDate', 'StartTime']);
        foreach ($existing as $session) {
            $date = ContractSessionSchedule::normalizeDateString($session->SessionDate ?? null);
            $start = substr((string) ($session->StartTime ?? ''), 0, 5);
            if ($date && $start !== '') {
                $occupied[$date . '|' . $start] = true;
            }
        }

        // The target usually continues the same weekly slot (a renewal): a refill overlapping its live lesson would
        // make the write guard 422 the whole transfer (in-app #380), so those slots are skipped. A clash with an
        // unrelated course is still planned, so upsertSlot() rolls the transfer back and names the conflict.
        $targetRows = [];
        $target = StudentClass::query()->find($targetId);
        // Same live-row rules as the write guard: a stopped or trial target, a trial source, or a target in the
        // source's own package (parallel subject tracks) holds nothing.
        $sourcePackage = (int) $source->getAttribute('PackageID');
        $targetHoldsNothing = (int) ($target?->getAttribute('Stop') ?? 0) === 1
            || strtolower(trim((string) $target?->getAttribute('ClassType'))) === 'trial'
            || strtolower(trim((string) $source->getAttribute('ClassType'))) === 'trial'
            || ($sourcePackage > 0 && (int) $target?->getAttribute('PackageID') === $sourcePackage);
        $targetLive = $targetHoldsNothing ? collect() : ClassSession::query()->where('StudentClassID', $targetId)
            ->whereNotIn('Status', SessionStatus::futureReservationExclusionStatuses())
            ->when(ContractSessionSchedule::normalizeDateString($target?->getAttribute('StartDate')), fn ($q, $d) => $q->whereDate('SessionDate', '>=', $d))
            ->when(ContractSessionSchedule::normalizeDateString($target?->getAttribute('EndDate')), fn ($q, $d) => $q->whereDate('SessionDate', '<=', $d))
            ->get(['SessionDate', 'StartTime', 'EndTime']);
        foreach ($targetLive as $row) {
            $targetRows[(string) ContractSessionSchedule::normalizeDateString($row->SessionDate)][] = [(string) $row->StartTime, (string) $row->EndTime];
        }
        // A target booking may still be a schedules row only (not yet materialized); the write guard counts it too.
        if ($target && !$targetHoldsNothing) {
            $targetSchedules = DB::table('schedules')->where('student_course_id', $targetId)->where('status', 'scheduled')
                ->where('student_id', (int) $source->getAttribute('StudentID'))
                ->whereNull('original_schedule_id')
                ->when(ContractSessionSchedule::normalizeDateString($target->getAttribute('StartDate')), fn ($q, $d) => $q->whereDate('schedule_date', '>=', $d))
                ->when(ContractSessionSchedule::normalizeDateString($target->getAttribute('EndDate')), fn ($q, $d) => $q->whereDate('schedule_date', '<=', $d))
                ->get(['id', 'status', 'student_course_id', 'schedule_date', 'start_time', 'end_time']);
            // Same stale-projection rule as the write guard: a schedule backed only by a cancelled/leave session
            // or moved elsewhere that day does not hold the slot.
            foreach ($targetSchedules->groupBy(fn ($r) => (string) ContractSessionSchedule::normalizeDateString($r->schedule_date)) as $date => $rows) {
                foreach (app(\App\Services\StaleScheduleExceptionFilter::class)->rejectStale($rows->all(), (string) $date) as $row) {
                    $targetRows[(string) $date][] = [(string) $row->start_time, (string) $row->end_time];
                }
            }
        }

        $planned = [];
        $cursor = $anchorDate->copy()->addDay();
        $guard = 0;
        $horizonDays = 731; // grows a week per slot the target holds, so those skips never shorten the refill
        while (count($planned) < $replacementCount && $guard < $horizonDays) {
            $guard++;
            $daySlots = $slotsByWeekday[(int) $cursor->dayOfWeekIso] ?? [];
            foreach ($daySlots as $slot) {
                if (count($planned) >= $replacementCount) {
                    break;
                }

                $start = Carbon::parse($cursor->toDateString() . ' ' . $slot['time']);
                $key = $cursor->toDateString() . '|' . $start->format('H:i');
                if (isset($occupied[$key])) {
                    continue;
                }

                $end = $start->copy()->addMinutes((int) $slot['dur']);
                if ($this->overlapsAny($targetRows[$cursor->toDateString()] ?? [], $start->format('H:i:s'), $end->format('H:i:s'))) {
                    $horizonDays += 7;
                    continue;
                }
                $planned[] = [
                    'StudentClassID' => (int) $source->getAttribute('ID'),
                    'SessionDate' => $cursor->toDateString(),
                    'StartTime' => $start->format('H:i:s'),
                    'EndTime' => $end->format('H:i:s'),
                    'Status' => 'scheduled',
                    'Note' => '轉移已上堂次後補回來源合約尾端堂次',
                ];
                $occupied[$key] = true;
            }
            $cursor->addDay();
        }

        return $planned;
    }

    /** @param  array<int, array{0: string, 1: string}>  $rows  [start, end] H:i(:s) */
    private function overlapsAny(array $rows, string $start, string $end): bool
    {
        foreach ($rows as [$s, $e]) {
            if (substr($s, 0, 5) < substr($end, 0, 5) && substr($e, 0, 5) > substr($start, 0, 5)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Recover and transfer cancelled sessions which still have evaluation or
     * attendance evidence. Ordinary cancelled sessions remain ineligible.
     */
    public function recoverAndTransferSessions(Request $request, StudentClass $studentClass, SessionContractRecoveryService $recovery)
    {
        $auth = $this->authorizeStudentClassAccess($studentClass);
        if ($auth !== null) {
            return $auth;
        }

        $data = $request->validate([
            'session_ids' => 'required|array|min:1|max:100',
            'session_ids.*' => 'integer',
            'target_student_class_id' => 'required|integer',
            'reason' => 'required|string|max:255',
        ]);

        $target = StudentClass::query()->where('ID', $data['target_student_class_id'])->first();
        if (!$target instanceof StudentClass) {
            return response()->json(['message' => '目標課程不存在。'], 422);
        }
        if ($authTarget = $this->authorizeStudentClassAccess($target)) {
            return $authTarget;
        }

        $sourceClassId = (int) $studentClass->getAttribute('ID');
        $targetClassId = (int) $target->getAttribute('ID');
        $actor = $request->attributes->get('auth_user');
        try {
            $result = $recovery->recoverAndTransfer(
                $sourceClassId,
                $targetClassId,
                array_values(array_unique(array_map('intval', $data['session_ids']))),
                trim((string) $data['reason']),
                $actor?->id ? (int) $actor->id : null
            );
        } catch (SessionContractRecoveryException $exception) {
            return response()->json(array_merge([
                'message' => $exception->getMessage(),
            ], $exception->payload()), $exception->status());
        }

        return response()->json(array_merge([
            'message' => '已恢復並轉移堂次紀錄；評量、點名與扣堂台帳已同步。',
            'source_course_id' => $sourceClassId,
            'target_course_id' => $targetClassId,
        ], $result));
    }

    public function destroy(StudentClass $studentClass)
    {
        $role = request()->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : request()->attributes->get('auth_campus_ids', []);

        if (!empty($campusIds)) {
            $allowed = Student::whereIn('CampusID', $campusIds)
                ->where('id', $studentClass->StudentID)
                ->exists();
            if (!$allowed) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        // A written-off contract keeps its void invoices and audit snapshot; deleting it would strand them.
        if ($refusal = ContractMoneyState::waivedRefusal($studentClass, '此合約已確認不收，不能刪除', 'course_waived')) {
            return $refusal;
        }

        $authUser = request()->attributes->get('auth_user');
        $actorId = (int) ($authUser?->getKey() ?? 0);

        return DB::transaction(function () use ($studentClass, $actorId) {
            $id = (int) $studentClass->ID;
            // Same lock order as payment/waive flows (course, then invoices) so concurrent writers serialize.
            if (!StudentClass::query()->whereKey($id)->lockForUpdate()->first()) {
                return response()->json(['message' => '找不到此課程'], 404); // deleted concurrently
            }
            // Billing records are never orphaned: a contract with collected money or a payment report is not erasable.
            $invoices = Invoice::query()->where('StudentClassID', $id)->lockForUpdate()->get();
            // Only void invoices that belong to this contract's student; a mismatched owner needs accounting review.
            if ($invoices->contains(fn ($i) => (int) $i->getAttribute('StudentID') !== (int) $studentClass->getAttribute('StudentID'))) {
                return response()->json(['message' => '此合約的帳單學生不一致，請先到帳務處理'], 422);
            }
            $invoiceIds = $invoices->pluck('id')->all();
            $locked = StudentClass::query()->whereKey($id)->first();
            // Package members share ledger/entitlement history with the package: never erase one in isolation.
            if ((int) ($locked?->getAttribute('PackageID') ?? 0) > 0) {
                return response()->json(['message' => '套裝課程的合約不能單獨刪除，請到套裝處理'], 422);
            }
            // Attendance / entitlement history is never erased with the contract: close it instead.
            if ($reasons = StudentClass::operationalHistoryReasons([$id])) {
                // in-app #483: name what blocks it (Stripe/GitHub style), so a director with no lesson used sees why.
                $words = ['invoice_corrections' => '帳款更正', 'session_deduction_ledger' => '扣堂', 'session_entitlement_transfers' => '轉堂',
                    'class_session_reassignments' => '堂次改課', 'student_class_pricing_amendments' => '調價', 'dunning_events' => '繳費提醒',
                    'course_contract_group_members' => '合約群組', 'bug_report_contract_links' => '回報問題', 'contract_sibling_transfers' => '兄弟姊妹轉帳',
                    'sign_in' => '點名', 'held_session' => '上課或請假'];
                $list = implode('、', array_map(fn ($r) => $words[$r] ?? '其他', $reasons));

                return response()->json([
                    'message' => "這門課已有{$list}紀錄，紀錄要保留，所以不能刪除。不再上課請用「結束課程」：會取消未來排課，保留既有上課與帳務紀錄；尚未收款的費用不會自動免除。",
                    'code' => 'course_has_history',
                    'reasons' => $reasons,
                ], 422);
            }
            // isEffectivelyPaid() also honours a paid CoursePackage (package members can have no invoice);
            // legacy Pay / PayDate are payment state too.
            $hasMoney = (bool) $locked?->isEffectivelyPaid()
                || (int) ($locked?->getAttribute('Pay') ?? 0) > 0 || $locked?->getAttribute('PayDate') !== null
                || $invoices->contains(fn ($i) => in_array((string) ($i->Status ?? ''), ['paid', 'partial'], true)
                    || ((string) ($i->Status ?? '') !== 'void' && (int) ($i->PaidAmount ?? 0) > 0))
                || ($invoiceIds !== [] && DB::table('Payment')->whereIn('InvoiceID', $invoiceIds)->exists())
                || DB::table('payment_reports')->where('StudentClassID', $id)->exists();
            if ($hasMoney) {
                return response()->json([
                    'code' => 'course_has_payment_history',
                    'message' => '這門課有收款或繳費回報，不能直接刪除。請先查看帳務與紀錄，確認款項和舊課狀態。',
                ], 422);
            }
            // Consolidated invoices in either direction: this contract on another invoice, or another contract on this one's.
            $sharedOut = DB::table('InvoiceItem')->where('StudentClassID', $id)->whereNotIn('InvoiceID', $invoiceIds ?: [0])->exists();
            $sharedIn = $invoiceIds !== [] && DB::table('InvoiceItem')->whereIn('InvoiceID', $invoiceIds)
                ->whereNotNull('StudentClassID')->where('StudentClassID', '!=', $id)->exists();
            if ($sharedOut || $sharedIn) {
                return response()->json(['message' => '此合約在合併帳單中，請先到帳務處理該帳單'], 422);
            }
            $voided = $invoices->filter(fn ($i) => (string) ($i->Status ?? '') !== 'void');
            // Voiding invoices is an accounting action: only directors / super_admin may delete a billed contract.
            if ($voided->isNotEmpty() && !in_array((string) request()->attributes->get('auth_role'), ['director', 'super_admin'], true)) {
                return response()->json(['message' => '此合約有帳單，請由主任刪除'], 403);
            }
            foreach ($voided as $invoice) {
                $invoice->update([
                    'Status' => 'void',
                    'Note' => mb_substr(trim(((string) $invoice->Note) . ' [合約 #' . $id . ' 刪除，帳單作廢 by ' . ($actorId ?: '-') . ' ' . now()->toDateString() . ']'), -255),
                ]);
            }
            $correlationId = (string) Str::uuid();
            SecurityAuditEvent::append('student_class.deleted', 'success', [
                'correlation_id' => $correlationId,
                'actor_type' => 'user', 'actor_id' => $actorId ?: null,
                'subject_type' => 'student_class', 'subject_id' => $id,
                'campus_id' => (int) (Student::where('id', $studentClass->StudentID)->value('CampusID') ?? 0) ?: null,
            ], ['reason_code' => 'contract_deleted', 'row_count' => $voided->count(), 'outcome' => 'success']);
            // append() swallows write failures; a deletion without its audit row must roll back.
            if (!DB::table('security_audit_events')->where('correlation_id', $correlationId)->exists()) {
                throw new \RuntimeException('刪除合約稽核紀錄寫入失敗，已取消操作');
            }

            // Delete associated class sessions first
            ClassSession::where('StudentClassID', $studentClass->ID)->delete();
            // in-app #650/#651: leftover schedule rows kept the teacher's slot occupied after the delete.
            DB::table('schedules')->where('student_course_id', $id)->delete();

            // Delete the student class
            $studentClass->delete();

            return response()->json(['message' => 'Course deleted successfully']);
        }, DeadlockRetry::ATTEMPTS); // a concurrent single-schedule delete locks schedule then course; re-run instead of a 500
    }

    /**
     * 正班 TeacherID 或單堂代課（schedules.status=scheduled + original_schedule_id）之代課老師。
     */
    private function teacherOwnsOrSubstitutesCourse(int $teacherId, int $studentClassId): bool
    {
        if ($teacherId <= 0 || $studentClassId <= 0) {
            return false;
        }
        if (StudentClass::where('ID', $studentClassId)->where('TeacherID', $teacherId)->exists()) {
            return true;
        }

        $substitutes = DB::table('schedules')
            ->where('student_course_id', $studentClassId)
            ->where('teacher_id', $teacherId)
            ->where('status', 'scheduled')
            ->whereNotNull('original_schedule_id')
            ->exists();

        // TD-076 flag on: a makeup substitute is recorded on the LearningRecord only.
        return $substitutes || (SubstituteScheduleService::anyCampusOn()
            && StudentClass::query()->where('ID', $studentClassId)
                ->where(fn ($q) => SubstituteScheduleService::orWhereTeachesMakeup($q, 'StudentClass.ID', $teacherId))
                ->exists());
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\App\Models\StudentClass>  $query
     */
    private function applyTeacherOrSubstituteStudentClassScope($query, int $teacherId): void
    {
        (new StudentClass())->scopeVisibleToTeacher($query, $teacherId);
    }

    /** Conservative calendar window: contract overlap OR ClassSession/Schedule in range. */
    private function applyCalendarWindowFilter($query, $start, $end): void
    {
        $rangeStart = ContractSessionSchedule::normalizeDateString($start);
        $rangeEnd = ContractSessionSchedule::normalizeDateString($end);
        if (!$rangeStart || !$rangeEnd || $rangeEnd < $rangeStart) {
            return;
        }

        $query->where(function ($q) use ($rangeStart, $rangeEnd) {
            $q->where(function ($sub) use ($rangeStart, $rangeEnd) {
                $sub->where(function ($dates) use ($rangeStart) {
                    $dates->whereNull('EndDate')->orWhere('EndDate', '>=', $rangeStart);
                })->where(function ($dates) use ($rangeEnd) {
                    $dates->whereNull('StartDate')->orWhere('StartDate', '<=', $rangeEnd);
                });
            })->orWhereExists(function ($sub) use ($rangeStart, $rangeEnd) {
                $sub->select(DB::raw(1))
                    ->from('ClassSession')
                    ->whereColumn('ClassSession.StudentClassID', 'StudentClass.ID')
                    ->where('ClassSession.SessionDate', '>=', $rangeStart)
                    ->where('ClassSession.SessionDate', '<=', $rangeEnd);
            })->orWhereExists(function ($sub) use ($rangeStart, $rangeEnd) {
                $sub->select(DB::raw(1))
                    ->from('schedules')
                    ->whereColumn('schedules.student_course_id', 'StudentClass.ID')
                    ->where('schedules.schedule_date', '>=', $rangeStart)
                    ->where('schedules.schedule_date', '<=', $rangeEnd);
            });
        });
    }

    private function authorizeStudentClassAccess(StudentClass $studentClass)
    {
        $role = request()->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : request()->attributes->get('auth_campus_ids', []);

        if ($role === 'teacher') {
            $teacherId = (int) request()->attributes->get('auth_teacher_id');
            if ($teacherId <= 0 || (int) $studentClass->TeacherID !== $teacherId) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        if (!empty($campusIds)) {
            $allowed = Student::whereIn('CampusID', $campusIds)
                ->where('id', $studentClass->StudentID)
                ->exists();
            if (!$allowed) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        return null;
    }

    private function canApplyTransactionDiscount(Request $request): bool
    {
        return in_array((string) $request->attributes->get('auth_role'), ['director', 'super_admin'], true);
    }

    private function currentActorId(): int
    {
        $actor = request()->attributes->get('auth_user');
        return (int) ($actor->id ?? request()->attributes->get('auth_user_id') ?? 0);
    }

    private function auditEditBlocked(StudentClass $studentClass, string $reasonCode, int $status): void
    {
        $actor = request()->attributes->get('auth_user');
        $campusId = (int) (optional($studentClass->student)->CampusID ?: 0) ?: null;
        SecurityAuditEvent::append(
            'student_class.edit_blocked',
            'blocked',
            [
                'actor_type' => 'user',
                'actor_id' => $actor?->id,
                'subject_type' => 'student_class',
                'subject_id' => $studentClass->getKey(),
                'campus_id' => $campusId,
            ],
            [
                'reason_code' => $reasonCode,
                'http_status' => $status,
            ]
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createStudentClassRecordResilient(array $payload): StudentClass
    {
        return app(ContractRenewal::class)->createCourseRecord($payload);
    }

    private function prepareSplitContractPlan(StudentClass $studentClass, array $data, bool $lockSessions = false): array
    {
        if ((string) ($studentClass->getAttribute('ScheduleMode') ?? 'count') !== 'count') {
            abort(response()->json([
                'message' => '只有堂數制課程可以使用合約拆分。',
                'code' => 'split_contract_count_mode_only',
            ], 422));
        }
        if ($studentClass->isPartOfPackage()) {
            abort(response()->json([
                'message' => '共用課程包請使用方案調整流程，不可拆分單一課程。',
                'code' => 'split_contract_package_forbidden',
            ], 422));
        }
        if ((int) ($studentClass->getAttribute('Paid') ?? 0) === 1) {
            abort(response()->json([
                'message' => '此課程已標記收款，請先走帳務更正／作廢流程。',
                'code' => 'split_contract_paid_locked',
            ], 409));
        }
        if ($studentClass->isTerminalMoneyClosure()
            || ($studentClass->hasDeductionHistory() && (string) ($studentClass->getAttribute('closed_reason') ?? '') === 'usage_settled')) {
            abort(response()->json([
                'message' => '此課程已提前結清，堂次與紀錄已鎖定，無法拆分。',
                'code' => 'split_contract_usage_settled',
            ], 422));
        }
        $classId = (int) $studentClass->getAttribute('ID');
        $activePayment = ContractMoneyState::hasActivePayment($classId);
        if ($activePayment) {
            abort(response()->json([
                'message' => '此課程已有有效收款紀錄，請先至帳務流程作廢或更正帳單。',
                'code' => 'billing_correction_payment_locked',
            ], 409));
        }
        if (PaymentReport::query()
            ->where('StudentClassID', $classId)
            ->whereIn('status', ['pending', 'confirmed'])
            ->exists()) {
            abort(response()->json([
                'message' => '此課程已有待處理或已確認的繳費回報，請先完成或作廢該筆回報。',
                'code' => 'billing_correction_payment_report_locked',
            ], 409));
        }
        $rateUnit = strtolower(trim((string) ($studentClass->getAttribute('rate_unit') ?? 'session')));
        if ($rateUnit !== 'session') {
            abort(response()->json([
                'message' => '只有按堂計費課程可以使用合約拆分。',
                'code' => 'split_contract_session_rate_only',
            ], 422));
        }
        $sessionIds = array_values(array_unique(array_map('intval', $data['session_ids'] ?? [])));
        $sessionsQuery = ClassSession::query()
            ->where('StudentClassID', $classId)
            ->whereIn('id', $sessionIds);
        if ($lockSessions) {
            $sessionsQuery->lockForUpdate();
        }
        $sessions = $sessionsQuery->get();
        if ($sessions->count() !== count($sessionIds)) {
            abort(response()->json([
                'message' => '部分堂次不存在於來源課程，未執行任何拆分。',
                'code' => 'split_contract_session_not_in_source',
            ], 422));
        }
        $usedStatuses = ClassSession::HELD_STATUSES;
        $invalidSessionIds = $sessions
            ->filter(fn (ClassSession $session): bool => !in_array(strtolower((string) $session->getAttribute('Status')), $usedStatuses, true))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
        if (!empty($invalidSessionIds)) {
            abort(response()->json([
                'message' => '只能選擇已使用的堂次；未上課排程不會搬到新合約。',
                'code' => 'split_contract_used_sessions_only',
                'session_ids' => $invalidSessionIds,
            ], 422));
        }
        $observedUsed = (int) (SessionDeductionService::batchObservedUsedSessions([$classId])[$classId] ?? 0);
        $oldSessionCount = (int) ($studentClass->getAttribute('SessionCount') ?? 0);
        $futureSessionCount = $oldSessionCount - $observedUsed;
        $sourceSessionCount = $observedUsed - count($sessionIds);
        $newSessionCount = $oldSessionCount - $sourceSessionCount;
        if ($oldSessionCount <= 0 || $observedUsed <= 0 || $futureSessionCount < 0 || $sourceSessionCount < 1 || $newSessionCount < 1) {
            abort(response()->json([
                'message' => '目前使用量無法形成至少 1 堂的舊合約與新合約，請重新檢查選取堂次。',
                'code' => 'split_contract_invalid_balance',
                'observed_used_sessions' => $observedUsed,
            ], 422));
        }
        $rate = (float) ($studentClass->getAttribute('Rate') ?? 0);
        $sourceCharge = (int) round($rate * $sourceSessionCount);
        $newCharge = (int) round($rate * $newSessionCount);
        return [
            'session_ids' => $sessionIds,
            'selected_session_count' => count($sessionIds),
            'start_date' => Carbon::parse($data['start_date'])->toDateString(),
            'observed_used_sessions' => $observedUsed,
            'old_session_count' => $oldSessionCount,
            'old_charge' => (int) ($studentClass->getAttribute('Charge') ?? 0),
            'source_session_count' => $sourceSessionCount,
            'source_charge' => $sourceCharge,
            'new_session_count' => $newSessionCount,
            'new_charge' => $newCharge,
            'future_session_count' => $futureSessionCount,
        ];
    }
    /**
     * Order-independent equality for weekly slots (#4098).
     * A resubmit of the same Mon/Sun pair as Sun/Mon must still count as no added load.
     *
     * @param  array<int, array{day_of_week: int, start_time: string, end_time: string}>  $a
     * @param  array<int, array{day_of_week: int, start_time: string, end_time: string}>  $b
     */
    private function sameRecurringSlots(array $a, array $b): bool
    {
        $normalize = static function (array $slots): array {
            usort($slots, static function ($x, $y) {
                $c = ((int) ($x['day_of_week'] ?? 0)) <=> ((int) ($y['day_of_week'] ?? 0));
                if ($c !== 0) {
                    return $c;
                }
                $c = strcmp((string) ($x['start_time'] ?? ''), (string) ($y['start_time'] ?? ''));
                if ($c !== 0) {
                    return $c;
                }

                return strcmp((string) ($x['end_time'] ?? ''), (string) ($y['end_time'] ?? ''));
            });

            // usort already reindexes 0..n-1; array_values would be a no-op (PHPStan).
            return $slots;
        };

        return $normalize($a) === $normalize($b);
    }

    /** True when the candidate's active window starts no earlier and ends no later than the stored one. */
    private function activeWindowWithin(StudentClass $old, StudentClass $candidate): bool
    {
        $endOf = static fn (StudentClass $c): ?string => $c->getAttribute('ScheduleMode') === 'date'
            ? ContractSessionSchedule::normalizeDateString($c->getAttribute('EndDate'))
            : null;
        $oldStart = ContractSessionSchedule::normalizeDateString($old->getAttribute('StartDate'));
        $newStart = ContractSessionSchedule::normalizeDateString($candidate->getAttribute('StartDate'));
        $oldEnd = $endOf($old);
        $newEnd = $endOf($candidate);

        return ($oldStart === null || ($newStart !== null && $newStart >= $oldStart))
            && ($oldEnd === null || ($newEnd !== null && $newEnd <= $oldEnd));
    }

    /** 轉課 slot/teacher conflicts for the new contract (source's own slots excluded). */
    private function transferScheduleConflicts(StudentClass $source, array $plan): array
    {
        if (empty($plan['slots']) && empty($plan['teacher_id'])) {
            return [];
        }
        $teacherId = (int) ($plan['teacher_id'] ?? $source->getAttribute('TeacherID'));
        $campusId = $source->teachingCampusId();
        $slots = $plan['slots'] ?: ContractSessionSchedule::resolveScheduleSlotsForRebuild($source);
        $recurring = [];
        foreach ($slots as $slot) {
            $start = substr((string) data_get($slot, 'time', ''), 0, 5);
            $weekday = (int) data_get($slot, 'weekday', 0);
            if ($start === '' || $weekday < 1 || $weekday > 7) {
                continue;
            }
            $recurring[] = [
                'day_of_week' => $weekday,
                'start_time' => $start,
                'end_time' => Carbon::createFromFormat('H:i', $start)
                    ->addMinutes(max(30, (int) data_get($slot, 'duration_minutes', 120)))->format('H:i'),
            ];
        }

        return $this->scheduleGuardService->validateRecurringCourse([
            'teacher_id' => $teacherId,
            'class_type' => (string) ($source->getAttribute('ClassType') ?: 'one_on_one'),
            'room_id' => $source->getAttribute('room_id') ? (int) $source->getAttribute('room_id') : null,
            'branch_id' => $campusId,
            'slots' => $recurring,
            'exclude_student_class_id' => (int) $source->getAttribute('ID'),
            'exclude_student_id' => (int) $source->getAttribute('StudentID') ?: null,
            'start_date' => $plan['start_date'],
            // applyTransfer() syncs the moved rows with these slots/duration only when slots are given (#3502).
            'contract_sync' => $plan['slots'] ? ['slots' => $plan['slots'], 'duration' => max(30, (int) ($plan['slots'][0]['duration_minutes'] ?? $source->getAttribute('SessionDuration') ?? 120))] : null,
        ]);
    }

    private function splitContractPreviewPayload(array $plan): array
    {
        return [
            'selected_session_count' => $plan['selected_session_count'],
            'source_course' => [
                'session_count' => $plan['old_session_count'],
                'charge' => $plan['old_charge'],
                'remaining_sessions' => max(0, $plan['old_session_count'] - $plan['observed_used_sessions']),
            ],
            'source_correction' => [
                'session_count' => $plan['source_session_count'],
                'charge' => $plan['source_charge'],
            ],
            'new_course' => [
                'session_count' => $plan['new_session_count'],
                'charge' => $plan['new_charge'],
                'transferred_session_count' => $plan['selected_session_count'],
                'future_session_count' => $plan['future_session_count'],
            ],
        ];
    }
    private function buildSplitContractPayload(StudentClass $source, array $plan): array
    {
        $duration = max(30, (int) ($source->getAttribute('SessionDuration') ?? 120));
        return [
            'StudentID' => (int) $source->getAttribute('StudentID'),
            'GradeID' => (int) ($source->getAttribute('GradeID') ?? 1),
            'SubjectID' => (int) ($source->getAttribute('SubjectID') ?? 1),
            'TeacherID' => (int) ($source->getAttribute('TeacherID') ?? 0),
            'by1' => (int) ($source->getAttribute('by1') ?? 1),
            'Period' => (int) ($source->getAttribute('Period') ?? 4),
            'StartDate' => $plan['start_date'],
            'EndDate' => null,
            'week' => $source->getAttribute('week'),
            'time' => $source->getAttribute('time'),
            'week1' => $source->getAttribute('week1'),
            'time1' => $source->getAttribute('time1'),
            'week2' => $source->getAttribute('week2'),
            'time2' => $source->getAttribute('time2'),
            'week3' => $source->getAttribute('week3'),
            'time3' => $source->getAttribute('time3'),
            'week4' => $source->getAttribute('week4'),
            'time4' => $source->getAttribute('time4'),
            'week5' => $source->getAttribute('week5'),
            'time5' => $source->getAttribute('time5'),
            'week6' => $source->getAttribute('week6'),
            'time6' => $source->getAttribute('time6'),
            'duration1' => $source->getAttribute('duration1'),
            'duration2' => $source->getAttribute('duration2'),
            'duration3' => $source->getAttribute('duration3'),
            'duration4' => $source->getAttribute('duration4'),
            'duration5' => $source->getAttribute('duration5'),
            'duration6' => $source->getAttribute('duration6'),
            'TotalHours' => (int) round(($plan['new_session_count'] * $duration) / 60),
            'Memo' => $source->getAttribute('Memo'),
            'Charge' => $plan['new_charge'],
            'Pay' => 0,
            'PayDate' => null,
            'Paid' => 0,
            'Disconunt' => $source->getAttribute('Disconunt'),
            'Rate' => (float) ($source->getAttribute('Rate') ?? 0),
            'rate_unit' => 'session',
            'LearnTimeID' => $source->getAttribute('LearnTimeID'),
            'room_id' => $source->getAttribute('room_id'),
            'settlement_day' => $source->getAttribute('settlement_day'),
            'monthly_sessions' => $source->getAttribute('monthly_sessions'),
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => $plan['new_session_count'],
            'SessionDuration' => $duration,
            'RemainingSessions' => $plan['new_session_count'],
            'ClassType' => $source->getAttribute('ClassType') ?: 'one_on_one',
            'UsedSessions' => 0,
            'standard_lesson_minutes' => $source->standard_lesson_minutes,
            'deduction_basis' => $source->deduction_basis,
        ];
    }
    /**
     * 轉課 by cutover date: sessions before start_date stay on the old contract,
     * sessions on/after it move (same ids, with their LR / sign-ins / schedule rows)
     * to a new contract carrying the new subject/teacher/slot. Preview runs the very
     * same code inside a rolled-back transaction, so preview == execution.
     */
    private function transferByCutover(StudentClass $studentClass, array $data, bool $preview)
    {
        DB::beginTransaction();
        try {
            $out = $this->applyTransfer($studentClass, $data, $preview);
            $preview ? DB::rollBack() : DB::commit();

            return response()->json($out, $preview ? 200 : 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    private function assertTransferEligible(StudentClass $c): void
    {
        $fail = fn (string $code, string $msg, int $status = 422) => abort(response()->json(['message' => $msg, 'code' => $code], $status));
        $id = (int) $c->getAttribute('ID');
        if ((string) ($c->getAttribute('ScheduleMode') ?? 'count') !== 'count' || strtolower((string) ($c->getAttribute('rate_unit') ?? 'session')) !== 'session') {
            $fail('split_contract_count_mode_only', '只有堂數制、按堂計費的課程可以轉課。');
        }
        if ($c->isPartOfPackage()) {
            $fail('split_contract_package_forbidden', '共用課程包請使用方案調整流程。');
        }
        if ($c->isTerminalMoneyClosure()
            || ($c->hasDeductionHistory() && (string) ($c->getAttribute('closed_reason') ?? '') === 'usage_settled')) {
            $fail('split_contract_usage_settled', '此課程已提前結清，無法轉課。');
        }
        $hasPayment = Payment::query()->join('Invoice', 'Invoice.id', '=', 'Payment.InvoiceID')
            ->where('Invoice.StudentClassID', $id)
            ->where(fn ($q) => $q->whereNull('Invoice.Status')->orWhere('Invoice.Status', '!=', 'void'))
            ->where('Payment.Amount', '>', 0)->exists();
        if (PaymentReport::query()->where('StudentClassID', $id)->where('status', 'pending')->exists()) {
            $fail('split_contract_paid_locked', '此課程有待處理的繳費回報，請先完成或作廢該筆回報。', 409);
        }
        if ($hasPayment && (int) ($c->getAttribute('Paid') ?? 0) !== 1) {
            $fail('transfer_paid_not_simple', '課程未標記已繳但有收款紀錄，請改用帳務更正流程。');
        }
    }

    private function applyTransfer(StudentClass $studentClass, array $data, bool $preview): array
    {
        $source = StudentClass::query()->where('ID', $studentClass->getKey())->lockForUpdate()->first();
        if (!$source) {
            abort(404);
        }
        $this->assertTransferEligible($source);
        $cid = (int) $source->getAttribute('ID');
        $start = Carbon::parse($data['start_date'])->toDateString();
        $oldTeacher = (int) $source->getAttribute('TeacherID');
        $newTeacher = (int) ($data['teacher_id'] ?? $oldTeacher);
        $newSubjectId = (int) ($data['subject_id'] ?? $source->getAttribute('SubjectID'));

        $sessions = ClassSession::query()->where('StudentClassID', $cid)
            ->whereRaw("COALESCE(Status, '') != 'cancelled'")->lockForUpdate()->get();
        $isMoving = fn ($x) => ContractSessionSchedule::normalizeDateString($x->getAttribute('SessionDate')) >= $start;
        $unmarked = $sessions->reject($isMoving)->filter(fn ($x) => (string) $x->getAttribute('Status') === 'scheduled');
        if ($unmarked->isNotEmpty()) {
            abort(response()->json([
                'message' => '轉課日之前還有未點名的堂次，請先點名或取消，或把轉課日改到這些堂次之後。',
                'code' => 'transfer_unmarked_sessions_before_cutover',
            ], 422));
        }
        $movingIds = $sessions->filter($isMoving)->pluck('id')->map(fn ($i) => (int) $i)->values()->all();

        $slots = $data['slots'] ?? null;
        $previousSlots = ContractSessionSchedule::resolveScheduleSlotsForRebuild($source);
        $conflicts = $this->transferScheduleConflicts($source, ['slots' => $slots, 'teacher_id' => $data['teacher_id'] ?? null, 'start_date' => $start]);
        if (!empty($conflicts)) {
            abort(response()->json([
                'message' => $conflicts[0]['message'] ?? '新老師在新時段已有其他課程或已達人數上限',
                'code' => 'teacher_schedule_conflict', 'conflicts' => $conflicts,
            ], 409));
        }

        $duration = max(30, (int) ($slots[0]['duration_minutes'] ?? $source->getAttribute('SessionDuration') ?? 120));
        $new = $this->createStudentClassRecordResilient(array_merge(
            $this->buildSplitContractPayload($source, ['start_date' => $start, 'new_session_count' => 0, 'new_charge' => 0]),
            ['SubjectID' => $newSubjectId, 'TeacherID' => $newTeacher, 'SessionDuration' => $duration],
            ContractSessionSchedule::fixedSlotColumns($slots)
        ));
        $newId = (int) $new->getAttribute('ID');
        $new->setAttribute('scheduling_policy', $source->getAttribute('scheduling_policy') ?: 'auto_recurrence');

        // Move the cutover sessions together with their history.
        $subjectName = (string) (DB::table('Subject')->where('id', $newSubjectId)->value('Subject_Name') ?? '');
        if ($movingIds) {
            ClassSession::query()->whereIn('id', $movingIds)->update(['StudentClassID' => $newId]);
            $lrs = LearningRecord::query()->whereIn('ClassSessionID', $movingIds);
            $subjectName !== '' ? $lrs->update(['StudentClassID' => $newId, 'Subject' => $subjectName]) : $lrs->update(['StudentClassID' => $newId]);
            StudentSignIn::query()->whereIn('ClassSessionID', $movingIds)->update(['StudentClassID' => $newId]);
        }
        $rows = DB::table('schedules')->where('student_course_id', $cid)->whereDate('schedule_date', '>=', $start);
        $subjectName !== '' ? $rows->update(['student_course_id' => $newId, 'subject' => $subjectName]) : $rows->update(['student_course_id' => $newId]);

        $oldCount = (int) ($source->getAttribute('SessionCount') ?? 0);
        $used = (int) (SessionDeductionService::batchObservedUsedSessions([$cid])[$cid] ?? 0);
        $remaining = $oldCount - $used;
        // in-app #449: used = 0 is a whole-contract move (the old side keeps 0 lessons / 0 charge and the
        // whole paid balance carries over); only a contract with nothing left to move is refused.
        if ($used < 0 || $remaining < 1) {
            abort(response()->json([
                'message' => '這份合約在轉課日之後已沒有剩餘堂數可轉，請重新選擇轉課日。',
                'code' => 'split_contract_invalid_balance', 'observed_used_sessions' => $used,
            ], 422));
        }
        $rate = (float) ($source->getAttribute('Rate') ?? 0);
        $sourceCharge = (int) round($rate * $used);
        $newCharge = (int) round($rate * $remaining);
        $plan = ['source_charge' => $sourceCharge, 'new_session_count' => $remaining, 'new_charge' => $newCharge, 'start_date' => $start];

        if ((int) ($source->getAttribute('Paid') ?? 0) === 1) {
            $plan['paid'] = $this->paidTransferPlan($source, $oldCount, $sourceCharge, $newCharge, $rate);
        }
        $source->setAttribute('SessionCount', $used);
        $source->setAttribute('Charge', $sourceCharge);
        if ($used === 0) {
            $source->setAttribute('closed_reason', 'completed'); // emptied shell: history, not a live 0-lesson chip
        }
        $source->save();
        $new->setAttribute('SessionCount', $remaining);
        $new->setAttribute('Charge', $newCharge);
        $new->setAttribute('TotalHours', (int) round(($remaining * $duration) / 60));
        $new->save();
        $this->afterTransferMoney($source, $new, $plan, $data);

        // Re-time not-yet-taught moved sessions to the new slot, then top up / trim to the new balance.
        $newSlots = $slots ?: $previousSlots;
        if ($slots) {
            $this->contractSchedule->syncFutureScheduledSessionTimes($newId, $newSlots, $duration, $previousSlots);
        }
        $new->refresh();
        $this->contractSchedule->extendSessionsIfNeeded($new, $remaining);
        $this->contractSchedule->cancelExcessScheduledSessions($newId, $remaining);
        if ($newTeacher !== $oldTeacher) {
            ContractTeacherChangeCascade::syncFutureScheduleTeachersAfterContractTeacherChange($newId, $oldTeacher, $newTeacher);
            ContractTeacherChangeCascade::alignMutableLearningRecordTeachersAfterContractTeacherChange($newId, $oldTeacher, $newTeacher, $this->currentActorId(), $start);
        }
        SessionDeductionService::recomputeCounters($cid);
        SessionDeductionService::recomputeCounters($newId);
        $last = ClassSession::query()->where('StudentClassID', $newId)->whereRaw("COALESCE(Status, '') != 'cancelled'")->max('SessionDate');
        if ($last) {
            $new->setAttribute('EndDate', ContractSessionSchedule::normalizeDateString($last));
            $new->save();
        }
        $this->linkTransferGroup($source, $new, $start);
        if (!$preview) {
            SecurityAuditEvent::append('student_class.contract_transfer', 'success', [
                'campus_id' => $source->student?->CampusID, 'actor_type' => 'user',
                'actor_id' => request()->attributes->get('auth_user')?->id,
                'subject_type' => 'student_class', 'subject_id' => $cid,
            ], [
                'source_course_id' => $cid, 'new_course_id' => $newId, 'cutover_date' => $start,
                'moved_session_count' => count($movingIds), 'used_session_count' => $used,
                'transferred_remaining_sessions' => $remaining,
                'source_charge' => $sourceCharge, 'new_charge' => $newCharge,
                'subject_before' => (int) $source->getAttribute('SubjectID'), 'subject_after' => $newSubjectId,
                'teacher_before' => $oldTeacher, 'teacher_after' => $newTeacher,
                'reason_hash' => hash('sha256', (string) ($data['reason'] ?? '')),
                'transfer_amount' => (int) ($plan['paid']['transfer_amount'] ?? 0),
            ] + ($plan['paid_result'] ?? []));
        }
        $new->refresh();

        return [
            'message' => '轉課完成：轉課日之前的堂次留在舊合約，之後的堂次（含紀錄）轉到新合約。',
            'moved_session_count' => count($movingIds),
            'source_correction' => ['session_count' => $used, 'charge' => $sourceCharge],
            'source_course' => ['id' => $cid, 'session_count' => $used, 'charge' => $sourceCharge],
            'new_course' => ['id' => $newId, 'session_count' => $remaining, 'charge' => $newCharge, 'moved_session_count' => count($movingIds)],
            'paid_transfer' => isset($plan['paid']) ? ['transfer_amount' => $plan['paid']['transfer_amount'], 'receipt_no' => $plan['paid']['receipt_no']] : null,
        ];
    }

    /** Paid: carry the balance over with linked transfer rows; unpaid: shrink the open invoice to the used part. */
    private function afterTransferMoney(StudentClass $source, StudentClass $new, array &$plan, array $data): void
    {
        if (!empty($plan['paid'])) {
            $this->recordPaidContractTransfer($source, $new, $plan);

            return;
        }
        $invoices = Invoice::query()->where('StudentClassID', $source->getAttribute('ID'))
            ->where(fn ($q) => $q->whereNull('Status')->orWhere('Status', '!=', 'void'))->lockForUpdate()->get();
        foreach ($invoices as $invoice) {
            $invoice->setAttribute('TotalAmount', $plan['source_charge']);
            $invoice->save();
            InvoiceItem::query()->where('InvoiceID', $invoice->getKey())
                ->where('StudentClassID', $source->getAttribute('ID'))->update(['Amount' => $plan['source_charge']]);
        }
    }

    /** Keep old and new contracts together in the continuity group (mixed-subject groups have subject_id = null). */
    private function linkTransferGroup(StudentClass $source, StudentClass $new, string $start): void
    {
        $srcId = (int) $source->getAttribute('ID');
        $scope = ['mode' => 'all', 'campus_ids' => []]; // access already authorized
        $actorId = request()->attributes->get('auth_user')?->id;
        $actorId = $actorId ? (int) $actorId : null;
        $continuity = app(\App\Services\CourseContinuityService::class);
        $row = ['student_class_id' => (int) $new->getAttribute('ID'), 'relation_type' => 'replacement',
            'effective_from' => $start, 'decision_reason' => '轉課：轉課日之後的堂次轉入新合約'];
        $subjectChanged = (int) $new->getAttribute('SubjectID') !== (int) $source->getAttribute('SubjectID');
        $member = \App\Models\CourseContractGroupMember::query()->where('student_class_id', $srcId)->first();
        $group = $member ? \App\Models\CourseContractGroup::query()->whereKey($member->group_id)->lockForUpdate()->first() : null;
        if ($group) {
            if ($subjectChanged && $group->subject_id) {
                $group->subject_id = null;
                $group->save();
            }
            $continuity->addMember($group, $row, $actorId, $scope);
        } else {
            $continuity->createGroup([
                'student_id' => (int) $source->getAttribute('StudentID'),
                'campus_id' => (int) (DB::table('Student')->where('id', (int) $source->getAttribute('StudentID'))->value('CampusID') ?? 0),
                'subject_id' => $subjectChanged ? null : (int) $source->getAttribute('SubjectID'),
                'members' => [['student_class_id' => $srcId, 'relation_type' => 'original'], $row],
            ], $actorId, $scope);
        }
    }

    /**
     * Strict eligibility for carrying a PAID balance across a 轉課. Only the plain
     * case (one paid invoice == full contract price, no discount) is supported;
     * everything else must use billing correction.
     */
    private function paidTransferPlan(StudentClass $course, int $oldCount, int $sourceCharge, int $newCharge, float $rate): array
    {
        $refuse = fn (string $why) => abort(response()->json([
            'message' => '此課程的收款情況較特殊（' . $why . '），無法自動轉課，請改用帳務更正流程。',
            'code' => 'transfer_paid_not_simple',
        ], 422));
        $classId = (int) $course->getAttribute('ID');
        $fullCharge = (int) round($rate * $oldCount);
        if ((int) ($course->getAttribute('Paid') ?? 0) !== 1) {
            $refuse('課程未標記已繳但有收款紀錄');
        }
        if ((int) ($course->getAttribute('Disconunt') ?? 0) !== 0 || (int) ($course->getAttribute('Charge') ?? 0) !== $fullCharge) {
            $refuse('有折扣或金額與堂數×單價不符');
        }
        $invoices = Invoice::query()->where('StudentClassID', $classId)
            ->where(function ($q) { $q->whereNull('Status')->orWhere('Status', '!=', 'void'); })
            ->lockForUpdate()->get();
        if ($invoices->count() !== 1) {
            $refuse('帳單數量不是一張');
        }
        $invoice = $invoices->first();
        $payments = Payment::query()->where('InvoiceID', $invoice->getKey())->orderBy('id')->get();
        $net = (int) $payments->sum(fn ($p) => (int) $p->Amount);
        if ((int) $invoice->TotalAmount !== $fullCharge || (int) $invoice->PaidAmount !== $fullCharge
            || $net !== $fullCharge || $payments->contains(fn ($p) => (string) $p->Method === 'void' || (int) $p->Amount < 0)) {
            $refuse('帳單金額、已收金額與課程總價不一致或有沖銷紀錄');
        }
        if ($fullCharge - $sourceCharge !== $newCharge) {
            $refuse('金額無法平均切分');
        }
        $report = PaymentReport::query()->where('StudentClassID', $classId)->where('status', 'confirmed')->orderByDesc('id')->first();
        $receipt = $report
            ? 'RCPT-' . ($report->payment_date ? $report->payment_date->format('Ym') : 'LEGACY') . '-' . str_pad((string) $report->getKey(), 6, '0', STR_PAD_LEFT)
            : null;

        return [
            'invoice_id' => (int) $invoice->getKey(),
            'paid_amount' => $fullCharge,
            'transfer_amount' => $newCharge,
            'receipt_no' => $receipt,
            'pay_date' => ContractSessionSchedule::normalizeDateString($course->getAttribute('PayDate')),
        ];
    }

    /**
     * Paid 轉課 money flow. The original Payment / receipt / payment_report are never
     * edited; the carry-over is a linked pair of non-cash ledger rows:
     *   source invoice: Payment -X 'transfer_out'   (reads as a reversal in existing ledgers)
     *   new invoice   : Payment +X 'transfer_in'    (invoice created already paid)
     * Both invoices then balance: source total = paid = used*rate, new total = paid = remaining*rate.
     */
    private function recordPaidContractTransfer(StudentClass $source, StudentClass $new, array &$plan): void
    {
        $paid = $plan['paid'];
        $x = (int) $paid['transfer_amount'];
        $srcId = (int) $source->getAttribute('ID');
        $newId = (int) $new->getAttribute('ID');
        $paidAt = $paid['pay_date'] ?: Carbon::today()->toDateString();
        $receipt = $paid['receipt_no'] ? '原收據 ' . $paid['receipt_no'] : '原收據無編號';

        $invoice = Invoice::query()->where('id', (int) $paid['invoice_id'])->lockForUpdate()->first();
        if (!$invoice) {
            abort(404);
        }
        $invoice->setAttribute('TotalAmount', $plan['source_charge']);
        $invoice->setAttribute('PaidAmount', $plan['source_charge']);
        $invoice->save();
        InvoiceItem::query()->where('InvoiceID', $invoice->getKey())->where('StudentClassID', $srcId)
            ->update(['Amount' => $plan['source_charge']]);
        $out = Payment::query()->create([
            'InvoiceID' => $invoice->getKey(),
            'Amount' => -$x,
            'PaidAt' => $paidAt,
            'Method' => 'transfer_out',
            'Note' => mb_substr("轉課轉出 {$x} 元至新合約#{$newId}（{$receipt}；轉課日 {$plan['start_date']}）", 0, 255),
        ]);

        $newInvoice = Invoice::query()->create([
            'StudentID' => (int) $new->getAttribute('StudentID'),
            'StudentClassID' => $newId,
            'IssueDate' => Carbon::today()->toDateString(),
            'DueDate' => Carbon::today()->toDateString(),
            'TotalAmount' => $x,
            'PaidAmount' => $x,
            'ScheduleModeAtIssue' => 'count',
            'Status' => 'paid',
            'Note' => mb_substr("轉課轉入：自合約#{$srcId}（{$receipt}）", 0, 255),
        ]);
        InvoiceItem::query()->create([
            'InvoiceID' => $newInvoice->getKey(),
            'StudentClassID' => $newId,
            'Description' => '轉課轉入：剩餘 ' . (int) $plan['new_session_count'] . ' 堂',
            'Amount' => $x,
        ]);
        $in = Payment::query()->create([
            'InvoiceID' => $newInvoice->getKey(),
            'Amount' => $x,
            'PaidAt' => $paidAt,
            'Method' => 'transfer_in',
            'Note' => mb_substr("轉課轉入 {$x} 元，來源合約#{$srcId} 帳單#{$invoice->getKey()} 付款#{$out->getKey()}（{$receipt}）", 0, 255),
        ]);
        $new->setAttribute('Paid', 1);
        $new->setAttribute('PayDate', $paidAt);
        $new->save();
        if ((int) ($source->getAttribute('Pay') ?? 0) === (int) $paid['paid_amount']) {
            $source->setAttribute('Pay', $plan['source_charge']);
            $source->save();
        }
        $plan['paid_result'] = ['source_invoice_id' => (int) $invoice->getKey(), 'new_invoice_id' => (int) $newInvoice->getKey(),
            'transfer_out_payment_id' => (int) $out->getKey(), 'transfer_in_payment_id' => (int) $in->getKey()];
    }

    private function purchaseSlotRules(string $prefix = ''): array
    {
        $key = $prefix . 'day_time_slots';
        return [
            $prefix . 'teacher_id' => 'nullable|integer|min:1|prohibited_if:mode,renew_monthly',
            $key => 'nullable|array|min:1|max:7|prohibited_if:mode,renew_monthly',
            "$key.*" => 'required|array:day,start_time,duration_minutes',
            "$key.*.day" => 'required|integer|min:1|max:7',
            "$key.*.start_time" => 'required|date_format:H:i',
            "$key.*.duration_minutes" => 'required|integer|min:30|max:480',
        ];
    }

    private const RAW_PAYLOAD_PROTECTED_FIELDS = ['UsedSessions', 'PurchasedMinutes', 'RemainingMinutes', 'closed_reason',
        'settlement_locked_at', 'settlement_snapshot', 'PackageID', 'PackageTotalSessions', 'PackageName', 'trial_converted_to_id', 'purchase_request_key'];

    private function mapFrontendPayload(Request $request): array
    {
        $input = $request->json()->all();
        $firstRow = $request->json('0');
        if (is_array($firstRow)) {
            $input = $firstRow;
        }

        // If no translation needed (e.g. standard backend request), return straight away
        if (isset($input['StudentID'])) {
            // Counters, closure, settlement and package links change only through their own audited flows (2026-11-17).
            $protected = array_values(array_intersect(array_keys($input), self::RAW_PAYLOAD_PROTECTED_FIELDS));
            if ($protected !== []) {
                abort(response()->json(['message' => '這些欄位要用專門的功能修改（點名、確認不收、結清、套裝、轉正），不能直接改：' . implode('、', $protected) . '。沒有修改任何資料。',
                    'code' => 'protected_contract_fields', 'fields' => $protected], 422));
            }
            return $input;
        }

        $frontendSubject = $input['subject'] ?? 'Math';
        $subjectId = FrontendSubjectIdResolver::resolve($frontendSubject);
        if (!$subjectId) {
            $subjectId = 66;
        }

        $mappedData = [];
        if (isset($input['student_id'])) $mappedData['StudentID'] = $input['student_id'];
        if (isset($input['teacher_id'])) $mappedData['TeacherID'] = $input['teacher_id'];
        if (isset($input['subject'])) $mappedData['SubjectID'] = $subjectId;
        if (isset($input['class_type'])) $mappedData['ClassType'] = $input['class_type'];
        if (array_key_exists('trial_target_class_type', $input)) {
            $mappedData['trial_target_class_type'] = $input['trial_target_class_type'] === '' ? null : $input['trial_target_class_type'];
        }
        if (isset($input['payment_type'])) $mappedData['ScheduleMode'] = ($input['payment_type'] === 'session') ? 'count' : 'date';
        if (array_key_exists('scheduling_policy', $input)) {
            $mappedData['scheduling_policy'] = (string) $input['scheduling_policy'];
        }
        if (isset($input['rate_per_30min'])) $mappedData['Rate'] = $input['rate_per_30min'];
        if (array_key_exists('rate_unit', $input)) $mappedData['rate_unit'] = $input['rate_unit'];
        if (isset($input['duration_hours'])) $mappedData['SessionDuration'] = (int) round((float) $input['duration_hours'] * 60);
        // RFC non-standard duration D1/D2: the billing standard is its own per-course
        // field, kept separate from SessionDuration (the scheduling default).
        if (array_key_exists('standard_lesson_minutes', $input)) {
            $mappedData['standard_lesson_minutes'] = ($input['standard_lesson_minutes'] === null || $input['standard_lesson_minutes'] === '')
                ? null
                : (int) $input['standard_lesson_minutes'];
        }
        if (isset($input['deduction_basis'])) $mappedData['deduction_basis'] = (string) $input['deduction_basis'];
        if (isset($input['sessions_purchased'])) $mappedData['SessionCount'] = $input['sessions_purchased'];
        if (isset($input['remaining_sessions'])) $mappedData['RemainingSessions'] = $input['remaining_sessions'];
        if (isset($input['status'])) $mappedData['Stop'] = $input['status'] === 'inactive' ? 1 : 0;
        // paid_at is the source of truth for Paid when the key is present in the payload:
        //   - set a date   → PayDate=that date, Paid=1
        //   - explicit null/empty → PayDate=null, Paid=0 (UX: 清空繳費日期 = 改為未繳費)
        //   - key omitted  → do not touch Paid/PayDate
        // Callers that only edit other fields (Memo, 排課…) must not include paid_at
        // in the payload if they do not want to change the payment status.
        if (array_key_exists('paid_at', $input)) {
            $mappedData['PayDate'] = $input['paid_at'] ?: null;
            $mappedData['Paid'] = !empty($input['paid_at']) ? 1 : 0;
        }
        // Explicit payment_status still wins over paid_at (e.g. 列表按鈕切換狀態).
        // Guard: when toggling to unpaid and NO paid_at key is present in the payload,
        // also clear PayDate to prevent Paid=0 / PayDate IS NOT NULL inconsistency.
        // (If paid_at was explicitly sent alongside payment_status, the paid_at block above
        // already controls PayDate and takes precedence.)
        if (isset($input['payment_status'])) {
            $mappedData['Paid'] = $input['payment_status'] === 'paid' ? 1 : 0;
            if ($input['payment_status'] === 'unpaid' && !array_key_exists('paid_at', $input)) {
                $mappedData['PayDate'] = null;
            }
        }
        if (array_key_exists('room_id', $input)) $mappedData['room_id'] = $input['room_id'] ? (int) $input['room_id'] : null;
        if (array_key_exists('settlement_day', $input)) $mappedData['settlement_day'] = $input['settlement_day'] !== null && $input['settlement_day'] !== '' ? (int) $input['settlement_day'] : null;
        if (array_key_exists('monthly_sessions', $input)) $mappedData['monthly_sessions'] = $input['monthly_sessions'] !== null && $input['monthly_sessions'] !== '' ? (int) $input['monthly_sessions'] : null;
        if (array_key_exists('end_date', $input)) $mappedData['EndDate'] = $input['end_date'] ?: null;
        if (array_key_exists('Memo', $input)) $mappedData['Memo'] = $input['Memo'];
        if (array_key_exists('memo', $input)) $mappedData['Memo'] = $input['memo'];

        // Default constraints for creation only
        if ($request->isMethod('post')) {
            $classType = $input['class_type'] ?? 'one_on_one';
            $by1Map = ['one_on_one' => 1, 'one_on_two' => 2, 'one_on_three' => 3, 'tutoring' => 4, 'trial' => 1];
            $mappedData['by1'] = $by1Map[$classType] ?? 1;

            $mappedData['StartDate'] = $input['first_class_date'] ?? now()->toDateString();
            $mappedData['GradeID'] = 1;
            if (isset($mappedData['StudentID'])) {
                try {
                    $gradeId = \App\Models\Student::where('id', $mappedData['StudentID'])->value('GradeID');
                    if ($gradeId) $mappedData['GradeID'] = $gradeId;
                } catch (\Throwable $e) {
                    // GradeID column may not exist in Student table
                }
            }
        }

        if (($request->isMethod('put') || $request->isMethod('patch')) && !empty($input['first_class_date'])) {
            $mappedData['StartDate'] = $input['first_class_date'];
        }

        // Handle days + time slots for both create and update.
        $dayTimeSlots = $this->normalizeDayTimeSlotsInput($input['day_time_slots'] ?? []);
        $dayTimeSlots = $this->backfillMissingSelectedDaySlots(
            $dayTimeSlots,
            $input['days_of_week'] ?? [],
            $input['start_time'] ?? null,
            $input['duration_hours'] ?? null
        );
        if (empty($dayTimeSlots)) {
            $startTime = $input['start_time'] ?? null;
            $daysOfWeek = $input['days_of_week'] ?? null;
            if ($startTime && is_array($daysOfWeek) && !empty($daysOfWeek)) {
                $dayTimeSlots = array_map(fn ($d) => [
                    'day' => (int) $d,
                    'start_time' => substr((string) $startTime, 0, 5),
                ], $daysOfWeek);
            } elseif (isset($input['day_of_week']) && $startTime) {
                $dayTimeSlots = [[
                    'day' => (int) $input['day_of_week'],
                    'start_time' => substr((string) $startTime, 0, 5),
                ]];
            }
            $dayTimeSlots = $this->normalizeDayTimeSlotsInput($dayTimeSlots);
        }

        if (!empty($dayTimeSlots)) {
            for ($i = 1; $i <= 6; $i++) {
                $mappedData["week{$i}"] = null;
                $mappedData["time{$i}"] = null;
                $mappedData["duration{$i}"] = null;
            }
            $primary = $dayTimeSlots[0];
            $mappedData['week'] = (int) $primary['day'];
            $mappedData['time'] = substr((string) $primary['start_time'], 0, 5) . ':00';
            if (!empty($primary['duration_minutes']) && (int) $primary['duration_minutes'] >= 30) {
                $mappedData['SessionDuration'] = (int) $primary['duration_minutes'];
            }
            $rest = array_slice($dayTimeSlots, 1);
            foreach ($rest as $j => $slot) {
                if ($j >= 6) {
                    break;
                }
                $n = $j + 1;
                $mappedData['week' . $n] = (int) $slot['day'];
                $mappedData['time' . $n] = substr((string) $slot['start_time'], 0, 5) . ':00';
                if (!empty($slot['duration_minutes']) && (int) $slot['duration_minutes'] >= 30) {
                    $mappedData['duration' . $n] = (int) $slot['duration_minutes'];
                }
            }
            $mappedData['ScheduleSlots'] = array_map(fn ($slot) => [
                'weekday' => (int) $slot['day'],
                'time' => substr((string) $slot['start_time'], 0, 5),
                'duration_minutes' => !empty($slot['duration_minutes']) ? (int) $slot['duration_minutes'] : null,
            ], $dayTimeSlots);
        }

        return $mappedData;
    }

    private function syncLatestPaymentDateForCourse(StudentClass $studentClass, mixed $paidAt): void
    {
        if (empty($paidAt)) {
            return;
        }

        $normalizedDate = ContractSessionSchedule::normalizeDateString((string) $paidAt);
        if (!$normalizedDate) {
            return;
        }

        $invoiceIds = Invoice::query()
            ->where('StudentClassID', (int) $studentClass->ID)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->values()
            ->all();

        if (empty($invoiceIds)) {
            return;
        }

        $latestPayment = Payment::query()
            ->whereIn('InvoiceID', $invoiceIds)
            ->where('Amount', '>', 0)
            ->where('Method', '!=', 'void')
            ->orderByRaw("COALESCE(PaidAt, '0000-00-00') DESC")
            ->orderByDesc('id')
            ->first();

        if (!$latestPayment) {
            return;
        }

        $latestPayment->PaidAt = $normalizedDate;
        $latestPayment->save();

        PaymentReport::query()
            ->where('payment_id', (int) $latestPayment->id)
            ->where('status', 'confirmed')
            ->update(['payment_date' => $normalizedDate]);
    }

    /**
     * @param  array<int, array{day:int,start_time:string,duration_minutes?:int|null}>  $slots
     * @param  mixed  $rawDays
     * @return array<int, array{day:int,start_time:string,duration_minutes?:int|null}>
     */
    private function backfillMissingSelectedDaySlots(array $slots, $rawDays, $fallbackStartTime = null, $fallbackDurationHours = null): array
    {
        if (!is_array($rawDays)) {
            return $slots;
        }

        $selectedDays = array_values(array_unique(array_filter(array_map('intval', $rawDays), fn ($day) => $day >= 1 && $day <= 7)));
        if ($selectedDays === []) {
            return $slots;
        }

        $slotDays = [];
        foreach ($slots as $slot) {
            $slotDays[(int) ($slot['day'] ?? 0)] = true;
        }

        $fallbackTime = $fallbackStartTime
            ? substr((string) $fallbackStartTime, 0, 5)
            : ($slots[0]['start_time'] ?? '16:00');
        $fallbackDurationMinutes = null;
        if ($fallbackDurationHours !== null && (float) $fallbackDurationHours > 0) {
            $fallbackDurationMinutes = (int) round((float) $fallbackDurationHours * 60);
        }

        foreach ($selectedDays as $day) {
            if (isset($slotDays[$day]) || count($slots) >= 7) {
                continue;
            }
            $slots[] = [
                'day' => $day,
                'start_time' => $fallbackTime,
                'duration_minutes' => $fallbackDurationMinutes,
            ];
            $slotDays[$day] = true;
        }

        return $this->normalizeDayTimeSlotsInput($slots);
    }

    /**
     * @param  mixed  $rawSlots
     * @return array<int, array{day:int,start_time:string,duration_minutes?:int|null}>
     */
    private function normalizeDayTimeSlotsInput($rawSlots): array
    {
        if (!is_array($rawSlots)) {
            return [];
        }
        $out = [];
        foreach ($rawSlots as $slot) {
            if (!is_array($slot)) {
                continue;
            }
            if (count($out) >= 7) {
                break;
            }
            $day = (int) ($slot['day'] ?? 0);
            $startTime = trim((string) ($slot['start_time'] ?? ''));
            if ($day < 1 || $day > 7 || $startTime === '') {
                continue;
            }
            $durMin = isset($slot['duration_minutes']) && (int) $slot['duration_minutes'] >= 30
                ? (int) $slot['duration_minutes']
                : null;
            $out[] = [
                'day' => $day,
                'start_time' => substr($startTime, 0, 5),
                'duration_minutes' => $durMin,
            ];
        }

        return $out;
    }

    /**
     * Legacy mapFrontendPayload wrote slot 0 into both week/time and week1/time1; drop exact duplicate neighbors.
     *
     * @param  array<int, array{day:int,start_time:string,duration_hours:float|int}>  $slots
     * @return array<int, array{day:int,start_time:string,duration_hours:float|int}>
     */
    private function dedupeIdenticalConsecutiveDayTimeSlots(array $slots): array
    {
        if (count($slots) < 2) {
            return $slots;
        }
        $out = [$slots[0]];
        for ($i = 1; $i < count($slots); $i++) {
            $prev = $out[count($out) - 1];
            $cur = $slots[$i];
            if ((int) $prev['day'] === (int) $cur['day']
                && (string) $prev['start_time'] === (string) $cur['start_time']
                && (string) $prev['duration_hours'] === (string) $cur['duration_hours']
            ) {
                continue;
            }
            $out[] = $cur;
        }

        return $out;
    }

    /**
     * Rebuild upcoming class sessions when first class date is edited and no immutable history exists.
     *
     * @param  array<string, mixed>  $mapped
     * @param  array<int, array<string, mixed>>  $scheduleSlots
     * @return array<string, mixed>
     */
    private function maybeRebuildSessionsAfterUpdate(
        StudentClass $studentClass,
        ?string $previousStartDate,
        array $mapped,
        array $scheduleSlots = [],
        bool $forceRebuildIfMismatch = false,
        array $previousScheduleSlots = [],
        bool $keepPastWeekdays = false
    ): array {
        $scheduleUpdated = ContractSessionSchedule::scheduleFieldsPresentInMapped($mapped);

        if ($scheduleUpdated && $studentClass->scheduling_policy === ManualSessionBookingService::POLICY) {
            return ['rebuilt' => false, 'reason' => 'manual_occurrence_policy'];
        }
        // An existing weekly course only replans from today when its opening date is retained.
        // Both the full settings form and the time-only form may be retried.
        $ongoingSlotEdit = $keepPastWeekdays && $scheduleUpdated && $previousStartDate !== null
            && $previousStartDate < Carbon::today('Asia/Taipei')->toDateString();

        if (!array_key_exists('StartDate', $mapped)) {
            if (!$scheduleUpdated) {
                return ['rebuilt' => false, 'reason' => 'start_date_not_updated'];
            }

            $slots = ContractSessionSchedule::resolveScheduleSlotsForRebuild($studentClass, $scheduleSlots);
            if (empty($slots)) {
                return ['rebuilt' => false, 'reason' => 'schedule_slots_missing'];
            }

            $durationMinutes = max(30, (int) ($studentClass->SessionDuration ?? 120));
            $classId = (int) $studentClass->ID;

            // If immutable history exists (sign-in, approved record, attendance mark or a ledger
            // debit, #4455), do a safe partial sync (times only).
            if (ClassSessionDeleteGuard::courseHasProtectedHistory($classId)) {
                $updatedCount = $this->contractSchedule->syncFutureScheduledSessionTimes(
                    $classId,
                    $slots,
                    $durationMinutes,
                    $previousScheduleSlots
                );

                return [
                    'rebuilt' => false,
                    'reason' => 'history_exists',
                    'updated_future_sessions' => $updatedCount,
                ];
            }

            // A shared-package schedule edit must not turn a missing
            // first_class_date into a destructive historical rebuild. Sync
            // only mutable future rows, preserving past rows and contract
            // exceptions even when immutable history is not present yet.
            if ($studentClass->isPartOfPackage() || $ongoingSlotEdit) {
                $updatedCount = $this->contractSchedule->syncFutureScheduledSessionTimes(
                    $classId,
                    $slots,
                    $durationMinutes,
                    $previousScheduleSlots
                );

                return [
                    'rebuilt' => false,
                    'reason' => $studentClass->isPartOfPackage() ? 'future_schedule_synced' : 'past_schedule_preserved',
                    'updated_future_sessions' => $updatedCount,
                ];
            }

            $startDate = ContractSessionSchedule::normalizeDateString($studentClass->StartDate ?? null) ?: Carbon::today()->toDateString();
            $scheduleMode = (string) ($studentClass->ScheduleMode ?? 'count');
            $sessionCount = max(0, (int) ($studentClass->SessionCount ?? 0));
            $sessions = [];

            if ($scheduleMode === 'date') {
                $endDate = ContractSessionSchedule::normalizeDateString($studentClass->EndDate ?? null);
                if (!$endDate) {
                    return ['rebuilt' => false, 'reason' => 'end_date_missing'];
                }
                if ($endDate < $startDate) {
                    $endDate = $startDate;
                    $studentClass->EndDate = $endDate;
                    $studentClass->save();
                }
                $sessions = ContractSessionSchedule::buildSessionsFromWeeklySchedule(
                    $classId,
                    $startDate,
                    $endDate,
                    $slots,
                    $durationMinutes
                );
                if ($sessionCount > 0 && count($sessions) > $sessionCount) {
                    $sessions = array_slice($sessions, 0, $sessionCount);
                }
            } else {
                if ($sessionCount <= 0) {
                    return ['rebuilt' => false, 'reason' => 'session_count_missing'];
                }
                $sessions = ContractSessionSchedule::buildSessionsForCount(
                    $classId,
                    $startDate,
                    $sessionCount,
                    $slots,
                    $durationMinutes
                );
            }

            $sessionIds = ClassSession::where('StudentClassID', $classId)->pluck('id')->all();
            if (!empty($sessionIds)) {
                LearningRecord::whereIn('ClassSessionID', $sessionIds)->get()->each->delete();
            }
            LearningRecord::where('StudentClassID', $classId)
                ->whereNull('ClassSessionID')
                ->get()->each->delete();
            $oldAnchors = $this->futureScheduledSessionSlots($classId);
            ClassSession::where('StudentClassID', $classId)->delete();

            $createdSessions = 0;
            $createdPendingRecords = 0;
            $now = Carbon::now();
            $teacherId = (int) ($studentClass->TeacherID ?? 0);
            $subjectName = DB::table('Subject')->where('id', $studentClass->SubjectID)->value('Subject_Name')
                ?? DB::table('BaseData')->where('Name', '課程')->where('id', $studentClass->SubjectID)->value('Val')
                ?? '評量';
            foreach ($sessions as $session) {
                $sessionDate = ContractSessionSchedule::normalizeDateString($session['SessionDate'] ?? null);
                $endTime = ContractSessionSchedule::normalizeSessionTime($session['EndTime'] ?? null, '18:00:00');
                if (!$sessionDate) {
                    continue;
                }
                $isEnded = ContractSessionSchedule::sessionEndedByEndTime($sessionDate, $endTime, $now);
                $session['Status'] = $isEnded ? 'completed' : 'scheduled';
                if ($isEnded && empty($session['Note'])) {
                    $session['Note'] = '系統重建堂次（固定星期調整）';
                }

                $upsert = app(ClassSessionMaterializationService::class)->upsertSlot($session);
                $classSession = $upsert['session'];
                if ($upsert['created']) {
                    $createdSessions++;
                }

                if ($isEnded) {
                    LearningRecord::create([
                        'StudentClassID' => $classId,
                        'ClassSessionID' => (int) $classSession->id,
                        'TeacherID' => $teacherId,
                        'Content' => '',
                        'Subject' => $subjectName,
                        'SessionDate' => $classSession->SessionDate,
                        'StartTime' => $classSession->StartTime,
                        'EndTime' => $classSession->EndTime,
                        'Status' => 'pending',
                    ]);
                    $createdPendingRecords++;
                }
            }

            $this->retargetScheduleAnchors($classId, $oldAnchors);
            if ($sessionCount > 0) {
                SessionDeductionService::syncCounters($studentClass);
            }

            return [
                'rebuilt' => true,
                'reason' => 'schedule_changed',
                'created_sessions' => $createdSessions,
                'created_pending_records' => $createdPendingRecords,
            ];
        }

        $newStartDate = ContractSessionSchedule::normalizeDateString($studentClass->StartDate ?? null);
        if (!$newStartDate) {
            return ['rebuilt' => false, 'reason' => 'start_date_unchanged'];
        }
        $startDateChanged = $newStartDate !== $previousStartDate;
        if (!$startDateChanged) {
            $startDateMismatch = $forceRebuildIfMismatch
                && ContractSessionSchedule::hasSessionStartDateMismatch((int) $studentClass->ID, $newStartDate);
            // Editing the recurring slot must sync mutable occurrences even when
            // an older course's first materialized lesson does not equal its
            // StartDate. That mismatch concerns the start-date rebuild only;
            // letting it bypass this branch left the new contract beside old
            // future times (and made the UI issue a second, non-atomic PUT).
            $protectedMismatch = $scheduleUpdated && $startDateMismatch && ClassSessionDeleteGuard::courseHasProtectedHistory((int) $studentClass->getKey());
            if ($scheduleUpdated && (!$startDateMismatch || $protectedMismatch || $ongoingSlotEdit)) {
                $slots = ContractSessionSchedule::resolveScheduleSlotsForRebuild($studentClass, $scheduleSlots);
                if (!empty($slots)) {
                    $durationMinutes = max(30, (int) ($studentClass->SessionDuration ?? 120));
                    $updatedCount = $this->contractSchedule->syncFutureScheduledSessionTimes(
                        (int) $studentClass->ID,
                        $slots,
                        $durationMinutes,
                        $previousScheduleSlots
                    );
                    return [
                        'rebuilt' => false,
                        'reason' => $startDateMismatch && !$protectedMismatch ? 'past_schedule_preserved' : 'history_exists',
                        'updated_future_sessions' => $updatedCount,
                    ];
                }
            }
            if (!$startDateMismatch) {
                return ['rebuilt' => false, 'reason' => 'start_date_unchanged'];
            }
        }

        // #4455: a lesson already debited on the course or package ledger, or marked by a person, is
        // history even without a sign-in or an approved record (calendar attendance and package
        // creation write the ledger alone). Keep it, as the slot-only edit does: deleting it would
        // strand its ledger rows and the re-created date would come back undebited.
        if (ClassSessionDeleteGuard::courseHasProtectedHistory((int) $studentClass->ID)) {
            // 開課日有變更：嘗試安全部分重建（只動未鎖定的未來堂次，保留已點名/已核准/已扣堂）
            if ($startDateChanged) {
                $slots = ContractSessionSchedule::resolveScheduleSlotsForRebuild($studentClass, $scheduleSlots);
                if (!empty($slots)) {
                    $durationMinutes = max(30, (int) ($studentClass->SessionDuration ?? 120));
                    $updatedCount = $this->contractSchedule->syncFutureScheduledSessionTimes(
                        (int) $studentClass->ID,
                        $slots,
                        $durationMinutes,
                        $previousScheduleSlots
                    );
                    return [
                        'rebuilt'                => false,
                        'reason'                 => 'partial_rebuild',
                        'updated_future_sessions' => $updatedCount,
                        'new_start_date'         => $newStartDate,
                    ];
                }
            }
            return ['rebuilt' => false, 'reason' => 'history_exists'];
        }

        $slots = ContractSessionSchedule::resolveScheduleSlotsForRebuild($studentClass, $scheduleSlots);
        if (empty($slots)) {
            return ['rebuilt' => false, 'reason' => 'schedule_slots_missing'];
        }

        $sessionCount = max(0, (int) ($studentClass->SessionCount ?? 0));
        $durationMinutes = max(30, (int) ($studentClass->SessionDuration ?? 120));
        $scheduleMode = (string) ($studentClass->ScheduleMode ?? 'count');

        if ($scheduleMode === 'count' && $sessionCount <= 0) {
            return ['rebuilt' => false, 'reason' => 'session_count_missing'];
        }

        $sessions = [];
        if ($scheduleMode === 'date') {
            $endDate = ContractSessionSchedule::normalizeDateString($studentClass->EndDate ?? null);
            if (!$endDate) {
                return ['rebuilt' => false, 'reason' => 'end_date_missing'];
            }
            if ($endDate < $newStartDate) {
                $endDate = $newStartDate;
                $studentClass->EndDate = $endDate;
                $studentClass->save();
            }
            $sessions = ContractSessionSchedule::buildSessionsFromWeeklySchedule(
                (int) $studentClass->ID,
                $newStartDate,
                $endDate,
                $slots,
                $durationMinutes
            );
            if ($sessionCount > 0 && count($sessions) > $sessionCount) {
                $sessions = array_slice($sessions, 0, $sessionCount);
            }
        } else {
            $sessions = ContractSessionSchedule::buildSessionsForCount(
                (int) $studentClass->ID,
                $newStartDate,
                $sessionCount,
                $slots,
                $durationMinutes
            );
        }

        // R99 follow-up (in-app #219): mass ::delete() query builder calls bypass Eloquent
        // model events entirely, so ClassSessionObserver::deleted() never fires and the
        // existing schedule_audit_logs trail is silently skipped — this is exactly why an
        // earlier production repair on this same rebuild path left no recoverable trace of
        // the deleted session or its evaluation record. Snapshot LearningRecord content here
        // (it has no observer of its own) and delete ClassSession rows one at a time so the
        // established audit-log infrastructure actually captures what's being destroyed.
        $operatorId = (int) (optional(request()->attributes->get('auth_user'))->id ?: 0) ?: null;
        $branchId = (int) (optional($studentClass->student)->CampusID ?: 0) ?: null;
        $sessionIds = ClassSession::where('StudentClassID', (int) $studentClass->ID)->pluck('id')->all();
        if (!empty($sessionIds)) {
            $recordsToDelete = LearningRecord::whereIn('ClassSessionID', $sessionIds)->get();
            foreach ($recordsToDelete as $record) {
                ScheduleAuditLog::create([
                    'session_id'  => $record->ClassSessionID,
                    'action_type' => 'delete',
                    'description' => "開課日/排課調整重建：刪除評量記錄 #{$record->id}（StudentClassID {$studentClass->ID}，learning_record_id={$record->id}）",
                    'operator_id' => $operatorId,
                    'branch_id'   => $branchId,
                    'old_data'    => $record->toArray(),
                    'new_data'    => null,
                ]);
            }
            LearningRecord::whereIn('ClassSessionID', $sessionIds)->get()->each->delete();
        }
        LearningRecord::where('StudentClassID', (int) $studentClass->ID)
            ->whereNull('ClassSessionID')
            ->get()->each->delete();
        $oldAnchors = $this->futureScheduledSessionSlots((int) $studentClass->ID);
        ClassSession::where('StudentClassID', (int) $studentClass->ID)->get()->each->delete();

        $createdSessions = 0;
        $createdPendingRecords = 0;
        $now = Carbon::now();
        $teacherId = (int) ($studentClass->TeacherID ?? 0);
        $subjectName = DB::table('Subject')->where('id', $studentClass->SubjectID)->value('Subject_Name')
            ?? DB::table('BaseData')->where('Name', '課程')->where('id', $studentClass->SubjectID)->value('Val')
            ?? '評量';

        foreach ($sessions as $session) {
            $sessionDate = ContractSessionSchedule::normalizeDateString($session['SessionDate'] ?? null);
            $endTime = ContractSessionSchedule::normalizeSessionTime($session['EndTime'] ?? null, '18:00:00');
            if (!$sessionDate) {
                continue;
            }

            $isEnded = ContractSessionSchedule::sessionEndedByEndTime($sessionDate, $endTime, $now);
            $session['Status'] = $isEnded ? 'completed' : 'scheduled';
            if ($isEnded && empty($session['Note'])) {
                $session['Note'] = '系統重建堂次（開課日調整）';
            }

            $upsert = app(ClassSessionMaterializationService::class)->upsertSlot($session);
            $classSession = $upsert['session'];
            if ($upsert['created']) {
                $createdSessions++;
            }

            if ($isEnded) {
                LearningRecord::create([
                    'StudentClassID' => (int) $studentClass->ID,
                    'ClassSessionID' => (int) $classSession->id,
                    'TeacherID' => $teacherId,
                    'Content' => '',
                    'Subject' => $subjectName,
                    'SessionDate' => $classSession->SessionDate,
                    'StartTime' => $classSession->StartTime,
                    'EndTime' => $classSession->EndTime,
                    'Status' => 'pending',
                ]);
                $createdPendingRecords++;
            }
        }

        FixedWeekdayHistory::resetAfterRebuild($studentClass);
        $this->retargetScheduleAnchors((int) $studentClass->ID, $oldAnchors);
        if ($sessionCount > 0) {
            SessionDeductionService::syncCounters($studentClass);
        }

        return [
            'rebuilt' => true,
            'reason' => $startDateChanged ? 'start_date_changed' : 'start_date_aligned',
            'new_start_date' => $newStartDate,
            'created_sessions' => $createdSessions,
            'created_pending_records' => $createdPendingRecords,
        ];
    }

    /** @return array<int, array{0:string,1:string,2:string}> [date, start, end] of the course's future 'scheduled' sessions, in order */
    private function futureScheduledSessionSlots(int $classId): array
    {
        return ContractSessionSchedule::futureScheduledSessions($classId)
            ->map(fn ($s) => [
                (string) ContractSessionSchedule::normalizeDateString($s->SessionDate),
                substr((string) $s->StartTime, 0, 5),
                substr((string) $s->EndTime, 0, 5),
            ])->all();
    }

    /**
     * #3512: a rebuild deletes and recreates sessions, so the paired schedules anchors (read by
     * ContractAmendmentService::futureSchedules) must follow, as ClassSessionContractReflowService does for a sync.
     * Old and new future sessions pair by order; ids are read before any update so a row never moves twice.
     *
     * @param  array<int, array{0:string,1:string,2:string}>  $old
     */
    private function retargetScheduleAnchors(int $classId, array $old): void
    {
        $new = $this->futureScheduledSessionSlots($classId);
        // Conservative (#6093 review): only a one-to-one rebuild is retargeted. A rebuild that changes the lesson
        // count, or a course with a substitute or other-teacher row (availability is not re-checked here), keeps its anchors
        // where they were, the pre-#3512 behaviour.
        $courseTeacherId = (int) DB::table('StudentClass')->where('ID', $classId)->value('TeacherID');
        // A legacy "ghost" substitute (#364/#108: another teacher, no original_schedule_id) counts as a substitute too.
        if (count($old) !== count($new) || Schedule::query()->where('student_course_id', $classId)
            ->whereDate('schedule_date', '>=', Carbon::today()->toDateString())
            ->where(fn ($q) => $q->whereNotNull('original_schedule_id')->orWhere('teacher_id', '<>', $courseTeacherId))->exists()) {
            return;
        }
        $anchors = [];
        foreach ($old as $i => $o) {
            if ($o !== $new[$i]) {
                $anchors[$i] = Schedule::query()->where('student_course_id', $classId)
                    ->whereDate('schedule_date', $o[0])->where('start_time', $o[1])->pluck('id')->all();
            }
        }
        foreach ($anchors as $i => $ids) {
            if ($ids !== []) {
                Schedule::query()->whereIn('id', $ids)->update([
                    'schedule_date' => $new[$i][0],
                    'start_time' => $new[$i][1],
                    'end_time' => $new[$i][2],
                    'day_of_week' => (int) Carbon::parse($new[$i][0])->dayOfWeekIso,
                ]);
            }
        }
    }

    /** Any non-cancelled past session, taught status, sign-in or deducted LR. */
    private function courseHasPastOrTaughtSessions(int $courseId): bool
    {
        if ($courseId <= 0) {
            return false;
        }
        $taught = ['attended', 'late', 'leave', 'excused', 'completed', 'absent'];
        return DB::table('ClassSession')
                ->where('StudentClassID', $courseId)
                ->whereRaw("COALESCE(Status, '') != 'cancelled'")
                ->where(fn ($q) => $q->whereDate('SessionDate', '<', Carbon::today()->toDateString())
                    ->orWhereIn('Status', $taught))
                ->exists()
            || StudentSignIn::query()->where('StudentClassID', $courseId)->whereNull('VoidedAt')->exists()
            || LearningRecord::query()->where('StudentClassID', $courseId)->whereNull('VoidedAt')->where('SessionDeducted', 1)->exists();
    }

    private function subjectLabelForGuard(int $subjectId): string
    {
        return (string) (DB::table('Subject')->where('id', $subjectId)->value('Subject_Name') ?? "#{$subjectId}");
    }

    /**
     * #5379: price a never-billed/used hourly course from the saved plan, not stale TotalHours.
     *
     * @param array<string, mixed> $mapped
     * @param list<array<string, mixed>> $providedSlots
     */
    private function syncUnbilledHourlyQuantity(StudentClass $course, array $mapped, array $providedSlots): bool
    {
        if ((string) $course->ScheduleMode !== 'count' || (string) $course->rate_unit !== 'hour'
            || $course->isPartOfPackage() || (string) $course->scheduling_policy === ManualSessionBookingService::POLICY
            || (int) $course->Paid === 1 || (int) $course->UsedSessions > 0 || (int) $course->SessionCount <= 0
            || array_key_exists('TotalHours', $mapped)
            || (!isset($mapped['Rate']) && !isset($mapped['SessionCount']) && !array_key_exists('rate_unit', $mapped)
                && !ContractSessionSchedule::scheduleFieldsPresentInMapped($mapped))) {
            return false;
        }
        $id = (int) $course->getKey();
        // Never reinterpret a sold/consumed quantity or an issued document, including retained void history.
        // The enclosing update transaction already holds this course's write lock.
        if ($course->hasDeductionHistory() || ClassSessionDeleteGuard::courseHasProtectedHistory($id)
            || PaymentReport::query()->where('StudentClassID', $id)->exists()
            || Invoice::query()->where(fn ($q) => $q->where('StudentClassID', $id)
                ->orWhereIn('id', InvoiceItem::query()->where('StudentClassID', $id)->select('InvoiceID')))->exists()) {
            return false;
        }
        $slots = ContractSessionSchedule::resolveScheduleSlotsForRebuild($course, $providedSlots);
        $hours = app(ContractRenewal::class)->plannedBatchHours(
            $course, ContractSessionSchedule::normalizeDateString($course->StartDate) ?? Carbon::today()->toDateString(),
            (int) $course->SessionCount, $slots, max(30, (int) ($course->SessionDuration ?: 120))
        );
        if ($hours === (int) $course->TotalHours) {
            return false;
        }
        $course->update(['TotalHours' => $hours]);

        return true;
    }

    private function calculateCourseChargeFromRate(
        float $rate,
        string $rateUnit,
        int $sessionCount,
        int $totalHours
    ): int {
        return \App\Services\MonthlyRenewalPeriodService::chargeFromRate($rate, $rateUnit, $sessionCount, $totalHours);
    }

    /**
     * Look up the per-day duration stored in duration1-6 by matching the ISO weekday.
     * Returns the duration in minutes, or 0 if not set.
     */
    private function resolvePerDayDuration(StudentClass $sc, int $isoWeekday): int
    {
        $candidates = [
            ['week1', 'duration1'], ['week2', 'duration2'], ['week3', 'duration3'],
            ['week4', 'duration4'], ['week5', 'duration5'], ['week6', 'duration6'],
        ];
        foreach ($candidates as [$wf, $df]) {
            if ((int) ($sc->{$wf} ?? 0) === $isoWeekday) {
                $dur = (int) ($sc->{$df} ?? 0);
                return $dur >= 30 ? $dur : 0;
            }
        }
        return 0;
    }

    /**
     * RFC non-standard duration — precise balance fields for the course list.
     *
     * Minutes stay the integer authoritative truth; lesson equivalents are emitted as
     * fixed-precision decimal STRINGS so no binary float becomes a billing figure and
     * so the UI is not forced to re-derive them. The legacy integer `remaining_sessions`
     * is kept for compatibility but must not be the only thing an actual-duration
     * course displays: rounding 0.50 lessons to "1" is exactly the confusion this RFC
     * exists to remove.
     *
     * `uncovered_minutes` is derived from the ledger, not stored — it is the amount by
     * which real consumption has outrun the purchased entitlement, which the floored
     * `RemainingMinutes` column cannot express.
     */
    private function attachPreciseBalanceFields(object $class): void
    {
        $basis = (string) ($class->deduction_basis ?? DeductionBasis::FIXED_SESSION);
        $class->deduction_basis = $basis === '' ? DeductionBasis::FIXED_SESSION : $basis;
        $standard = (int) ($class->standard_lesson_minutes ?? 0);
        $class->standard_lesson_minutes = $standard > 0 ? $standard : null;

        $remainingMinutes = $class->remaining_minutes;
        $class->remaining_hours = $remainingMinutes === null
            ? null
            : $this->decimalString($remainingMinutes, 60);

        // Lesson equivalents need a per-course standard; without one there is nothing
        // meaningful to divide by, so they stay null rather than assuming a default.
        if ($standard >= 1 && $remainingMinutes !== null) {
            $calc = new LessonEntitlementCoverageCalculator();
            $purchasedMinutes = (int) ($class->PurchasedMinutes ?? 0);
            $class->remaining_lesson_equivalent = $calc->lessonEquivalent((int) $remainingMinutes, $standard);
            $class->used_lesson_equivalent = $calc->lessonEquivalent(
                max(0, $purchasedMinutes - (int) $remainingMinutes),
                $standard
            );
        } else {
            $class->remaining_lesson_equivalent = null;
            $class->used_lesson_equivalent = null;
        }
    }

    /** Fixed 2dp decimal string from integer minutes — never a binary float. */
    private function decimalString(int $minutes, int $perUnit): string
    {
        $whole = intdiv($minutes, $perUnit);
        $hundredths = intdiv(($minutes % $perUnit) * 200 + $perUnit, $perUnit * 2);
        if ($hundredths >= 100) {
            $whole++;
            $hundredths -= 100;
        }

        return sprintf('%d.%02d', $whole, $hundredths);
    }

    /**
     * in-app #409: a blocked 課程設定 save that also changes subject / teacher / weekly
     * slots on a count-mode course can be done by 轉課 instead (past lessons stay on the
     * old contract). Sets `next_step: course_transfer` + the cutover date on the existing
     * 422 so the client offers it as the refusal's one next step. Read-only hint: the block itself is unchanged.
     * Locked billing fields (SessionCount etc.) are NOT carried by 轉課: listed in
     * `not_carried` so the UI states it instead of silently dropping them.
     *
     * @param  array<string, mixed>  $mapped
     * @param  array<int, mixed>  $providedSlots
     */
    private function withTransferHint(\Illuminate\Http\JsonResponse $blocked, StudentClass $c, array $mapped, array $providedSlots): \Illuminate\Http\JsonResponse
    {
        if ($blocked->getStatusCode() !== 422) {
            return $blocked;
        }
        $cid = (int) $c->getKey();
        $changes = [];
        $slotsAfter = [];
        if (array_key_exists('SubjectID', $mapped) && (int) $mapped['SubjectID'] !== (int) $c->getAttribute('SubjectID')) {
            $changes[] = 'subject';
        }
        if (!empty($mapped['TeacherID']) && (int) $mapped['TeacherID'] !== (int) $c->getAttribute('TeacherID')) {
            $changes[] = 'teacher';
        }
        if (ContractSessionSchedule::scheduleFieldsPresentInMapped($mapped)) {
            $candidate = clone $c;
            $candidate->fill($mapped);
            $before = ContractSessionSchedule::recurringSlotsFor(ContractSessionSchedule::resolveScheduleSlotsForRebuild($c), $c);
            $slotsAfter = array_map(fn ($x) => $x + ['duration_minutes' => (int) ($candidate->getAttribute('SessionDuration') ?: 120)],
                ContractSessionSchedule::resolveScheduleSlotsForRebuild($candidate, $providedSlots));
            if (!$this->sameRecurringSlots($before, ContractSessionSchedule::recurringSlotsFor($slotsAfter, $candidate))) {
                $changes[] = 'slots';
            }
        }
        // 轉課 refuses unmarked lessons before the cutover, so start at the first one.
        $next = ClassSession::query()->where('StudentClassID', $cid)
            ->where('Status', 'scheduled')->min('SessionDate');
        if ($changes === [] || $next === null || count($slotsAfter) > 6) {
            return $blocked;
        }
        // An unmarked row before any lesson with history (marked status, sign-in, approved
        // record, ledger row) would make 轉課 move that history: withhold. Fail closed.
        $moving = ClassSession::query()->where('StudentClassID', $cid)->whereDate('SessionDate', '>=', $next)
            ->whereRaw("COALESCE(Status, '') != 'cancelled'")->get(['id', 'Status']);
        $locked = ContractSessionSchedule::lockedClassSessionIds($cid);
        if ($moving->contains(fn ($x) => (string) $x->Status !== 'scheduled' || isset($locked[(int) $x->id]))
            || SessionDeductionLedger::query()->whereIn('class_session_id', $moving->pluck('id')->all())->exists()) {
            return $blocked;
        }
        // Dry-run the 轉課 preview itself (rolled back) so the offered path is one that completes.
        DB::beginTransaction();
        try {
            $this->applyTransfer($c, ['start_date' => $next, 'reason' => 'preview',
                'subject_id' => in_array('subject', $changes, true) ? (int) $mapped['SubjectID'] : null,
                'teacher_id' => in_array('teacher', $changes, true) ? (int) $mapped['TeacherID'] : null,
                'slots' => in_array('slots', $changes, true) ? $slotsAfter : null], true);
        } catch (\Throwable $notTransferable) {
            return $blocked;
        } finally {
            DB::rollBack();
        }
        $data = (array) $blocked->getData(true);
        // One next step per refusal: the client's editability next-step map reads
        // `next_step` before the per-code default (courseEditability.js).
        $data['next_step'] = 'course_transfer';
        $data['transfer_hint'] = [
            'start_date' => ContractSessionSchedule::normalizeDateString($next),
            'changes' => $changes,
            // 轉課 never applies a locked billing-contract edit; the client must say so.
            'not_carried' => array_values((array) ($data['locked_fields'] ?? [])),
        ];

        return $blocked->setData($data);
    }

    /**
     * RFC non-standard duration D1/D2/D4 + contract lock — validate the billing
     * contract fields on an update, and refuse changes once entitlement has been
     * consumed.
     *
     * Returns a JSON error response to bail out with, or null to proceed.
     *
     * @param  array<string, mixed>  $mapped
     */
    private function guardBillingContractUpdate(StudentClass $studentClass, array $mapped): ?\Illuminate\Http\JsonResponse
    {
        $touchesContract = array_key_exists('standard_lesson_minutes', $mapped)
            || array_key_exists('deduction_basis', $mapped);

        if ($touchesContract) {
            $basis = (string) ($mapped['deduction_basis'] ?? $studentClass->deduction_basis ?? DeductionBasis::FIXED_SESSION);
            if (!DeductionBasis::isValid($basis)) {
                return response()->json([
                    'message' => '扣堂方式僅接受 ' . DeductionBasis::validationList(),
                    'errors' => ['deduction_basis' => ['扣堂方式無效。']],
                ], 422);
            }

            $minutes = array_key_exists('standard_lesson_minutes', $mapped)
                ? $mapped['standard_lesson_minutes']
                : $studentClass->standard_lesson_minutes;

            if ($minutes !== null && ((int) $minutes < 30 || (int) $minutes > 480)) {
                return response()->json([
                    'message' => '標準一堂時長需介於 30 至 480 分鐘',
                    'errors' => ['standard_lesson_minutes' => ['標準一堂時長需介於 30 至 480 分鐘。']],
                ], 422);
            }

            // Fail closed: actual-duration billing without a persisted standard would
            // have nothing to divide by, and must never fall back to a house default.
            if ($basis === DeductionBasis::ACTUAL_DURATION && $minutes === null) {
                return response()->json([
                    'message' => '依實際時長扣堂的課程必須設定標準一堂時長',
                    'errors' => ['standard_lesson_minutes' => ['請先設定標準一堂時長（分鐘）。']],
                ], 422);
            }

            // #3834 pilot boundary: only a NEW opt-in is refused outside the pilot campuses; editing a course that is
            // already actual_duration is never blocked here.
            if ($basis === DeductionBasis::ACTUAL_DURATION && !$studentClass->isActualDurationBasis()
                && !DeductionBasis::campusAllowed((int) Student::query()->whereKey($studentClass->StudentID)->value('CampusID'))) {
                return response()->json([
                    'message' => '依實際時長扣堂目前僅在試辦分校開放',
                    'errors' => ['deduction_basis' => ['此分校尚未開放依實際時長扣堂，請改用「每次上課扣一堂」。']],
                ], 422);
            }

            // D4: actual-duration courses cannot live in a shared CoursePackage, whose
            // pool ledger can only represent whole ±1 lessons (TD-059).
            if ($basis === DeductionBasis::ACTUAL_DURATION && $studentClass->isPartOfPackage()) {
                return response()->json([
                    'message' => '共用課程包內的課程不可改為依實際時長扣堂（共用池目前只支援整堂扣除）',
                    'errors' => ['deduction_basis' => ['共用課程包不支援依實際時長扣堂。']],
                ], 422);
            }
        }

        $lock = app(BillingContractLockGuard::class)->inspect($studentClass, $mapped);
        if ($lock['locked']) {
            $this->auditEditBlocked($studentClass, 'billing_contract_locked', 422);
            return response()->json([
                'message' => $lock['message'],
                'code' => 'billing_contract_locked',
                'locked_fields' => $lock['attempted_fields'],
            ], 422);
        }

        return null;
    }

    private function mapScheduleSlots(array $data, array $slots): array
    {
        $mapped = $data;

        $weekFields = ['week', 'week1', 'week2', 'week3', 'week4', 'week5', 'week6'];
        $timeFields = ['time', 'time1', 'time2', 'time3', 'time4', 'time5', 'time6'];

        foreach ($weekFields as $index => $weekField) {
            $mapped[$weekField] = $slots[$index]['weekday'] ?? null;
            $mapped[$timeFields[$index]] = $slots[$index]['time'] ?? null;
        }

        $mapped['MDate'] = now();
        $mapped['Stop'] = $mapped['Stop'] ?? 0;

        return $mapped;
    }

    /**
     * Detect scheduling conflicts for a teacher against proposed sessions.
     *
     * @return array<int, array<string, mixed>>
     */
    private function detectTeacherConflicts(
        int $teacherId,
        array $proposedSessions,
        string $newClassType = 'one_on_one',
        ?int $roomId = null,
        int $branchId = 0,
        ?int $excludeCourseId = null,
        ?int $excludeStudentId = null
    ): array
    {
        if ($teacherId <= 0 || $branchId <= 0 || empty($proposedSessions)) {
            return [];
        }

        $slots = [];
        foreach ($proposedSessions as $proposed) {
            $date = isset($proposed['SessionDate']) ? Carbon::parse($proposed['SessionDate'])->toDateString() : null;
            $start = isset($proposed['StartTime']) ? substr((string) $proposed['StartTime'], 0, 5) : null;
            $end = isset($proposed['EndTime']) ? substr((string) $proposed['EndTime'], 0, 5) : null;
            if ($date && $start && $end) {
                $slots[] = ['date' => $date, 'start_time' => $start, 'end_time' => $end];
            }
        }

        // Same-student dual-contract / self occupancy must not block edit
        // (in-app #311; matches substitute + enrollment exclude pattern).
        return $this->scheduleGuardService->validateOccurrences([
            'teacher_id' => $teacherId,
            'class_type' => $newClassType,
            'room_id' => $roomId,
            'branch_id' => $branchId,
            'exclude_course_id' => $excludeCourseId,
            'exclude_student_id' => $excludeStudentId,
        ], $slots, true);
    }

    /**
     * Toggle pause/resume for a student course.
     * Pause: sets Stop=1 and cancels future scheduled sessions.
     * Resume: sets Stop=0.
     */
    public function togglePause(Request $request, StudentClass $studentClass)
    {
        $auth = $this->authorizeStudentClassAccess($studentClass);
        if ($auth !== null) {
            return $auth;
        }

        $action = $request->input('action', 'pause');
        $today = Carbon::today()->toDateString();

        $reason = $request->input('reason'); // 'completed' or null
        $cancelRemaining = $request->boolean('cancel_remaining', true);
        $forfeitRemaining = $request->boolean('forfeit_remaining', false);
        $reopenReason = trim((string) $request->input('reopen_reason', ''));

        // #4188: only the supported close reasons may skip the committed-close guard below; any other
        // value would fall through to a plain pause and clear closed_reason.
        if ($reason !== null && $reason !== '' && !in_array($reason, ['settled', 'completed'], true)) {
            return response()->json([
                'message' => '結案原因不正確，請重新整理頁面後再試。',
                'error_code' => 'invalid_close_reason',
            ], 422);
        }

        // #4188: close (結案) and a plain pause/resume share this endpoint. Lock the row first and
        // decide on its committed state, so two requests for the same course run one after the other.
        DB::beginTransaction();
        try {
            $sc = StudentClass::query()->whereKey($studentClass->getKey())->lockForUpdate()->first();
            if (!$sc instanceof StudentClass) {
                DB::rollBack();
                return response()->json(['message' => '找不到這門課程，請重新整理頁面。'], 404);
            }

            // 確認不收（waived）為終態：不可再暫停／恢復，避免欠款重新出現。
            if ($refusal = ContractMoneyState::waivedRefusal($sc, '此合約已確認不收，不能恢復或變更狀態')) {
                DB::rollBack();
                return $refusal;
            }

            // #4188: a plain pause (no close reason) must not overwrite a close that already
            // committed, e.g. one sent from another tab a moment earlier; it would clear closed_reason.
            if ($action === 'pause' && !$reason && $this->courseCloseCommitted($sc)) {
                DB::rollBack();
                return response()->json([
                    'message' => '這門課已經結案，不能再暫停。請重新整理頁面確認課程狀態。',
                    'error_code' => 'course_already_closed',
                    'closed_reason' => $sc->getAttribute('closed_reason'),
                ], 409);
            }

            if (!$reason
                && (string) ($sc->ScheduleMode ?? '') === 'count'
                && (int) ($sc->Paid ?? 0) === 1
                // #6612: a shared-plan course is used up when the plan is, not when its own column reads 0.
                && (int) ($sc->isPartOfPackage() ? (app(\App\Services\LessonBalance::class)->forCourses([$sc->ID])[$sc->ID]['remaining'] ?? $sc->RemainingSessions) : ($sc->RemainingSessions ?? 0)) <= 0
            ) {
                $reason = 'completed';
            }

            // #6456: a plain pause of a monthly course is a pause (closed_reason null), as on a count course; 結束 sends its reason.

            // #5494 / shared-package RFC acceptance40: a row's ID is only its representative
            // member. Closing it must not claim that the whole pool has ended. Check after
            // reason inference, under the existing lock, so omitted reasons cannot bypass it.
            if ($action === 'pause'
                && in_array((string) $reason, ['settled', 'completed'], true)
                && $sc->isPartOfPackage()
            ) {
                DB::rollBack();
                return response()->json([
                    'message' => '這是共用方案，須整包核對，目前不能只結束其中一門課。課程、剩餘額度與帳款都未變更。',
                    'error_code' => 'package_close_requires_review',
                ], 422);
            }

            $remainingOwed = (int) ($sc->getAttribute('RemainingSessions') ?? 0);
            $pendingReconciliation = $action === 'pause'
                && in_array((string) $reason, ['settled', 'completed'], true)
                && $this->courseNeedsPaymentReconciliation($sc);

            // #5930 (course 5197): staff closed a paid course with unused lessons because its bill did not match the fee and they
            // had no other way to fix the amount. The amount is fixed with 更正帳單, never by closing; a super admin may still close.
            // Only when 更正帳單 itself would accept this bill for this director (its own preview, no lock, no write): several
            // live bills, a tutoring course or moved money are not this case and close as before.
            if ($action === 'pause' && $remainingOwed > 0 && in_array((string) $reason, ['settled', 'completed'], true)
                && $request->attributes->get('auth_role') !== 'super_admin'
                && ($mismatchedBillId = \App\Services\Billing\BillCorrection::correctableInvoiceId((int) $sc->ID)) !== null
                // The caller's access to this course was checked above; the preview is asked only whether the bill itself can be
                // corrected, so the hold also covers a teacher account (which may close a course but not correct a bill).
                && app(\App\Services\Billing\BillCorrection::class)->preview($mismatchedBillId, ['new_total' => (int) $sc->Charge, 'reason' => ''],
                    ['id' => 0, 'role' => 'super_admin', 'campus_ids' => []])['status'] === 200) {
                DB::rollBack();
                return response()->json([
                    'message' => sprintf('這門課的帳單是 NT$%d，學費是 NT$%d，兩個金額不一樣，而且還有 %d 堂沒上。結束課程會放棄這 %d 堂，也不會把金額改對。請先由主任在學生帳務按「更正帳單」把金額改對；改好後仍要結束，再按一次。如果「更正帳單」不能用，請用「回報問題」通知系統管理員處理。課程、堂次與帳款都沒有變更。',
                        (int) Invoice::query()->whereKey($mismatchedBillId)->value('TotalAmount'), (int) $sc->Charge, $remainingOwed, $remainingOwed),
                    'error_code' => 'bill_differs_from_fee',
                    'correctable_invoice_id' => $mismatchedBillId,
                    'remaining_sessions' => $remainingOwed,
                ], 422);
            }

            // #1839: count-mode still owes sessions — do not settle/complete and wipe
            // the leave-cascade tail. Pause (no settled/completed reason) stays allowed.
            if (
                $action === 'pause'
                && !$forfeitRemaining
                && in_array((string) $reason, ['settled', 'completed'], true)
                && (string) ($sc->ScheduleMode ?? '') === 'count'
                && $remainingOwed > 0
            ) {
                DB::rollBack();
                return response()->json([
                    'message' => "還有 {$remainingOwed} 堂未上，不能結案。請先把請假順延的堂次排好，或確認放棄餘額後再結案。",
                    'error_code' => 'remaining_sessions_unscheduled',
                    'remaining_sessions' => $remainingOwed,
                ], 422);
            }

            if ($action === 'pause' && $reason
                && in_array((string) ($sc->getAttribute('closed_reason') ?? ''), StudentClass::USAGE_LOCK_CLOSURES, true)) {
                DB::rollBack();
                return response()->json([
                    'message' => '這門課已經是結束狀態（已結清、已退費或確認不收），不用再按結束。課程沒有變更。',
                    'error_code' => 'course_already_closed',
                    'closed_reason' => $sc->getAttribute('closed_reason'),
                ], 409);
            }

            if ($action === 'pause') {
                $wasClosed = $this->courseCloseCommitted($sc); // a close on top of a close is not a new close to undo
                $wasPaused = !$wasClosed && (int) ($sc->getAttribute('Stop') ?? 0) === 1; // 結束 pressed on a paused course
                // #6456: any 結束 on a monthly row already stored as a close with no end record is recorded as an end
                // (staff_end_reclose: no same-day undo), whatever the previous reason, so a re-close can never turn a guarded
                // close into something that looks like an old pause. Count courses are unchanged.
                $unmarkedMonthly = $wasClosed && (string) ($sc->ScheduleMode ?? 'count') !== 'count'
                    && !StudentClass::hasRecordedEnd((int) $sc->getKey());
                $endBefore = substr((string) ($sc->EndDate ?? ''), 0, 10);
                $sc->setAttribute('Stop', 1);
                if ($reason === 'completed') {
                    $sc->closed_reason = $pendingReconciliation ? 'settled_pending' : 'completed';
                } elseif ($reason === 'settled') {
                    $sc->closed_reason = $pendingReconciliation
                        ? 'settled_pending'
                        : 'settled';
                    // #5605: closing a course whose end date already passed must not move that date forward.
                    if (empty($sc->EndDate) || substr((string) $sc->EndDate, 0, 10) > $today) {
                        $sc->EndDate = $today;
                    }
                } else {
                    $sc->closed_reason = null;
                }
                $sc->save();
                if ($sc->closed_reason !== null && (!$wasClosed || $unmarkedMonthly)) {
                    $endSource = $wasClosed ? StudentClass::END_SOURCE_RECLOSE : StudentClass::END_SOURCE_STAFF;
                    // Founder 2026-12-05: who closed it and when, so that person may undo their own close the same day.
                    SecurityAuditEvent::append('student_class.closed', 'success', [
                        'actor_type' => 'user', 'actor_id' => $request->attributes->get('auth_user')?->id,
                        'subject_type' => 'student_class', 'subject_id' => $sc->getKey(),
                        'campus_id' => (int) (optional($sc->student)->CampusID ?: 0) ?: null,
                    ], ['reason_code' => (string) $sc->closed_reason, 'source' => $endSource, 'was_paused' => $wasPaused]
                        + ($endBefore !== substr((string) ($sc->EndDate ?? ''), 0, 10) ? ['prev_end' => $endBefore] : []), true); // #6456: marks a real 結束
                }

                $cancelled = $cancelRemaining
                    ? $this->cancelFutureScheduledSessions($sc, $reason)
                    : 0;

                $labels = ['completed' => '已完課', 'settled' => '已結案'];
                $label = $labels[$reason] ?? '已暫停';
                $message = $pendingReconciliation
                    ? "課程{$label}，目前尚未完成繳費，已標記待對帳。"
                    : ($cancelRemaining
                        ? "課程{$label}，已取消 {$cancelled} 堂未來排課。"
                        : "課程{$label}（未取消剩餘排課）。");
                DB::commit();
                return response()->json([
                    'message' => $message,
                    'cancelled_count' => $cancelled,
                    'cancel_remaining' => $cancelRemaining,
                    'pending_reconciliation' => $pendingReconciliation,
                ]);
            } else {
                if ($sc->isUsageSettlementLocked()) {
                    DB::rollBack();
                    return response()->json([
                        'message' => '已提前結清的課程不可恢復；請為學生建立新約。',
                    ], 422);
                }
                // #4188: never reopen a committed close in place; continuing is 續課 (a new period),
                // a mistaken close is reported to an admin. Past lessons, payments and the close stay as they are.
                // Founder 2026-10-28: a mistaken close is undone by a super admin only, with a reason, audited.
                $closedReason = (string) ($sc->getAttribute('closed_reason') ?? '');
                $superAdminReopen = $request->attributes->get('auth_role') === 'super_admin'
                    && $reopenReason !== '' && mb_strlen($reopenReason) <= 500
                    && !in_array($closedReason, [...StudentClass::TERMINAL_MONEY_CLOSURES, 'converted_trial'], true);
                // Before #6456 a 月結 (date-mode) plain pause was stored as a close (completed, or settled_pending while
                // unpaid). Such an old row, with no marked 結束 record, resumes as before #4188; a 結束 made since is guarded.
                // Every other close (settled, converted_trial, ...) stays guarded on monthly courses too.
                $monthlyPause = (string) ($sc->ScheduleMode ?? 'count') !== 'count'
                    && in_array($closedReason, ['completed', 'settled_pending'], true)
                    && !StudentClass::hasRecordedEnd((int) $sc->getKey());
                $closeToReopen = $this->courseCloseCommitted($sc) && !$monthlyPause;
                // Founder 2026-12-05 (course 5197): the person who pressed the close may undo it themselves on the same day.
                // The latest close record of this course must be theirs and from today; anything else stays super admin only.
                $actorId = $request->attributes->get('auth_user')?->id;
                $lastClose = $closeToReopen && !$superAdminReopen && $actorId
                    && !in_array($closedReason, [...StudentClass::TERMINAL_MONEY_CLOSURES, 'converted_trial'], true)
                    ? DB::table('security_audit_events')->where('event_type', 'student_class.closed')
                        ->where('subject_ref', SecurityAuditEvent::ref('student_class', $sc->getKey()))
                        ->orderByDesc('id')->first(['id', 'actor_ref', 'occurred_at', 'metadata'])
                    : null;
                // The record must be this very close: same reason as the row carries now, and not already undone once
                // (a later close by another path writes no record and must not be undone with an old one).
                // #6456: a renewal's close of the old period (the new period already runs) and a close recorded on top of a
                // close are not a 結束 their actor may undo.
                $ownSameDayUndo = $lastClose !== null && substr((string) $lastClose->occurred_at, 0, 10) === $today
                    && !in_array(json_decode((string) $lastClose->metadata, true)['source'] ?? null,
                        [StudentClass::END_SOURCE_RENEWAL, StudentClass::END_SOURCE_RECLOSE, StudentClass::END_SOURCE_PACKAGE_CLOSE], true)
                    && hash_equals((string) SecurityAuditEvent::ref('user', $actorId), (string) $lastClose->actor_ref)
                    && (json_decode((string) $lastClose->metadata, true)['reason_code'] ?? null) === $closedReason
                    && !DB::table('security_audit_events')->where('event_type', 'student_class.close_reopened')
                        ->where('subject_ref', SecurityAuditEvent::ref('student_class', $sc->getKey()))->where('id', '>', $lastClose->id)->exists();
                if ($closeToReopen && !$superAdminReopen && !$ownSameDayUndo) {
                    DB::rollBack();
                    return response()->json([
                        'message' => '這門課已經結案，不能直接恢復。要繼續上課，請用「續課」建立新的一期；如果是誤結案，按下結束的本人當天可以直接恢復；隔天之後請用「回報問題」通知系統管理員處理。過去的上課、繳費與結案紀錄都會保留。',
                        'error_code' => 'course_closed_use_renewal',
                        'closed_reason' => $sc->getAttribute('closed_reason'),
                    ], 409);
                }
                if ($closeToReopen) {
                    SecurityAuditEvent::append('student_class.close_reopened', 'success', [
                        'actor_type' => 'user',
                        'actor_id' => $request->attributes->get('auth_user')?->id,
                        'subject_type' => 'student_class',
                        'subject_id' => $sc->getKey(),
                        'campus_id' => (int) (optional($sc->student)->CampusID ?: 0) ?: null,
                    ], ['reason_code' => $closedReason, 'reason_hash' => sha1($reopenReason), 'source' => $ownSameDayUndo ? 'own_same_day_undo' : 'super_admin'], true); // reason_code = the close being undone
                }
                $undone = $ownSameDayUndo ? (json_decode((string) $lastClose->metadata, true) ?: []) : [];
                if (array_key_exists('prev_end', $undone)) {
                    $sc->EndDate = $undone['prev_end'] !== '' ? $undone['prev_end'] : null; // the 結束 pulled it to its own day
                }
                if ($undone['was_paused'] ?? false) {
                    $sc->closed_reason = null; // back to what it was before the 結束: paused
                    $sc->save();
                    DB::commit();

                    return response()->json(['message' => '已取消結束，課程回到暫停。要上課請再按一次「恢復課程」。', 'restored_count' => 0]);
                }
                $sc->setAttribute('Stop', 0);
                $sc->closed_reason = null;
                $sc->save();

                ['restored' => $restored, 'withheld' => $withheld] = app(ContractRenewal::class)->restorePauseCancelledSessions($sc);
                // 2026-12-05 (course 5197): the close pulled EndDate back to its own day. A reopened count course ends on its
                // last live lesson again (what creation stores), or the restored lessons would sit after the contract end.
                if ($closeToReopen && (string) ($sc->ScheduleMode ?? 'count') === 'count' && !empty($sc->EndDate)) {
                    $last = substr((string) ClassSession::where('StudentClassID', $sc->ID)->where('Status', '!=', 'cancelled')->max('SessionDate'), 0, 10);
                    if ($last > substr((string) $sc->EndDate, 0, 10)) {
                        $sc->EndDate = $last;
                        $sc->save();
                    }
                }

                DB::commit();
                return response()->json([
                    'message' => ($restored > 0
                        ? "課程已恢復，可重新排課。已恢復 {$restored} 堂先前暫停時取消的堂次。"
                        : '課程已恢復，可重新排課。')
                        . ($withheld > 0 ? "另有 {$withheld} 堂沒有恢復，因為這門課有堂數已經轉出。" : ''),
                    'restored_count' => $restored,
                    'withheld_count' => $withheld,
                ]);
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => '操作失敗：' . $e->getMessage()], 500);
        }
    }

    /**
     * The general edit may not set a close-committed course running again (any stored non-zero Stop counts as stopped) nor
     * change its billing mode: reopening goes through 恢復 (togglePause), and an ended course keeps its mode.
     */
    private function closedCourseEditRefusal(StudentClass $sc, array $mapped): ?\Illuminate\Http\JsonResponse
    {
        // 確認不收 keeps its own, older refusal for a reopen (422 from the model, with its own wording).
        $waived = (string) ($sc->getAttribute('closed_reason') ?? '') === 'waived';
        if (!$this->courseCloseCommitted($sc)
            || !((!$waived && array_key_exists('Stop', $mapped) && (int) $mapped['Stop'] === 0 && (int) ($sc->getAttribute('Stop') ?? 0) !== 0)
                || (array_key_exists('ScheduleMode', $mapped) && (string) $mapped['ScheduleMode'] !== (string) ($sc->ScheduleMode ?? 'count')))) {
            return null;
        }

        return response()->json([
            'message' => '這門課已經結案，不能在這裡恢復或更改收費方式。要繼續上課，請用「續課」建立新的一期。課程沒有變更。',
            'error_code' => 'course_closed_use_renewal',
            'closed_reason' => $sc->getAttribute('closed_reason'),
        ], 409);
    }

    /**
     * #4188: the locked row already carries a committed close (結案／完課／結清). A stored close reason
     * counts even when Stop has drifted to 0 (legacy rows; the client treats the reason as authoritative).
     */
    private function courseCloseCommitted(StudentClass $sc): bool
    {
        return $sc->isUsageSettlementLocked()
            || (string) ($sc->getAttribute('closed_reason') ?? '') !== '';
    }

    /**
     * A course may be closed before payment is confirmed, but the history and
     * accounting queue must retain an explicit reconciliation state.
     */
    private function courseNeedsPaymentReconciliation(StudentClass $studentClass): bool
    {
        return app(ContractRenewal::class)->courseNeedsPaymentReconciliation($studentClass);
    }

    private function cancelFutureScheduledSessions(StudentClass $studentClass, ?string $reason): int
    {
        return app(ContractRenewal::class)->cancelFutureScheduledSessions($studentClass, $reason);
    }
}
