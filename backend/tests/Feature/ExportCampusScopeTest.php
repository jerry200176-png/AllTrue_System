<?php

namespace Tests\Feature;

use App\Exports\InvoicesExport;
use App\Exports\StudentClassesExport;
use App\Http\Controllers\ExportController;
use App\Models\Campus;
use App\Models\Invoice;
use App\Models\Student;
use App\Models\StudentClass;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/** The invoice and course exports hold only the caller's campuses. */
class ExportCampusScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_exports_hold_only_the_callers_campuses(): void
    {
        $campuses = [];
        $courses = [];
        $invoices = [];
        foreach (['甲', '乙'] as $name) {
            $campus = Campus::factory()->create();
            $student = Student::create(['name' => "合成{$name}", 'CampusID' => $campus->id, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
            $courses[] = StudentClass::create([
                'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1, 'by1' => 1,
                'TotalHours' => 8, 'StartDate' => now(), 'RemainingSessions' => 4, 'SessionCount' => 8,
            ])->ID;
            $invoices[] = Invoice::create([
                'StudentID' => $student->id, 'IssueDate' => '2030-01-01', 'DueDate' => '2030-01-15',
                'TotalAmount' => 100, 'PaidAmount' => 0, 'Status' => 'unpaid',
            ])->id;
            $campuses[] = (int) $campus->id;
        }

        foreach ([
            ['director', [$campuses[0]], [$courses[0]], [$invoices[0]]],
            ['director', [], [], []],
            ['super_admin', [], $courses, $invoices],
        ] as [$role, $campusIds, $wantCourses, $wantInvoices]) {
            $request = new Request();
            $request->attributes->add(['auth_role' => $role, 'auth_campus_ids' => $campusIds]);

            Excel::fake();
            app(ExportController::class)->studentClasses($request);
            Excel::assertDownloaded('student_classes.xlsx', function (StudentClassesExport $export) use ($wantCourses): bool {
                $this->assertEqualsCanonicalizing($wantCourses, $export->collection()->pluck('ID')->all());

                return true;
            });
            app(ExportController::class)->invoices($request);
            Excel::assertDownloaded('invoices.xlsx', function (InvoicesExport $export) use ($wantInvoices): bool {
                $this->assertEqualsCanonicalizing($wantInvoices, $export->collection()->pluck('id')->all());

                return true;
            });
        }
    }
}
