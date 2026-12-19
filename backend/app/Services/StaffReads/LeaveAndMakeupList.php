<?php

namespace App\Services\StaffReads;

use App\Models\ExceptionWorkflow;
use App\Models\StudentClass;
use App\Support\SessionStatus;
use App\Support\TeachingCampus;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * Director masked leave & pending makeup queue (FSD-2026-12-15-MCP-MASKED-STUDENT):
 * Answers "誰請假了？誰還沒補課？" with masked student names and AllTrue deep links.
 */
final class LeaveAndMakeupList implements ReadOperation
{
    private const MAX_ITEMS = 30;
    /** Same list as the director page's pending cases (frontend exceptionWorkflowFocus.js). */
    private const DIRECTOR_CAN_ACT = ['open', 'candidate_ready', ExceptionWorkflow::TEACHER_CONFIRMED, ExceptionWorkflow::ESCALATED];
    private const ALLOWED_FILTERS = ['all', 'leave_requested', 'teacher_pending', 'needs_makeup'];

    public function read(Request $actor, array $input): array
    {
        $branch = StaffCampusScope::assertBranchAccess($actor, $input['branch_id'] ?? null);
        $today = Carbon::today('Asia/Taipei');
        $fromDate = self::parseDate($input['from_date'] ?? null) ?? $today->copy()->subDays(7)->toDateString();
        $toDate = self::parseDate($input['to_date'] ?? null) ?? $today->copy()->addDays(14)->toDateString();
        if ($fromDate > $toDate) {
            throw new UnexpectedValueException('from_date must not exceed to_date');
        }
        $filter = (string) ($input['status'] ?? 'all');
        if (!in_array($filter, self::ALLOWED_FILTERS, true)) {
            throw new UnexpectedValueException('Invalid status filter');
        }

        $sameSiteIds = TeachingCampus::sameSiteIds($branch);

        $workflowsBySession = ExceptionWorkflow::query()
            ->whereIn('campus_id', $sameSiteIds)
            ->where('type', 'student_leave')
            ->whereIn('status', [...self::DIRECTOR_CAN_ACT, ExceptionWorkflow::TEACHER_PENDING, ExceptionWorkflow::PARENT_CHOOSING])
            ->get(['id', 'class_session_id', 'status', 'campus_id'])
            ->keyBy('class_session_id');

        $rows = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->leftJoin('User as u', 'u.id', '=', 'sc.TeacherID')
            ->whereIn(DB::raw(StudentClass::teachingCampusSql()), $sameSiteIds)
            ->whereDate('cs.SessionDate', '>=', $fromDate)
            ->whereDate('cs.SessionDate', '<=', $toDate)
            ->whereIn('cs.Status', ['leave', SessionStatus::LEAVE_REQUESTED])
            ->orderBy('cs.SessionDate')
            ->orderBy('cs.StartTime')
            ->get([
                'cs.id as session_id', 'st.id as student_id', 'st.name as student_name',
                'cs.SessionDate', 'cs.StartTime', 'cs.EndTime', 'cs.Status', 'u.id as teacher_id', 'u.Name as teacher_name',
            ]);

        $counts = ['leave_requested' => 0, 'teacher_pending' => 0, 'needs_makeup' => 0];
        $allItems = [];
        $attendanceLink = StaffCampusScope::appUrl('/attendance');

        foreach ($rows as $row) {
            $sid = (int) $row->student_id;
            $sessionStatus = (string) $row->Status;
            $wf = $workflowsBySession->get((int) $row->session_id);
            $wfStatus = $wf ? (string) $wf->status : null;

            $category = match (true) {
                $wfStatus === ExceptionWorkflow::TEACHER_PENDING => 'teacher_pending',
                $sessionStatus === SessionStatus::LEAVE_REQUESTED => 'leave_requested',
                default => 'needs_makeup',
            };
            $counts[$category]++;

            if ($filter !== 'all' && $category !== $filter) {
                continue;
            }

            $allItems[] = [
                'student_id' => $sid,
                'masked_name' => StudentNameMasker::mask((string) ($row->student_name ?? ''), $sid),
                'date' => substr((string) $row->SessionDate, 0, 10),
                'start_time' => substr((string) $row->StartTime, 0, 5),
                'end_time' => substr((string) $row->EndTime, 0, 5),
                'teacher_name' => PersonNameMasker::teacher($row->teacher_name, $row->teacher_id),
                'status' => $sessionStatus,
                'workflow_status' => $wfStatus,
                'category' => $category,
                // A case the director can act on opens itself; the rest open the roll-call page.
                'link' => $wf && in_array($wfStatus, self::DIRECTOR_CAN_ACT, true)
                    ? StaffCampusScope::leaveCaseUrl((int) $wf->id, (int) $wf->campus_id) : $attendanceLink,
            ];
        }

        $truncated = count($allItems) > self::MAX_ITEMS;

        return [
            'branch_id' => $branch,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'counts' => $counts,
            'truncated' => $truncated,
            'items' => array_slice($allItems, 0, self::MAX_ITEMS),
            'links' => [
                'attendance' => $attendanceLink,
                'calendar' => StaffCampusScope::appUrl('/calendar'),
            ],
        ];
    }

    private static function parseDate(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $str = (string) $raw;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $str)) {
            throw new UnexpectedValueException('Invalid date format');
        }
        $parsed = Carbon::createFromFormat('Y-m-d', $str, 'Asia/Taipei');
        if ($parsed === null || $parsed->format('Y-m-d') !== $str) {
            throw new UnexpectedValueException('Invalid calendar date');
        }

        return $str;
    }

    public function input(JsonSchema $schema): array
    {
        return [
            'branch_id' => $schema->integer()->min(1)->description('從 whoami 核對的單一分校編號')->required(),
            'from_date' => $schema->string()->description('選填，起日 YYYY-MM-DD（預設前 7 天）'),
            'to_date' => $schema->string()->description('選填，迄日 YYYY-MM-DD（預設後 14 天）'),
            'status' => $schema->string()->enum(self::ALLOWED_FILTERS)->default('all')->description('篩選：all、leave_requested、teacher_pending 或 needs_makeup'),
        ];
    }

    public function output(JsonSchema $schema): array
    {
        return [
            'branch_id' => $schema->integer()->min(1)->required(),
            'from_date' => $schema->string()->required(),
            'to_date' => $schema->string()->required(),
            'counts' => $schema->object([
                'leave_requested' => $schema->integer()->min(0)->required(),
                'teacher_pending' => $schema->integer()->min(0)->required(),
                'needs_makeup' => $schema->integer()->min(0)->required(),
            ])->withoutAdditionalProperties()->required(),
            'truncated' => $schema->boolean()->required(),
            'items' => $schema->array()->items($schema->object([
                'student_id' => $schema->integer()->required(),
                'masked_name' => $schema->string()->required(),
                'date' => $schema->string()->required(),
                'start_time' => $schema->string()->required(),
                'end_time' => $schema->string()->required(),
                'teacher_name' => $schema->string()->required(),
                'status' => $schema->string()->required(),
                'workflow_status' => $schema->string()->nullable()->required(),
                'category' => $schema->string()->required(),
                'link' => $schema->string()->required(),
            ])->withoutAdditionalProperties())->required(),
            'links' => $schema->object([
                'attendance' => $schema->string()->required(),
                'calendar' => $schema->string()->required(),
            ])->withoutAdditionalProperties()->required(),
        ];
    }
}
