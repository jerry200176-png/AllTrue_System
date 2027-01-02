<?php
// ABOUTME: Synthetic seed for the full-stack browser acceptance job (`fullstack_acceptance` in .github/workflows/ci.yml).
// ABOUTME: Fills a throwaway local MySQL with fake people only, so Playwright can click the real app against real Laravel.
//
// For the next reviewer:
// - Why this exists: PR screen checks used a fake backend, so a backend-only fix could be removed without any screen
//   check going red (#6866). This seed gives the browser a real Laravel + MySQL to talk to.
// - Where the data comes from: everything is made up in this file. No dump, no export, no .env, no secret.
//   The login below is a committed fake that only exists inside the job's own database.
// - What must not change: the refusals right below. They are the only thing that keeps this script
//   from writing anywhere but a disposable local database. Never point it at staging or production.
// - Dates are relative to today, because the server uses the real clock (no time travel as in PHPUnit).
//
// Run from backend/: php tests/Acceptance/fullstack_seed.php   (after `php artisan migrate` on an empty database)

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

const E2E_DATABASE = 'AllTrue_e2e';

$db = config('database.connections.' . config('database.default'));
$refuse = static function (string $why): never { fwrite(STDERR, "fullstack_seed refused: {$why}\n"); exit(2); };
if (config('app.env') !== 'testing') $refuse('APP_ENV is not testing');
// Laravel lets a URL, a read replica or a socket replace the host and database checked below, so any of them
// set means the real target is not the one this script looked at. Refuse before the first query.
if (!empty($db['url'])) $refuse('DATABASE_URL is set; it can point the connection somewhere else');
if (!empty($db['read']) || !empty($db['write'])) $refuse('a read or write host override is set');
if (!empty($db['unix_socket'])) $refuse('DB_SOCKET is set');
if (($db['driver'] ?? '') !== 'mysql') $refuse('database driver is not mysql');
if (!in_array($db['host'] ?? '', ['127.0.0.1', 'localhost'], true)) $refuse('database host is not local');
if (($db['database'] ?? '') !== E2E_DATABASE) $refuse('database is not ' . E2E_DATABASE);
// Ask the server too: the session really is in the throwaway database.
if ((string) (DB::selectOne('select database() as name')->name ?? '') !== E2E_DATABASE) $refuse('connected database is not ' . E2E_DATABASE);
if (DB::table('User')->exists()) $refuse('database already has users; seed only an empty, freshly migrated database');

/** Insert a row, filling NOT NULL columns that have no default, so an added column does not break the seed. */
function ins(string $table, array $values): int
{
    static $columns = [];
    $columns[$table] ??= DB::select('select column_name n, data_type d, is_nullable nl, column_default df, extra e
        from information_schema.columns where table_schema = database() and table_name = ?', [$table]);
    foreach ($columns[$table] as $c) {
        if (array_key_exists($c->n, $values) || $c->nl === 'YES' || $c->df !== null || str_contains($c->e, 'auto_increment')) continue;
        $values[$c->n] = match (true) {
            str_contains($c->d, 'int') || in_array($c->d, ['decimal', 'double', 'float'], true) => 0,
            $c->d === 'date' => today()->toDateString(),
            in_array($c->d, ['datetime', 'timestamp'], true) => now()->toDateTimeString(),
            $c->d === 'time' => '00:00:00',
            $c->d === 'json' => '{}',
            default => '',
        };
    }
    return (int) DB::table($table)->insertGetId($values);
}

// One campus, one director who logs in through the real login page, one teacher.
$campus = ins('Campus', ['name' => '合成分校', 'code' => 'e2e', 'active' => 1, 'Current' => 1]);
$staff = static function (string $login, string $name, string $type, int $admin) use ($campus): int {
    $id = ins('User', ['LoginName' => $login, 'Name' => $name, 'type' => $type, 'status' => 'active', 'employment_type' => 'full_time',
        'PSW' => Hash::make('e2e-only-not-a-secret'), 'MustChangePassword' => 0, 'phone' => '0900000000']);
    ins('UserCampus', ['UserID' => $id, 'CampusID' => $campus, 'Admin' => $admin, 'Approved' => 1]);
    return $id;
};
$director = $staff('e2e-director', '合成主任', 'D', 1);
$teacher = $staff('e2e-teacher', '合成老師', 'T', 0);
DB::table('Teacher')->insert(['id' => $teacher, 'CampusID' => $campus, 'T_Name' => '合成老師', 'Phone' => '0900000000',
    'LineID' => '', 'TelegramID' => '', 'Notify_Token' => '', 'Enable' => 1, 'MDT' => now()]);
$subject = ins('Subject', ['School_id' => 1, 'Grade_no' => 5, 'Subject_Name' => '合成數學', 'CampusID' => $campus]);

$student = static fn (string $name, string $phone): int => ins('Student', ['name' => $name, 'CampusID' => $campus, 'ClassID' => 5,
    'SchoolName' => '合成國小', 'TelegramID' => '', 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '', 'Phone' => $phone,
    'parent_name' => $name . '家長', 'parent_phone' => $phone, 'status' => 'active']);

// in-app 698: a weekly Monday 10:00 course that began four Mondays ago and runs four more weeks.
// The first Monday was taught and marked; the Mondays after it are still unmarked.
$fixedSlotStudent = $student('固定時段學生', '0911000001');
$firstMonday = today()->startOfWeek(Carbon::MONDAY)->subWeeks(4);
$course = ins('StudentClass', ['StudentID' => $fixedSlotStudent, 'GradeID' => 5, 'SubjectID' => $subject, 'TeacherID' => $teacher, 'by1' => $teacher,
    'Period' => 4, 'StartDate' => $firstMonday->toDateString(), 'EndDate' => today()->addWeeks(4)->toDateString(), 'TotalHours' => 16,
    'Charge' => 0, 'Paid' => 0, 'Rate' => 0, 'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'date', 'SessionCount' => 0, 'SessionDuration' => 120,
    'RemainingSessions' => 0, 'ClassType' => 'one_on_one', 'UsedSessions' => 0, 'week' => 1, 'time' => '10:00:00']);
ins('ClassSession', ['StudentClassID' => $course, 'SubjectID' => $subject, 'SessionDate' => $firstMonday->toDateString(), 'StartTime' => '10:00:00',
    'EndTime' => '12:00:00', 'Status' => 'attended', 'Note' => '', 'OriginalSessionDate' => $firstMonday->toDateString(), 'OriginalStartTimeHM' => '10:00']);

// in-app 700: a student whose parent's LINE is bound and verified, with the guardian link and a live parent session.
$boundStudent = $student('綁定學生', '0911000002');
$line = 'Ue2e' . str_repeat('0', 28);   // made-up LINE id, shaped like a real one
$binding = ins('student_line_bindings', ['student_id' => $boundStudent, 'line_user_id' => $line, 'campus_id' => $campus,
    'bound_at' => now(), 'verified_at' => now(), 'verification_method' => 'contact_phone']);
$guardian = ins('guardians', ['display_name' => '綁定學生家長', 'phone' => '0911000002', 'phone_normalized' => '0911000002', 'line_user_id' => $line]);
ins('student_guardians', ['student_id' => $boundStudent, 'guardian_id' => $guardian, 'campus_id' => $campus, 'role' => 'guardian', 'is_primary' => 1,
    'status' => 'active', 'notify_learning_feedback' => 1, 'notify_tuition' => 1, 'source' => 'line_binding', 'student_line_binding_id' => $binding]);
ins('ParentSession', ['StudentID' => $boundStudent, 'line_user_id' => $line, 'TokenHash' => hash('sha256', 'e2e-parent-session'),
    'ExpiresAt' => now()->addDays(7)]);

// in-app 697: three reports filed by the director. "舊" is the one the test adds a reply to. "較新" was filed later
// and only has an internal note from today, which the reporter must not see counted as activity. "先前已補充" got a
// public reply yesterday that left updated_at untouched, the way replies were stored before the fix (#6792).
$report = static function (string $title, int $daysAgo) use ($campus, $director): int {
    $at = now()->subDays($daysAgo)->toDateTimeString();
    return ins('bug_reports', ['CampusID' => $campus, 'reporter_user_id' => $director, 'title' => $title,
        'description' => '合成回報內容', 'severity' => 'low', 'status' => 'triaged', 'created_at' => $at, 'updated_at' => $at]);
};
$report('合成回報：舊的問題', 6);
$newerReport = $report('合成回報：較新的問題', 2);
$repliedReport = $report('合成回報：先前已補充', 5);
ins('bug_report_comments', ['bug_report_id' => $repliedReport, 'author_user_id' => $director, 'body' => '合成補充：昨天又遇到一次',
    'is_internal_note' => 0, 'created_at' => now()->subDay()->toDateTimeString()]);
ins('bug_report_comments', ['bug_report_id' => $newerReport, 'author_user_id' => $director, 'body' => '合成內部備註',
    'is_internal_note' => 1, 'created_at' => now()->toDateTimeString()]);

// in-app 701: a suspended teacher who still holds one card at each of two campuses, and a director of both.
// The director has both campuses on purpose: the server then accepts a card change at either one, so only the screen
// keeps a release at the first campus away from the second card. These campuses are separate from the ones above.
$cardCampusA = ins('Campus', ['name' => '退卡甲校', 'code' => 'e2ea', 'active' => 1, 'Current' => 1]);
$cardCampusB = ins('Campus', ['name' => '退卡乙校', 'code' => 'e2eb', 'active' => 1, 'Current' => 1]);
$person = static fn (string $login, string $name, string $type, string $status): int => ins('User', ['LoginName' => $login,
    'Name' => $name, 'type' => $type, 'status' => $status, 'employment_type' => 'full_time',
    'PSW' => Hash::make('e2e-only-not-a-secret'), 'MustChangePassword' => 0, 'phone' => '0900000000']);
$cardDirector = $person('e2e-card-director', '合成退卡主任', 'D', 'active');
$formerTeacher = $person('e2e-former-teacher', '合成停用老師', 'T', 'suspended');
foreach ([$cardCampusA => 'SYN-CARD-A', $cardCampusB => 'SYN-CARD-B'] as $cardCampus => $card) {
    ins('UserCampus', ['UserID' => $cardDirector, 'CampusID' => $cardCampus, 'Admin' => 1, 'Approved' => 1]);
    ins('UserCampus', ['UserID' => $formerTeacher, 'CampusID' => $cardCampus, 'Admin' => 0, 'Approved' => 1, 'RFID' => $card]);
}

echo json_encode(['campus' => $campus, 'director' => $director, 'course' => $course, 'binding' => $binding,
    'first_monday' => $firstMonday->toDateString()]), "\n";
