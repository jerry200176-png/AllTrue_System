<?php

namespace App\Services\StaffReads;

use App\Models\Invoice;
use App\Models\PaymentReport;
use App\Models\Student;
use App\Services\LessonBalance;
use App\Support\SessionStatus;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * Director masked student overview (FSD-2026-12-15-MCP-MASKED-STUDENT):
 * Active courses, remaining sessions, upcoming classes, recent leaves, and billing status.
 * Strictly masked names, zero contact/guardian/bank PII, campus-scoped, read-only.
 */
final class StudentSnapshot implements ReadOperation
{
    private const MAX_STUDENTS = 10;

    public function read(Request $actor, array $input): array
    {
        $branch = StaffCampusScope::assertBranchAccess($actor, $input['branch_id'] ?? null);
        $studentId = isset($input['student_id']) ? (int) $input['student_id'] : null;
        $keyword = isset($input['student_name']) ? trim((string) $input['student_name']) : '';
        if (($studentId === null || $studentId < 1) && $keyword === '') {
            throw new UnexpectedValueException('student_name or student_id is required');
        }

        $query = Student::query()
            ->where('CampusID', $branch)
            ->when($studentId !== null && $studentId > 0, static fn ($q) => $q->where('id', $studentId))
            ->when($keyword !== '', static function ($q) use ($keyword): void {
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $keyword);
                $q->where('name', 'like', '%' . $escaped . '%');
            })
            ->select(['id', 'name', 'enable'])
            ->orderByDesc('enable')
            ->orderBy('id');

        $rows = $query->limit(self::MAX_STUDENTS + 1)->get();
        $truncated = $rows->count() > self::MAX_STUDENTS;
        $matched = $rows->take(self::MAX_STUDENTS);
        $studentIds = $matched->pluck('id')->map(static fn ($id) => (int) $id)->all();

        if ($studentIds === []) {
            return [
                'branch_id' => $branch,
                'truncated' => false,
                'students' => [],
                'links' => self::links(),
            ];
        }

        $today = Carbon::today('Asia/Taipei')->toDateString();
        $leaveFrom = Carbon::today('Asia/Taipei')->subDays(30)->toDateString();

        $coursesByStudent = DB::table('StudentClass as sc')
            ->leftJoin('Subject as sub', 'sub.id', '=', 'sc.SubjectID')
            ->leftJoin('User as u', 'u.id', '=', 'sc.TeacherID')
            ->whereIn('sc.StudentID', $studentIds)
            ->where(static fn ($q) => $q->where('sc.Stop', 0)->orWhereNull('sc.Stop'))
            ->orderBy('sc.ID')
            ->get([
                'sc.ID as course_id', 'sc.StudentID as student_id', 'sc.ClassType as class_type',
                'sc.ScheduleMode as schedule_mode',
                'sc.Paid as paid', 'sub.Subject_Name as subject_name', 'u.id as teacher_id', 'u.Name as teacher_name',
            ])
            ->groupBy('student_id');
        $balances = app(LessonBalance::class)->forCourses($coursesByStudent->flatten(1)->pluck('course_id')->all());

        $pendingReportsByStudent = PaymentReport::query()
            ->whereIn('StudentID', $studentIds)
            ->where('status', 'pending')
            ->get(['StudentID', 'StudentClassID', 'InvoiceID'])
            ->groupBy('StudentID');

        $upcomingByStudent = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->leftJoin('User as u', 'u.id', '=', 'sc.TeacherID')
            ->whereIn('sc.StudentID', $studentIds)
            ->whereDate('cs.SessionDate', '>=', $today)
            ->whereNotIn('cs.Status', SessionStatus::futureReservationExclusionStatuses())
            ->orderBy('cs.SessionDate')->orderBy('cs.StartTime')
            ->get(['sc.StudentID as student_id', 'cs.SessionDate', 'cs.StartTime', 'cs.EndTime', 'cs.Status', 'u.id as teacher_id', 'u.Name as teacher_name'])
            ->groupBy('student_id');

        $leavesByStudent = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->whereIn('sc.StudentID', $studentIds)
            ->whereDate('cs.SessionDate', '>=', $leaveFrom)
            ->whereIn('cs.Status', ['leave', SessionStatus::LEAVE_REQUESTED])
            ->orderByDesc('cs.SessionDate')->orderByDesc('cs.StartTime')
            ->get(['sc.StudentID as student_id', 'cs.SessionDate', 'cs.StartTime', 'cs.EndTime', 'cs.Status'])
            ->groupBy('student_id');

        $invoicesByStudent = Invoice::query()
            ->whereIn('StudentID', $studentIds)
            ->whereNotIn('Status', ['void', Invoice::STATUS_ESTIMATE])
            ->get(['id', 'StudentID', 'TotalAmount', 'PaidAmount', 'Status'])
            ->groupBy('StudentID');

        $students = [];
        foreach ($matched as $st) {
            $sid = (int) $st->id;
            $pendingReports = $pendingReportsByStudent->get($sid, collect());
            $pendingCourseIds = $pendingReports->pluck('StudentClassID')->filter()->map(static fn ($id) => (int) $id)->all();

            $activeCourses = [];
            foreach ($coursesByStudent->get($sid, collect()) as $c) {
                $cid = (int) $c->course_id;
                $activeCourses[] = [
                    'course_id' => $cid,
                    'subject_name' => (string) ($c->subject_name ?? '未指定科目'),
                    'teacher_name' => PersonNameMasker::teacher($c->teacher_name, $c->teacher_id, '未指定老師'),
                    'class_type' => (string) ($c->class_type ?? 'one_on_one'),
                    'schedule_mode' => (string) ($c->schedule_mode ?? 'count'),
                    'remaining_sessions' => max(0, (int) ($balances[$cid]['remaining'] ?? 0)),
                    'shared_plan_id' => $balances[$cid]['package_id'] ?? null,
                    'paid_confirmed' => (int) ($c->paid ?? 0) === 1,
                    'has_pending_payment_report' => in_array($cid, $pendingCourseIds, true),
                ];
            }

            $upcoming = [];
            foreach ($upcomingByStudent->get($sid, collect())->take(5) as $s) {
                $upcoming[] = [
                    'date' => substr((string) $s->SessionDate, 0, 10),
                    'start_time' => substr((string) $s->StartTime, 0, 5),
                    'end_time' => substr((string) $s->EndTime, 0, 5),
                    'status' => (string) $s->Status,
                    'teacher_name' => PersonNameMasker::teacher($s->teacher_name, $s->teacher_id),
                ];
            }

            $recentLeaves = [];
            foreach ($leavesByStudent->get($sid, collect())->take(5) as $l) {
                $recentLeaves[] = [
                    'date' => substr((string) $l->SessionDate, 0, 10),
                    'start_time' => substr((string) $l->StartTime, 0, 5),
                    'end_time' => substr((string) $l->EndTime, 0, 5),
                    'status' => (string) $l->Status,
                ];
            }

            $paidCount = 0;
            $unpaidCount = 0;
            $partialCount = 0;
            $unpaidAmount = 0;
            foreach ($invoicesByStudent->get($sid, collect()) as $inv) {
                $status = strtolower((string) $inv->Status);
                if ($status === 'paid') {
                    $paidCount++;
                } elseif ($status === 'partial') {
                    $partialCount++;
                    $unpaidAmount += max(0, (int) $inv->TotalAmount - (int) $inv->PaidAmount);
                } else {
                    $unpaidCount++;
                    $unpaidAmount += max(0, (int) $inv->TotalAmount - (int) $inv->PaidAmount);
                }
            }

            $students[] = [
                'student_id' => $sid,
                'masked_name' => StudentNameMasker::mask($st->name, $sid),
                'active_courses' => $activeCourses,
                'upcoming_sessions' => $upcoming,
                'recent_leaves' => $recentLeaves,
                'billing_summary' => [
                    'paid_invoices' => $paidCount,
                    'unpaid_invoices' => $unpaidCount,
                    'partial_invoices' => $partialCount,
                    'pending_payment_reports' => $pendingReports->count(),
                    'unpaid_amount' => $unpaidAmount,
                ],
            ];
        }

        return [
            'branch_id' => $branch,
            'truncated' => $truncated,
            'students' => $students,
            'links' => self::links(),
        ];
    }

    /** @return array{students:string,courses:string,billing:string} */
    private static function links(): array
    {
        return [
            'students' => StaffCampusScope::appUrl('/students'),
            'courses' => StaffCampusScope::appUrl('/courses'),
            'billing' => StaffCampusScope::appUrl('/tuition-collection'),
        ];
    }

    public function input(JsonSchema $schema): array
    {
        return [
            'branch_id' => $schema->integer()->min(1)->description('從 whoami 核對的單一分校編號')->required(),
            'student_name' => $schema->string()->min(1)->max(40)->description('學生姓名關鍵字（與 student_id 至少擇一）'),
            'student_id' => $schema->integer()->min(1)->description('學生編號（與 student_name 至少擇一）'),
        ];
    }

    public function output(JsonSchema $schema): array
    {
        return [
            'branch_id' => $schema->integer()->min(1)->required(),
            'truncated' => $schema->boolean()->required(),
            'students' => $schema->array()->items($schema->object([
                'student_id' => $schema->integer()->required(),
                'masked_name' => $schema->string()->required(),
                'active_courses' => $schema->array()->items($schema->object([
                    'course_id' => $schema->integer()->required(),
                    'subject_name' => $schema->string()->required(),
                    'teacher_name' => $schema->string()->required(),
                    'class_type' => $schema->string()->required(),
                    'schedule_mode' => $schema->string()->required(),
                    'remaining_sessions' => $schema->integer()->min(0)->required(),
                    'shared_plan_id' => $schema->integer()->nullable()->description('共用方案編號。同編號的課程共用同一個剩餘堂數，不能相加')->required(),
                    'paid_confirmed' => $schema->boolean()->required(),
                    'has_pending_payment_report' => $schema->boolean()->required(),
                ])->withoutAdditionalProperties())->required(),
                'upcoming_sessions' => $schema->array()->items($schema->object([
                    'date' => $schema->string()->required(),
                    'start_time' => $schema->string()->required(),
                    'end_time' => $schema->string()->required(),
                    'status' => $schema->string()->required(),
                    'teacher_name' => $schema->string()->required(),
                ])->withoutAdditionalProperties())->required(),
                'recent_leaves' => $schema->array()->items($schema->object([
                    'date' => $schema->string()->required(),
                    'start_time' => $schema->string()->required(),
                    'end_time' => $schema->string()->required(),
                    'status' => $schema->string()->required(),
                ])->withoutAdditionalProperties())->required(),
                'billing_summary' => $schema->object([
                    'paid_invoices' => $schema->integer()->min(0)->required(),
                    'unpaid_invoices' => $schema->integer()->min(0)->required(),
                    'partial_invoices' => $schema->integer()->min(0)->required(),
                    'pending_payment_reports' => $schema->integer()->min(0)->required(),
                    'unpaid_amount' => $schema->integer()->min(0)->required(),
                ])->withoutAdditionalProperties()->required(),
            ])->withoutAdditionalProperties())->required(),
            'links' => $schema->object([
                'students' => $schema->string()->required(),
                'courses' => $schema->string()->required(),
                'billing' => $schema->string()->required(),
            ])->withoutAdditionalProperties()->required(),
        ];
    }
}
