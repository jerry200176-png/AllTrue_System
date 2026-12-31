<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** #889 資料保存期限 (Founder 2026-11-17): each log keeps only its window; deleted chat keeps its placeholder. CI only. */
final class PruneSystemLogsTest extends TestCase
{
    use RefreshDatabase;

    public function test_removes_only_logs_past_their_window(): void
    {
        Carbon::setTestNow('2026-11-17 03:05:00');
        Storage::fake('public');
        $old = fn (int $days) => now()->subDays($days);

        foreach ([400, 300] as $days) {
            DB::table('user_login_activities')->insert(['user_id' => 1, 'created_at' => $old($days), 'updated_at' => $old($days)]);
        }
        foreach ([181, 180] as $days) {
            DB::table('assistant_sentences')->insert(['campus_id' => 1, 'role' => 'director', 'intent' => 'leave', 'date_kind' => 'week',
                'has_time' => false, 'has_teacher' => false, 'has_subject' => false, 'created_on' => $old($days)->toDateString()]);
        }
        foreach ([31, 29] as $days) {
            DB::table('password_reset_requests')->insert(['account_input' => 'x', 'created_at' => $old($days), 'updated_at' => $old($days)]);
        }
        foreach ([91, 89] as $days) {
            DB::table('parent_binding_attempts')->insert(['correlation_id' => (string) Str::uuid(), 'channel' => 'line', 'method' => 'code',
                'outcome' => 'failed', 'occurred_at' => $old($days)]);
        }
        foreach ([91, 89] as $days) { // an unbound sender's message and the empty row of an unsent message
            foreach ([['body' => 'x', 'student_ids' => '[]'], ['erased_at' => $old($days)]] as $i => $row) {
                DB::table('line_parent_messages')->insert($row + ['campus_id' => 1, 'message_id' => "{$days}-{$i}", 'sent_at' => $old($days)]);
            }
        }
        $thread = DB::table('chat_threads')->insertGetId(['CampusID' => 1, 'created_by' => 1]);
        Storage::disk('public')->put('chat-attachments/1/a.jpg', 'x');
        $message = fn (array $row) => DB::table('chat_messages')->insertGetId(array_merge(
            ['thread_id' => $thread, 'sender_user_id' => 1, 'sender_name_snapshot' => 'A', 'body' => 'hello', 'created_at' => $old(60)], $row));
        $gone = $message(['deleted_at' => $old(31), 'media_url' => 'chat-attachments/1/a.jpg', 'media_name' => 'a.jpg']);
        $recent = $message(['deleted_at' => $old(10)]);
        $live = $message([]);

        $this->artisan('privacy:prune-logs')->expectsOutput('Pruned 7 rows (login=1, assistant=1, reset=1, binding=1, line=2, binding_requests=0, chat=1).')->assertSuccessful();

        $this->assertSame(1, DB::table('user_login_activities')->count());
        $this->assertSame([now()->subDays(180)->toDateString()], DB::table('assistant_sentences')->pluck('created_on')->all());
        $this->assertSame(1, DB::table('password_reset_requests')->count());
        $this->assertSame(1, DB::table('parent_binding_attempts')->count());
        $this->assertSame(['89-0', '89-1'], DB::table('line_parent_messages')->orderBy('message_id')->pluck('message_id')->all());
        $this->assertSame(['', null, null], array_values((array) DB::table('chat_messages')->where('id', $gone)->first(['body', 'media_url', 'media_name'])));
        Storage::disk('public')->assertMissing('chat-attachments/1/a.jpg');
        $this->assertSame(['hello', 'hello'], DB::table('chat_messages')->whereIn('id', [$recent, $live])->orderBy('id')->pluck('body')->all());
        $this->assertSame(3, DB::table('chat_messages')->count(), 'the 已刪除 placeholder row stays');

        // Second run: nothing left to do.
        $this->artisan('privacy:prune-logs')->expectsOutput('Pruned 0 rows (login=0, assistant=0, reset=0, binding=0, line=0, binding_requests=0, chat=0).')->assertSuccessful();
        Carbon::setTestNow();
    }

    public function test_the_other_logs_are_pruned_before_the_assistant_table_is_migrated(): void
    {
        DB::table('user_login_activities')->insert(['user_id' => 1, 'created_at' => now()->subDays(400), 'updated_at' => now()->subDays(400)]);
        DB::table('password_reset_requests')->insert(['account_input' => 'x', 'created_at' => now()->subDays(31), 'updated_at' => now()->subDays(31)]);
        Storage::fake('public');
        $schema = \Mockery::mock(Schema::getFacadeRoot())->makePartial();
        $schema->shouldReceive('hasTable')->with('assistant_sentences')->andReturnFalse();
        Schema::swap($schema);

        $this->artisan('privacy:prune-logs')->expectsOutput('Pruned 2 rows (login=1, assistant=0, reset=1, binding=0, line=0, binding_requests=0, chat=0).')->assertSuccessful();
    }

    public function test_the_other_logs_are_pruned_before_the_line_message_table_is_migrated(): void
    {
        DB::table('user_login_activities')->insert(['user_id' => 1, 'created_at' => now()->subDays(400), 'updated_at' => now()->subDays(400)]);
        Storage::fake('public');
        $schema = \Mockery::mock(Schema::getFacadeRoot())->makePartial();
        $schema->shouldReceive('hasTable')->with('line_parent_messages')->andReturnFalse();
        Schema::swap($schema);

        $this->artisan('privacy:prune-logs')->expectsOutput('Pruned 1 rows (login=1, assistant=0, reset=0, binding=0, line=0, binding_requests=0, chat=0).')->assertSuccessful();
    }

    public function test_an_attachment_that_cannot_be_deleted_keeps_its_row_for_the_next_run(): void
    {
        $emptyDisk = \Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class);
        $emptyDisk->shouldReceive('delete')->andReturnTrue();
        $emptyDisk->shouldReceive('exists')->andReturnFalse();
        $stuckDisk = \Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class);
        $stuckDisk->shouldReceive('delete')->andReturnFalse();
        $stuckDisk->shouldReceive('exists')->andReturnTrue();
        $stuckDisk->shouldReceive('allFiles')->andReturn([]);
        $stuckDisk->shouldReceive('directories')->andReturn([]);
        Storage::shouldReceive('disk')->with('local')->andReturn($emptyDisk);
        Storage::shouldReceive('disk')->with('public')->andReturn($stuckDisk);
        $thread = DB::table('chat_threads')->insertGetId(['CampusID' => 1, 'created_by' => 1]);
        $id = DB::table('chat_messages')->insertGetId(['thread_id' => $thread, 'sender_user_id' => 1, 'sender_name_snapshot' => 'A',
            'body' => 'a.jpg', 'created_at' => now()->subDays(60), 'deleted_at' => now()->subDays(31), 'media_url' => 'chat-attachments/1/a.jpg']);

        $this->artisan('privacy:prune-logs')->expectsOutput('Pruned 0 rows (login=0, assistant=0, reset=0, binding=0, line=0, binding_requests=0, chat=0).')->assertFailed();

        $this->assertSame(['a.jpg', 'chat-attachments/1/a.jpg'], array_values((array) DB::table('chat_messages')->where('id', $id)->first(['body', 'media_url'])));
    }
}
