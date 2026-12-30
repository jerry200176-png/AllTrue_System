<?php

namespace Tests\Feature;

use App\Models\Campus;
use App\Models\Guardian;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\StudentLineBinding;
use App\Services\Line\ParentLinePush;
use App\Services\ParentBinding\BindingService;
use App\Services\ParentBinding\GuardianSyncService;
use App\Services\ParentBinding\LinePairingService;
use App\Services\ParentBinding\ParentGuardianAccessService;
use Database\Factories\CampusFactory;
use Database\Factories\StudentFactory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\WithRepairSwitch;
use Tests\TestCase;

/** #6695: a contact phone proven for one child binds the campus's other enabled children with that phone. */
class LineSiblingBindingTest extends TestCase
{
    use RefreshDatabase;
    use WithRepairSwitch;

    private const PHONE = '0912345678';

    private Campus $campus;

    private string $line;

    protected function setUp(): void
    {
        parent::setUp();
        config(['feature_flags.values' => ['FEATURE_PARENT_BINDING_PAIRING' => true]]);
        Http::fake(['https://api.line.me/v2/bot/message/reply' => Http::response(['ok' => true], 200)]);
        $this->campus = CampusFactory::new()->create();
        $this->line = 'U' . str_repeat('a', 32);
    }

    /** @param array<string, mixed> $attrs */
    private function student(string $name, array $attrs = []): Student
    {
        return StudentFactory::new()->create($attrs + [
            'name' => $name, 'CampusID' => $this->campus->id, 'enable' => 1, 'Phone' => '', 'parent_phone' => self::PHONE,
        ]);
    }

    private function send(string $text): void
    {
        DB::table('Campus')->where('id', $this->campus->id)->update(['messaging_channel_secret' => 's', 'messaging_channel_token' => 't']);
        $body = json_encode(['events' => [[
            'type' => 'message', 'source' => ['userId' => $this->line], 'message' => ['type' => 'text', 'text' => $text], 'replyToken' => 'r',
        ]]]);
        $this->call('POST', "/api/v1/line/webhook/{$this->campus->id}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_LINE_SIGNATURE' => base64_encode(hash_hmac('sha256', $body, 's', true)),
        ], $body)->assertOk();
    }

    private function lastReply(): string
    {
        $replies = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/message/reply'));

        return json_encode($replies->last()[0]->data()['messages'][0], JSON_UNESCAPED_UNICODE);
    }

    private function bound(Student $student, string $method = 'contact_phone', ?string $line = null): void
    {
        $line ??= $this->line;
        $binding = StudentLineBinding::create([
            'student_id' => $student->id, 'line_user_id' => $line, 'campus_id' => $student->CampusID,
            'bound_at' => now(), 'verified_at' => now(), 'verification_method' => $method,
        ]);
        app(GuardianSyncService::class)->linkFromLineBinding($student, $line, (int) $binding->id, $method !== 'pairing_code');
    }

    /** @param Student ...$expected exactly the students verified-bound to this LINE user */
    private function assertBoundExactly(Student ...$expected): void
    {
        $this->assertEqualsCanonicalizing(
            array_map(fn (Student $s) => (int) $s->id, $expected),
            StudentLineBinding::where('line_user_id', $this->line)->verified()->pluck('student_id')->map(fn ($id) => (int) $id)->all()
        );
    }

    /** @param array<string, bool> $options */
    private function command(array $options = []): string
    {
        $this->assertSame(0, Artisan::call('line:bind-siblings', $options));

        return Artisan::output();
    }

    public function test_one_message_binds_all_three_siblings_and_the_reply_names_them(): void
    {
        $kids = [$this->student('手足甲'), $this->student('手足乙', ['parent_phone' => '0912-345-678']), $this->student('手足丙', ['parent_phone' => '', 'Phone' => self::PHONE])];

        $this->send('綁定 手足甲 ' . self::PHONE);

        $this->assertBoundExactly(...$kids);
        $this->assertStringContainsString('手足甲、手足乙、手足丙 的帳號已連結至', $this->lastReply());
        $this->assertSame(3, DB::table('security_audit_events')->where('event_type', 'line.binding.created')->count());
        $this->assertSame(3, StudentLineBinding::where('verification_method', 'contact_phone')->count());
        foreach ($kids as $kid) {
            $this->assertCount(1, app(ParentLinePush::class)->bindings((int) $kid->id, (int) $this->campus->id));
        }
    }

    public function test_binding_by_student_id_binds_the_siblings_too(): void
    {
        $named = $this->student('手足甲');
        $sibling = $this->student('手足乙');

        $this->send("綁定 {$named->id} " . self::PHONE);

        $this->assertBoundExactly($named, $sibling);
        $this->assertStringContainsString('手足甲、手足乙', $this->lastReply());
    }

    public function test_siblings_are_bound_and_reachable_when_guardian_records_are_in_use(): void
    {
        config(['perfflags.multi_guardian_enabled' => true]);
        $kids = [$this->student('手足甲'), $this->student('手足乙')];
        // This child's own phone columns say something else; the shared phone is on the guardian record only.
        $viaGuardian = $this->student('手足丙');
        foreach ([...$kids, $viaGuardian] as $kid) {
            app(GuardianSyncService::class)->syncPrimaryFromStudent($kid);
        }
        DB::table('Student')->where('id', $viaGuardian->id)->update(['parent_phone' => '0999000111']);

        $this->send('綁定 手足甲 ' . self::PHONE);

        $this->assertBoundExactly($viaGuardian, ...$kids);
        $access = app(ParentGuardianAccessService::class);
        $this->assertCount(3, $access->studentsForLineUser($this->line));
        // The stale column of the third child must not replace the phone the parent just proved.
        $this->assertSame(self::PHONE, Guardian::where('line_user_id', $this->line)->sole()->phone_normalized);
        $this->assertTrue($access->phoneMayAccessStudent(self::PHONE, (int) $kids[0]->id));
        $this->assertFalse($access->phoneMayAccessStudent('0999000111', (int) $kids[0]->id));
    }

    public function test_the_command_keeps_the_guardians_phone_when_a_sibling_has_a_stale_column(): void
    {
        config(['perfflags.multi_guardian_enabled' => true]);
        $source = $this->student('手足甲');
        $sibling = $this->student('手足乙');
        foreach ([$source, $sibling] as $kid) {
            app(GuardianSyncService::class)->syncPrimaryFromStudent($kid);
        }
        DB::table('Student')->where('id', $sibling->id)->update(['parent_phone' => '0999000111']);
        $this->bound($source);

        $this->assertStringContainsString('mode=apply bindings=1', $this->command(['--apply' => true]));

        $this->assertSame(self::PHONE, Guardian::where('line_user_id', $this->line)->sole()->phone_normalized);
        $this->assertStringContainsString('mode=apply bindings=0', $this->command(['--apply' => true]));
    }

    public function test_another_campus_a_disabled_child_and_a_different_phone_are_not_bound(): void
    {
        $named = $this->student('手足甲');
        $sibling = $this->student('手足乙');
        $this->student('他校生', ['CampusID' => CampusFactory::new()->create()->id]);
        $this->student('停用生', ['enable' => 0]);
        $this->student('別家生', ['parent_phone' => '0987654321']);
        $this->student('無號生', ['parent_phone' => '']);

        $this->send('綁定 手足甲 ' . self::PHONE);

        $this->assertBoundExactly($named, $sibling);
        foreach (['他校生', '停用生', '別家生', '無號生'] as $name) {
            $this->assertStringNotContainsString($name, $this->lastReply());
        }
    }

    public function test_a_stale_phone_column_does_not_bind_a_child_whose_guardian_has_another_phone(): void
    {
        config(['perfflags.multi_guardian_enabled' => true]);
        $named = $this->student('手足甲');
        $other = $this->student('別家生', ['parent_phone' => '0987654321']);
        foreach ([$named, $other] as $kid) {
            app(GuardianSyncService::class)->syncPrimaryFromStudent($kid);
        }
        DB::table('Student')->where('id', $other->id)->update(['parent_phone' => self::PHONE]);

        $this->send('綁定 手足甲 ' . self::PHONE);

        $this->assertBoundExactly($named);
    }

    public function test_a_child_this_parent_was_removed_from_comes_back_only_when_named(): void
    {
        $named = $this->student('手足甲');
        $removed = $this->student('手足乙');
        $this->send('綁定 手足甲 ' . self::PHONE);
        $this->assertBoundExactly($named, $removed);
        $row = StudentLineBinding::where('student_id', $removed->id)->sole();
        $this->assertTrue(app(BindingService::class)->deleteBinding((int) $row->id));

        $this->assertStringContainsString('mode=apply bindings=0', $this->command(['--apply' => true]));
        $this->send('綁定 手足甲 ' . self::PHONE);
        $this->assertBoundExactly($named);
        $this->assertStringNotContainsString('手足乙', $this->lastReply());

        $this->send('綁定 手足乙 ' . self::PHONE);
        $this->assertBoundExactly($named, $removed);
    }

    public function test_a_child_whose_phone_only_guardian_was_removed_is_not_bound(): void
    {
        $named = $this->student('手足甲');
        $removed = $this->student('手足乙');
        $this->bound($named);
        // Same phone, but a record without a LINE ID, separate from this parent's own.
        $phoneOnly = Guardian::create(['phone' => self::PHONE, 'phone_normalized' => self::PHONE]);
        StudentGuardian::create(['student_id' => $removed->id, 'guardian_id' => $phoneOnly->id, 'campus_id' => $this->campus->id,
            'role' => 'guardian', 'is_primary' => false, 'status' => 'revoked', 'source' => 'staff']);

        $this->send('綁定 手足甲 ' . self::PHONE);

        $this->assertBoundExactly($named);
    }

    public function test_a_phone_of_the_childs_other_guardian_neither_spreads_nor_changes_this_parents_record(): void
    {
        config(['perfflags.multi_guardian_enabled' => true]);
        $named = $this->student('手足甲');
        $elsewhere = $this->student('他校生', ['CampusID' => CampusFactory::new()->create()->id]);
        $this->bound($elsewhere);
        $this->bound($named);
        $otherPhone = '0987654321';
        app(GuardianSyncService::class)->upsertRelationship($named, ['phone' => $otherPhone]);
        $this->student('別家生', ['parent_phone' => $otherPhone]);
        $before = Guardian::where('line_user_id', $this->line)->sole()->getAttributes();

        $this->send('綁定 手足甲 ' . $otherPhone);

        $this->assertBoundExactly($named, $elsewhere);
        $this->assertStringNotContainsString('別家生', $this->lastReply());
        $this->assertSame($before, Guardian::where('line_user_id', $this->line)->sole()->getAttributes());
        $access = app(ParentGuardianAccessService::class);
        $this->assertTrue($access->phoneMayAccessStudent(self::PHONE, (int) $elsewhere->id));
        $this->assertFalse($access->phoneMayAccessStudent($otherPhone, (int) $elsewhere->id));
    }

    public function test_adding_a_sibling_leaves_the_parents_name_and_phone_as_they_were(): void
    {
        $named = $this->student('手足甲', ['parent_name' => '家長甲', 'parent_phone' => '0912-345-678']);
        $sibling = $this->student('手足乙', ['parent_name' => '家長乙']);
        $this->bound($named);
        $before = Guardian::where('line_user_id', $this->line)->sole()->getAttributes();

        $this->send('綁定 手足甲 ' . self::PHONE);

        $this->assertBoundExactly($named, $sibling);
        $this->assertSame($before, Guardian::where('line_user_id', $this->line)->sole()->getAttributes());
    }

    public function test_a_failed_match_binds_no_one(): void
    {
        $this->student('手足甲');
        $this->student('別家生', ['parent_phone' => '0987654321']);

        // The phone is a real family's phone, but not the named child's.
        $this->send('綁定 手足甲 0987654321');
        $this->send('綁定 手足甲 +++');

        $this->assertBoundExactly();
    }

    public function test_a_qr_scan_binds_only_its_own_child(): void
    {
        $child = $this->student('手足甲');
        $sibling = $this->student('手足乙');

        $this->send('綁定碼 ' . app(LinePairingService::class)->issue($child, (int) $this->campus->id, null, 168)['code']);
        $this->assertBoundExactly($child);

        // The same scan is no phone proof for the command either.
        $this->command(['--apply' => true]);
        $this->assertBoundExactly($child);

        // Nor does naming the scanned child again: this parent's record still has no proven phone.
        $this->send('綁定 手足甲 ' . self::PHONE);
        $this->assertBoundExactly($child);

        // Naming another child proves the phone and binds the rest.
        $third = $this->student('手足丙');
        $this->send('綁定 手足乙 ' . self::PHONE);
        $this->assertBoundExactly($child, $sibling, $third);
    }

    public function test_retyping_a_bound_child_binds_the_missing_siblings(): void
    {
        $named = $this->student('手足甲');
        $sibling = $this->student('手足乙');
        $this->bound($named);

        $this->send('綁定 手足甲 ' . self::PHONE);

        $this->assertBoundExactly($named, $sibling);
        $this->assertStringContainsString('手足乙 的帳號已連結至', $this->lastReply());

        $this->send('綁定 手足甲 ' . self::PHONE);
        $this->assertStringContainsString('「手足甲」已經綁定過了', $this->lastReply());
    }

    public function test_the_command_previews_then_binds_then_has_nothing_left(): void
    {
        $source = $this->student('手足甲');
        $siblings = [$this->student('手足乙'), $this->student('手足丙')];
        $this->student('停用生', ['enable' => 0]);
        $this->student('別家生', ['parent_phone' => '0987654321']);
        $otherCampus = CampusFactory::new()->create();
        $this->student('他校生', ['CampusID' => $otherCampus->id]);
        $this->bound($source);
        // Two bound children without a phone are no family.
        $this->bound($this->student('無號甲', ['parent_phone' => '']), 'contact_phone', 'U' . str_repeat('b', 32));
        $this->student('無號乙', ['parent_phone' => '']);
        $line = "campus_id={$this->campus->id} line_users=1 bindings=2";

        $preview = $this->command();
        $this->assertStringContainsString($line, $preview);
        $this->assertStringContainsString('mode=preview bindings=2', $preview);
        $this->assertStringNotContainsString('手足', $preview);
        $this->assertStringNotContainsString(self::PHONE, $preview);
        $this->assertStringNotContainsString($this->line, $preview);
        $this->assertBoundExactly($source);
        $this->assertSame(0, DB::table('security_audit_events')->where('event_type', 'like', 'line.binding.%')->count());

        $this->assertStringContainsString('mode=apply bindings=2', $this->command(['--apply' => true]));
        $this->assertBoundExactly($source, ...$siblings);
        $this->assertSame(2, DB::table('security_audit_events')->where('event_type', 'line.binding.created')->count());

        $this->assertStringContainsString('mode=apply bindings=0', $this->command(['--apply' => true]));
        $this->assertSame(3, StudentLineBinding::where('line_user_id', $this->line)->count());
    }

    public function test_the_command_skips_a_binding_left_at_a_campus_the_child_has_moved_from(): void
    {
        $moved = $this->student('手足甲');
        $this->student('手足乙');
        $this->bound($moved);
        $moved->update(['CampusID' => CampusFactory::new()->create()->id]);

        $this->assertStringContainsString('mode=apply bindings=0', $this->command(['--apply' => true]));
    }

    public function test_the_command_does_not_spread_through_another_guardians_phone(): void
    {
        config(['perfflags.multi_guardian_enabled' => true]);
        $source = $this->student('手足甲');
        $other = $this->student('別家生', ['parent_phone' => '0987654321']);
        foreach ([$source, $other] as $kid) {
            app(GuardianSyncService::class)->syncPrimaryFromStudent($kid);
        }
        // The other child's second guardian shares the phone; its own contact phone is a different one.
        app(GuardianSyncService::class)->upsertRelationship($other, ['phone' => self::PHONE]);
        $this->bound($source);

        $this->assertStringContainsString('mode=apply bindings=0', $this->command(['--apply' => true]));
        $this->assertBoundExactly($source);
    }

    /** @return array<string, array{\Closure(Student, string): void}> */
    public static function staleSources(): array
    {
        $link = fn (Student $s) => StudentGuardian::where('student_id', $s->id);

        return [
            'child disabled' => [fn (Student $s) => $s->update(['enable' => 0])],
            'family phone changed since' => [function (Student $s): void {
                $s->update(['parent_phone' => '0955666777']);
                Student::where('name', '手足乙')->update(['parent_phone' => '0955666777']);
            }],
            'link suspended' => [fn (Student $s) => $link($s)->update(['status' => 'suspended'])],
            'link read-only' => [fn (Student $s) => $link($s)->update(['status' => 'read_only'])],
            'no guardian link' => [fn (Student $s) => $link($s)->delete()],
        ];
    }

    #[DataProvider('staleSources')]
    public function test_the_command_ignores_a_source_no_longer_shown_to_be_this_guardian(\Closure $change): void
    {
        $source = $this->student('手足甲');
        $this->student('手足乙');
        $this->bound($source);
        $this->assertStringContainsString('mode=preview bindings=1', $this->command());

        $change($source);

        $this->assertStringContainsString('mode=preview bindings=0', $this->command());
        $this->assertStringContainsString('mode=apply bindings=0', $this->command(['--apply' => true]));
        $this->assertBoundExactly($source);
    }

    public function test_naming_a_disabled_child_does_not_spread(): void
    {
        $named = $this->student('停用生', ['enable' => 0]);
        $this->student('手足乙');

        $this->send('綁定 停用生 ' . self::PHONE);

        $this->assertBoundExactly($named);
    }

    public function test_a_restricted_link_is_never_upgraded_and_an_active_one_keeps_its_notification_choice(): void
    {
        $named = $this->student('手足甲');
        $this->bound($named);
        $guardianId = (int) Guardian::where('line_user_id', $this->line)->sole()->id;
        $links = [];
        foreach (['read_only', 'suspended', 'pending', 'active'] as $status) {
            $kid = $this->student('手足' . $status);
            $links[$status] = StudentGuardian::create([
                'student_id' => $kid->id, 'guardian_id' => $guardianId, 'campus_id' => $this->campus->id, 'role' => 'guardian',
                'is_primary' => false, 'status' => $status, 'source' => 'staff', 'notify_tuition' => false, 'notify_learning_feedback' => false,
            ]);
        }

        $this->send('綁定 手足甲 ' . self::PHONE);
        $this->command(['--apply' => true]);

        $this->assertBoundExactly($named, Student::where('name', '手足active')->sole());
        foreach ($links as $status => $link) {
            $link->refresh();
            $this->assertSame([$status, false, false], [$link->status, $link->notify_tuition, $link->notify_learning_feedback]);
        }
    }

    public function test_a_removal_before_the_lock_is_taken_is_not_undone(): void
    {
        $named = $this->student('手足甲');
        $sibling = $this->student('手足乙');
        $this->bound($named);
        $this->bound($sibling);
        StudentLineBinding::where('student_id', $sibling->id)->update(['verified_at' => null]); // now a candidate again
        $removed = false;
        DB::listen(function ($query) use (&$removed, $sibling): void {
            if (!$removed && str_contains($query->sql, 'GET_LOCK')) {
                $removed = true;
                StudentGuardian::where('student_id', $sibling->id)->update(['status' => 'revoked']);
            }
        });

        $this->send('綁定 手足甲 ' . self::PHONE);

        $this->assertTrue($removed);
        $this->assertBoundExactly($named);
        $this->assertSame('revoked', StudentGuardian::where('student_id', $sibling->id)->sole()->status);
    }

    public function test_apply_outside_local_needs_force_and_the_repair_switch(): void
    {
        $this->bound($this->student('手足甲'));
        $this->student('手足乙');
        config(['app.env' => 'production']);

        $this->withRepairSwitch(false, function (): void {
            $this->assertSame(1, Artisan::call('line:bind-siblings', ['--apply' => true]));
            $this->assertStringContainsString('--force required', Artisan::output());
            $this->assertSame(1, Artisan::call('line:bind-siblings', ['--apply' => true, '--force' => true]));
            $this->assertStringContainsString('ALLOW_PROD_REPAIR=1 required', Artisan::output());
            $this->assertSame(1, StudentLineBinding::count());
        });
    }

    public function test_same_campus_cannot_use_a_suspended_source_link(): void
    {
        $first = $this->student('手足甲');
        $this->bound($first);
        StudentGuardian::where('student_id', $first->id)->update(['status' => 'suspended']);
        $this->student('手足乙');

        $this->send('綁定 手足甲 ' . self::PHONE);
        $this->assertBoundExactly($first);
        $this->assertStringNotContainsString('手足乙', $this->lastReply());
    }

    public function test_same_campus_does_not_spread_a_landline(): void
    {
        $phone = '0222222222';
        $first = $this->student('手足甲', ['parent_phone' => $phone]);
        $this->student('手足乙', ['parent_phone' => $phone]);

        $this->send('綁定 手足甲 ' . $phone);
        $this->assertBoundExactly($first);
        $this->assertStringNotContainsString('手足乙', $this->lastReply());
    }

    public function test_a_deadlock_on_a_sibling_still_answers_for_the_named_child(): void
    {
        $this->student('手足甲');
        $sibling = $this->student('手足乙');
        $original = StudentGuardian::getEventDispatcher();
        StudentGuardian::setEventDispatcher(clone $original);
        try {
            StudentGuardian::creating(static function (StudentGuardian $link) use ($sibling) {
                if ((int) $link->student_id === (int) $sibling->id) {
                    throw new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
                }
            });
            $this->send('綁定 手足甲 ' . self::PHONE); // asserts 200
        } finally {
            StudentGuardian::setEventDispatcher($original);
        }

        $this->assertStringContainsString('手足甲 的帳號已連結至', $this->lastReply());
        $this->assertStringNotContainsString('手足乙', $this->lastReply());
    }

    #[DataProvider('outerQueryFailures')]
    public function test_only_a_deadlock_outside_a_nested_transaction_still_replies(string $state, int $errno): void
    {
        $named = $this->student('手足甲');
        $sibling = $this->student('手足乙');
        $pdo = new \PDOException('Synthetic database error');
        $pdo->errorInfo = [$state, $errno, 'Synthetic database error'];
        $error = new QueryException('mysql', 'select siblings', [], $pdo);
        // The first candidate read runs before the family transaction. Throw the raw QueryException
        // here so the surrounding RefreshDatabase transaction cannot turn it into a DeadlockException.
        $original = Student::getEventDispatcher();
        Student::setEventDispatcher(clone $original);
        $this->withoutExceptionHandling();
        try {
            Student::retrieved(static function (Student $student) use ($sibling, $error) {
                if ($student->is($sibling)) {
                    throw $error;
                }
            });
            try {
                $this->send('綁定 手足甲 ' . self::PHONE);
                $this->assertSame(1213, $errno, 'An unrelated query error must reach the exception handler');
                $this->assertStringContainsString('手足甲 的帳號已連結至', $this->lastReply());
                $this->assertStringNotContainsString('手足乙', $this->lastReply());
            } catch (QueryException $actual) {
                $this->assertNotSame(1213, $errno, 'The named child must still get its reply after a deadlock');
                $this->assertSame($error, $actual);
                Http::assertNothingSent();
            }
        } finally {
            Student::setEventDispatcher($original);
        }
        $this->assertBoundExactly($named);
        $this->assertSame(0, StudentGuardian::where('student_id', $sibling->id)->count());
    }

    public static function outerQueryFailures(): array
    {
        return [
            'InnoDB deadlock' => ['40001', 1213],
            'duplicate key' => ['23000', 1062],
            'lock wait timeout' => ['HY000', 1205],
        ];
    }

    public function test_same_campus_rolls_back_the_whole_extension_if_one_guardian_link_fails(): void
    {
        $first = $this->student('手足甲');
        $second = $this->student('手足乙');
        $third = $this->student('手足丙');
        $original = StudentGuardian::getEventDispatcher();
        StudentGuardian::setEventDispatcher(clone $original);
        try {
            StudentGuardian::creating(static function (StudentGuardian $link) use ($third) {
                if ((int) $link->student_id === (int) $third->id) {
                    throw new \RuntimeException('Synthetic failure');
                }
            });
            $this->send('綁定 手足甲 ' . self::PHONE);
        } finally {
            StudentGuardian::setEventDispatcher($original);
        }

        $this->assertBoundExactly($first);
        $this->assertSame(0, StudentGuardian::whereIn('student_id', [$second->id, $third->id])->count());
        $this->assertStringNotContainsString('手足乙', $this->lastReply());
        $this->send('綁定 手足甲 ' . self::PHONE);
        $this->assertBoundExactly($first, $second, $third);
    }

    public function test_same_campus_never_reactivates_a_pending_or_transferred_link(): void
    {
        $first = $this->student('手足甲');
        $this->bound($first);
        $second = $this->student('手足乙');
        $this->bound($second);
        StudentLineBinding::where('student_id', $second->id)->update(['verified_at' => null]);
        $third = $this->student('手足丙', ['CampusID' => CampusFactory::new()->create()->id]);
        $this->bound($third);
        DB::table('Student')->where('id', $third->id)->update(['CampusID' => $first->CampusID]);

        $this->send('綁定 手足甲 ' . self::PHONE);
        $this->assertStringNotContainsString('手足乙', $this->lastReply());
        $this->assertStringNotContainsString('手足丙', $this->lastReply());
        $this->assertStringContainsString('mode=preview bindings=0', $this->command());
        $this->assertStringContainsString('mode=apply bindings=0', $this->command(['--apply' => true]));
        $this->assertNull(StudentLineBinding::where('student_id', $second->id)->sole()->verified_at);
        $this->assertSame((int) $third->CampusID, (int) StudentLineBinding::where('student_id', $third->id)->sole()->campus_id);
    }

    public function test_a_preview_does_not_promise_an_unwritable_family_link(): void
    {
        $first = $this->student('手足甲');
        $this->bound($first);
        StudentGuardian::where('student_id', $first->id)->update(['student_line_binding_id' => null]);
        $this->student('手足乙');

        $this->assertStringContainsString('mode=preview bindings=0', $this->command());
        $this->assertStringContainsString('mode=apply bindings=0', $this->command(['--apply' => true]));
        $this->assertBoundExactly($first);
    }
}
