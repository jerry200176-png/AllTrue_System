<?php

namespace Tests\Feature;

use App\Services\BugReportService;
use App\Services\LegacyAttachmentMigration;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToReadFile;
use Tests\TestCase;

final class LegacyAttachmentMigrationTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    public function test_binary_transfers_preserve_every_distinct_copy_and_retries_converge(): void
    {
        $this->seed = (int) (getenv('ERIS_SEED') ?: 6387);
        $this->limitTo(32)->forAll(Generators::choose(0, 8193), Generators::choose(0, 255))
            ->then(function (int $length, int $octet): void {
                $public = Storage::fake('public');
                $local = Storage::fake('local', ['permissions' => config('filesystems.disks.local.permissions')]);
                $migrate = new LegacyAttachmentMigration($public, $local);
                $bytes = substr(str_repeat(chr($octet)."\0\xff", 2731), 0, $length);
                $other = $bytes === '' ? "\0" : chr($octet ^ 1).substr($bytes, 1);
                $ready = 'bug-reports/10/合成.png';
                $retry = 'chat-attachments/20/同名.png';
                $conflict = 'bug-reports/30/同名.png';
                foreach ([$ready, $retry, $conflict] as $path) {
                    $this->assertTrue($public->put($path, $bytes));
                }
                $this->assertTrue($local->put($retry, $bytes));
                $this->assertTrue($local->put($conflict, $other));

                foreach ([$ready, $retry] as $path) {
                    $this->assertNull($migrate->transfer($path));
                    $this->assertSame($bytes, $local->get($path));
                    $public->assertMissing($path);
                }
                for ($attempt = 1; $attempt <= 2; $attempt++) {
                    $this->assertSame('destination_mismatch', $migrate->transfer($conflict));
                    $this->assertSame($bytes, $public->get($conflict));
                    $this->assertSame($other, $local->get($conflict));
                }
                $this->assertEqualsCanonicalizing([$ready, $retry, $conflict], $local->allFiles());
            });
    }

    public function test_6387_a_redirected_parent_cannot_hide_the_original_or_publish_another_copy(): void
    {
        $public = Storage::fake('public');
        $local = Storage::fake('local');
        $path = 'bug-reports/10/a.png';
        $public->put($path, 'keep');
        $public->makeDirectory('elsewhere');
        $local->makeDirectory('bug-reports');
        $alias = $local->path('bug-reports/10');
        foreach (['bug-reports/10', 'elsewhere'] as $folder) {
            $this->assertTrue(symlink($public->path($folder), $alias));
            try {
                $this->assertNotNull((new LegacyAttachmentMigration($public, $local))->transfer($path));
                $this->assertSame('keep', $public->get($path));
                $this->assertSame([], $public->allFiles('elsewhere'));
            } finally {
                unlink($alias);
            }
        }
    }

    public function test_6387_a_replacement_after_the_last_equal_length_read_is_preserved(): void
    {
        $public = Storage::fake('public');
        $local = Storage::fake('local');
        $path = 'chat-attachments/1/a.jpg';
        $public->put($path, 'old');
        $local->put($path, 'old');
        $proxy = \Mockery::mock($public);
        $reads = 0;
        $proxy->shouldReceive('get')->andReturnUsing(function ($path) use ($public, &$reads) {
            $bytes = $public->get($path);
            if (++$reads === 2) {
                $public->put('incoming', 'new');
                rename($public->path('incoming'), $public->path($path));
            }
            return $bytes;
        });
        $this->assertSame('source_changed', (new LegacyAttachmentMigration($proxy, $local))->transfer($path));
        $this->assertSame('new', $public->get($path));
        $this->assertSame('old', $local->get($path));
    }

    public function test_6387_in_place_edits_after_the_last_equal_length_read_are_preserved(): void
    {
        foreach (['source_changed', 'destination_mismatch'] as $reason) {
            $public = Storage::fake('public');
            $local = Storage::fake('local');
            $path = 'chat-attachments/1/a.jpg';
            $public->put($path, 'old');
            $local->put($path, 'old');
            $changed = $reason === 'source_changed' ? $public : $local;
            $proxy = \Mockery::mock($public);
            $reads = 0;
            $proxy->shouldReceive('get')->andReturnUsing(function ($path) use ($public, $changed, &$reads) {
                $bytes = $public->get($path);
                if (++$reads === 2) {
                    file_put_contents($changed->path($path), 'new');
                }
                return $bytes;
            });
            $this->assertSame($reason, (new LegacyAttachmentMigration($proxy, $local))->transfer($path));
            $this->assertSame($changed === $public ? 'new' : 'old', $public->get($path));
            $this->assertSame($changed === $local ? 'new' : 'old', $local->get($path));
        }
    }

    public function test_6387_the_first_publication_never_masks_an_edit_during_verification(): void
    {
        foreach (['source_changed', 'write_copy'] as $reason) {
            $public = Storage::fake('public');
            $local = Storage::fake('local');
            $path = 'bug-reports/1/item.png';
            $public->put($path, 'old');
            $proxy = \Mockery::mock($public);
            $reads = 0;
            $proxy->shouldReceive('get')->andReturnUsing(function ($path) use ($public, $local, $reason, &$reads) {
                $bytes = $public->get($path);
                if (++$reads === 2) {
                    $edit = $reason === 'source_changed' ? $public->path($path) : $local->path($local->allFiles()[0]);
                    file_put_contents($edit, 'new');
                }
                return $bytes;
            });
            $expected = $reason === 'source_changed' ? 'new' : 'old';
            $this->assertSame($reason, (new LegacyAttachmentMigration($proxy, $local))->transfer($path));
            $this->assertSame([], $local->allFiles());
            $this->assertSame($public, BugReportService::resolveAttachmentDisk($path));
            $this->assertSame($expected, $public->get($path));
            $this->assertNull((new LegacyAttachmentMigration($public, $local))->transfer($path));
            $this->assertSame($expected, $local->get($path));
            $public->assertMissing($path);
        }
    }

    public function test_6387_an_unsearchable_work_directory_is_not_empty(): void
    {
        $public = Storage::fake('public');
        $local = Storage::fake('local');
        $part = '.legacy-attachment-migration/v1-'.str_repeat('b', 32).'.part';
        $local->put($part, 'leftover');
        $dir = dirname($local->path($part));
        $this->assertTrue(chmod($dir, 0400));
        try {
            clearstatcache(true);
            if (!is_executable($dir)) {
                $this->artisan('privacy:prune-logs')->expectsOutput('Legacy attachment failures: remove_temporary=1')->assertFailed();
            }
        } finally {
            chmod($dir, 0700);
        }
        $this->assertSame('leftover', $local->get($part));
        $this->artisan('privacy:prune-logs')->assertSuccessful();
        $local->assertMissing($part);
    }

    public function test_6387_an_unsearchable_public_subdirectory_must_not_report_success(): void
    {
        $public = Storage::fake('public');
        $local = Storage::fake('local');
        $path = 'bug-reports/1/nested/item.png';
        $other = 'chat-attachments/2/a.jpg';
        $sibling = 'bug-reports/2/b.png';
        $public->put($sibling, 'sibling');
        $public->put($path, 'unreadable');
        $public->put($other, 'independent');
        $dir = dirname($public->path($path));
        $this->assertTrue(chmod($dir, 0400));
        try {
            clearstatcache(true);
            if (!is_executable($dir)) {
                $this->artisan('privacy:prune-logs')->expectsOutput('Legacy attachment failures: list=1')->assertFailed();
                $this->assertSame('independent', $local->get($other));
                $this->assertSame('sibling', $local->get($sibling));
            }
        } finally {
            chmod($dir, 0700);
        }
        $this->assertSame('unreadable', $public->get($path));
        $this->artisan('privacy:prune-logs')->assertSuccessful();
        $this->assertSame('unreadable', $local->get($path));
        $public->assertMissing($path);
    }

    public function test_6387_public_can_be_a_subdirectory_of_the_local_disk_but_not_the_reverse(): void
    {
        $local = Storage::fake('local');
        $local->makeDirectory('public/local');
        $public = Storage::build(['driver' => 'local', 'root' => $local->path('public')]);
        $invalid = Storage::build(['driver' => 'local', 'root' => $public->path('local')]);
        $path = 'bug-reports/1/a.png';
        $public->put($path, 'kept');
        $this->assertSame('destination_mismatch', (new LegacyAttachmentMigration($public, $invalid))->transfer($path));
        $this->assertSame([], $invalid->allFiles());
        $this->assertSame('kept', $public->get($path));
        $this->assertNull((new LegacyAttachmentMigration($public, $local))->transfer($path));
        $this->assertSame('kept', $local->get($path));
        $public->assertMissing($path);
    }

    public function test_6387_repeated_cleanup_failure_stays_visible_and_retains_unrelated_files(): void
    {
        $public = Storage::fake('public');
        $local = Storage::fake('local');
        $path = 'bug-reports/99/a.png';
        $public->put($path, 'kept');
        $proxy = \Mockery::mock($local);
        $proxy->shouldReceive('delete')->andReturn(false);
        Storage::set('local', $proxy);
        $this->artisan('privacy:prune-logs')->assertFailed();
        $parts = array_values(array_diff($local->allFiles(), [$path]));
        $this->assertCount(1, $parts);
        $unrelated = dirname($parts[0]).'/unrelated.part';
        $local->put($unrelated, 'not our work');
        $this->artisan('privacy:prune-logs')
            ->expectsOutput('Legacy attachment failures: remove_temporary=1, destination_mismatch=1')
            ->assertFailed();
        // Do not remove the source while the destination is still linked to an uncollected work file.
        $this->assertSame('kept', $public->get($path));
        $this->assertSame('kept', $local->get($parts[0]));
        Storage::set('local', $local);
        $this->artisan('privacy:prune-logs')->assertSuccessful();
        $local->assertMissing($parts);
        $public->assertMissing($path);
        $this->assertSame('not our work', $local->get($unrelated));
        $this->assertSame('kept', $local->get($path));
    }

    public function test_6387_existing_directories_keep_their_permissions(): void
    {
        $public = Storage::fake('public');
        $local = Storage::fake('local', ['permissions' => config('filesystems.disks.local.permissions')]);
        $path = 'bug-reports/10/example.png';
        $public->put($path, 'keep');
        $local->makeDirectory(dirname($path));
        $dir = $local->path(dirname($path));
        $this->assertTrue(chmod($dir, 0750));
        $this->assertNull((new LegacyAttachmentMigration($public, $local))->transfer($path));
        clearstatcache(true, $dir);
        $this->assertSame(0750, fileperms($dir) & 0777);
    }

    public function test_6387_original_and_destination_must_be_different_files(): void
    {
        $public = Storage::fake('public');
        $local = Storage::fake('local');
        $path = 'bug-reports/10/example.png';
        $public->put($path, 'keep');
        $local->makeDirectory(dirname($path));
        $this->assertTrue(link($public->path($path), $local->path($path)));
        $this->assertSame('destination_mismatch', (new LegacyAttachmentMigration($public, $local))->transfer($path));
        $this->assertSame('keep', $public->get($path));
    }

    public function test_6387_retry_removes_its_temporary_file_even_after_the_chat_expires(): void
    {
        $public = Storage::fake('public');
        $local = Storage::fake('local');
        $path = 'chat-attachments/1/example.png';
        $public->put($path, 'keep');
        $proxy = \Mockery::mock($local);
        $proxy->shouldReceive('delete')->andReturn(false);
        Storage::set('local', $proxy);
        $this->artisan('privacy:prune-logs')->assertFailed();
        $this->assertSame('keep', $public->get($path));
        $this->assertSame('keep', $local->get($path));
        $this->assertCount(2, $local->allFiles());

        $thread = DB::table('chat_threads')->insertGetId(['CampusID' => 1, 'created_by' => 1]);
        DB::table('chat_messages')->insert([
            'thread_id' => $thread, 'sender_user_id' => 1, 'sender_name_snapshot' => 'A',
            'body' => 'test', 'created_at' => now()->subDays(40), 'deleted_at' => now()->subDays(31),
            'media_url' => $path, 'media_name' => 'example.png',
        ]);
        $local->put('other/keep.part', 'unrelated');
        Storage::set('local', $local);
        $this->artisan('privacy:prune-logs')->assertSuccessful();
        $this->assertSame(['other/keep.part'], $local->allFiles());
        $this->assertSame([], $public->allFiles());
        $this->assertNull(DB::table('chat_messages')->where('thread_id', $thread)->value('media_url'));
    }

    public function test_6387_a_directory_is_not_a_verified_copy_even_for_an_empty_attachment(): void
    {
        $public = Storage::fake('public');
        $local = Storage::fake('local', ['permissions' => config('filesystems.disks.local.permissions')]);
        $path = 'bug-reports/10/empty.png';
        $public->put($path, '');
        $local->makeDirectory($path);
        $migration = new LegacyAttachmentMigration($public, $local);

        $this->assertSame('destination_mismatch', $migration->transfer($path));
        $this->assertSame('', $public->get($path));
        $this->assertDirectoryExists($local->path($path));
        $this->assertTrue($local->deleteDirectory($path));
        $this->assertNull($migration->transfer($path));
        $this->assertFileExists($local->path($path));
        $this->assertSame('', $local->get($path));
        $public->assertMissing($path);
    }

    public function test_6387_a_reference_to_the_original_cannot_replace_an_independent_copy(): void
    {
        $public = Storage::fake('public');
        $local = Storage::fake('local');
        $path = 'bug-reports/10/existing.png';
        $public->put($path, 'saved');
        $local->makeDirectory(dirname($path));
        $this->assertTrue(symlink($public->path($path), $local->path($path)));
        try {
            $migration = new LegacyAttachmentMigration($public, $local);
            $this->assertSame('destination_mismatch', $migration->transfer($path));
            $this->assertSame('saved', $public->get($path));
        } finally {
            if (is_link($local->path($path))) {
                unlink($local->path($path));
            }
        }
    }

    public function test_6387_identically_short_reads_cannot_verify_a_truncated_copy(): void
    {
        $public = Storage::fake('public');
        $local = Storage::fake('local');
        $path = 'chat-attachments/12/example.png';
        $public->put($path, 'complete');
        $reader = \Mockery::mock($public);
        $reader->shouldReceive('get')->with($path)->andReturn('com');
        $this->assertSame('read_source', (new LegacyAttachmentMigration($reader, $local))->transfer($path));
        $this->assertSame('complete', $public->get($path));
        $local->assertMissing($path);
    }

    public function test_one_uncreatable_directory_preserves_the_source_and_other_work_and_retries_next_run(): void
    {
        $public = Storage::fake('public');
        $local = Storage::fake('local', ['permissions' => config('filesystems.disks.local.permissions')]);
        // Exercise real Flysystem, including when the test runner can write read-only directories.
        $blocked = 'bug-reports/10/example.png';
        $other = 'bug-reports/20/other.png';
        $chat = 'chat-attachments/30/old.png';
        $avatar = 'avatars/800001/avatar.webp';
        $local->put('bug-reports/10', 'not-a-directory');
        $public->put($blocked, 'original');
        $public->put($other, 'other');
        $public->put($chat, 'chat');
        $public->put($avatar, 'orphan');

        $this->artisan('privacy:prune-logs')
            ->expectsOutput('Legacy attachment failures: directory_conflict=1')
            ->assertFailed();

        $this->assertSame('original', $public->get($blocked));
        $this->assertSame('not-a-directory', $local->get('bug-reports/10'));
        $this->assertSame('other', $local->get($other));
        $this->assertSame('chat', $local->get($chat));
        $public->assertMissing([$other, $chat, $avatar]);

        $local->delete('bug-reports/10');
        $this->artisan('privacy:prune-logs')
            ->expectsOutput('Storage privacy cleanup: migrated_attachments=1, orphan_avatars=0.')
            ->assertSuccessful();
        $public->assertMissing($blocked);
        $this->assertSame('original', $local->get($blocked));
        $this->artisan('privacy:prune-logs')->assertSuccessful();
        $this->assertSame('original', file_get_contents($local->path($blocked)));
    }

    public function test_unavailable_prefix_and_bad_reads_do_not_cancel_the_other_work_or_hide_the_failure(): void
    {
        $public = Storage::fake('public');
        $local = Storage::fake('local');
        $blocked = 'bug-reports/10/synthetic.png';
        $denied = 'chat-attachments/20/blocked.png';
        $healthy = 'chat-attachments/30/valid.png';
        foreach ([$blocked, $denied, $healthy] as $path) {
            $public->put($path, 'example-data');
        }

        $proxy = \Mockery::mock($public);
        $proxy->shouldReceive('path')->andReturnUsing(function (string $dir) use ($public): string {
            if ($dir === 'bug-reports') {
                throw UnableToListContents::atLocation($dir, true, new \RuntimeException('synthetic-unlisted'));
            }

            return $public->path($dir);
        });
        $proxy->shouldReceive('get')->andReturnUsing(function (string $path) use ($public, $denied): ?string {
            if ($path === $denied) {
                throw UnableToReadFile::fromLocation($path, 'synthetic-unreadable');
            }

            return $public->get($path);
        });
        Storage::set('public', $proxy);

        $this->artisan('privacy:prune-logs')->assertFailed();

        $public->assertExists([$blocked, $denied]);
        $local->assertMissing([$blocked, $denied]);
        $public->assertMissing($healthy);
        $this->assertSame('example-data', $local->get($healthy));
        Storage::set('public', $public);
        $this->artisan('privacy:prune-logs')->assertSuccessful();
        $public->assertMissing([$blocked, $denied]);
        $local->assertExists([$blocked, $denied]);
    }

    public function test_a_partial_write_never_masks_the_working_attachment_and_can_be_retried(): void
    {
        $public = Storage::fake('public');
        $local = Storage::fake('local');
        $failed = 'bug-reports/10/example.png';
        $public->put($failed, 'intact');
        $proxy = \Mockery::mock($local);
        $proxy->shouldReceive('put')->andReturnUsing(function (string $path) use ($local): bool {
            $local->put($path, 'truncated');

            return false;
        });
        Storage::set('local', $proxy);

        $this->artisan('privacy:prune-logs')->assertFailed();

        $this->assertSame([], $local->allFiles('bug-reports'));
        $this->assertSame('intact', $public->get($failed));
        $this->assertSame($public, BugReportService::resolveAttachmentDisk($failed));
        Storage::set('local', $local);
        $this->artisan('privacy:prune-logs')->assertSuccessful();
        $this->assertSame('intact', $local->get($failed));
        $public->assertMissing($failed);
    }

    public function test_a_different_destination_that_arrives_during_copy_is_never_replaced(): void
    {
        $public = Storage::fake('public');
        $local = Storage::fake('local');
        $target = 'bug-reports/15/example.png';
        $public->put($target, 'first');
        $proxy = \Mockery::mock($local);
        $proxy->shouldReceive('put')->andReturnUsing(function (string $path, string $bytes) use ($local, $target): bool {
            $local->put($target, 'already-there');

            return $local->put($path, $bytes);
        });
        Storage::set('local', $proxy);

        $this->artisan('privacy:prune-logs')->assertFailed();

        $this->assertSame('first', $public->get($target));
        $this->assertSame('already-there', $local->get($target));
        $this->assertSame([$target], $local->allFiles('bug-reports'));
    }

    public function test_a_changed_source_is_kept_even_after_copy_verification(): void
    {
        $public = Storage::fake('public');
        $local = Storage::fake('local');
        $target = 'chat-attachments/30/example.png';
        $public->put($target, 'old');
        $proxy = \Mockery::mock($public);
        $changed = false;
        $proxy->shouldReceive('get')->andReturnUsing(function (string $path) use ($public, &$changed): ?string {
            $bytes = $public->get($path);
            if (!$changed) {
                $public->put($path, 'current');
                $changed = true;
            }

            return $bytes;
        });
        Storage::set('public', $proxy);

        $this->artisan('privacy:prune-logs')->assertFailed();

        $this->assertSame('current', $public->get($target));
        $local->assertMissing($target);
    }

    public function test_failed_source_removal_retries_without_overwriting_the_verified_target(): void
    {
        $public = Storage::fake('public');
        $local = Storage::fake('local');
        $target = 'chat-attachments/32/example.png';
        $public->put($target, 'keep');
        $proxy = \Mockery::mock($public);
        $proxy->shouldReceive('delete')->with($target)->andThrow(UnableToDeleteFile::atLocation($target));
        Storage::set('public', $proxy);

        $this->artisan('privacy:prune-logs')->assertFailed();

        $this->assertSame('keep', $public->get($target));
        $this->assertSame('keep', $local->get($target));
        $writes = \Mockery::mock($local);
        $writes->shouldNotReceive('put');
        Storage::set('local', $writes);
        Storage::set('public', $public);
        $this->artisan('privacy:prune-logs')->assertSuccessful();
        $public->assertMissing($target);
        $this->assertSame('keep', file_get_contents($local->path($target)));
    }
}
