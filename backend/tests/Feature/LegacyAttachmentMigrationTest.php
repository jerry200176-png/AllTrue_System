<?php

namespace Tests\Feature;

use App\Services\BugReportService;
use App\Services\LegacyAttachmentMigration;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
                $local = Storage::fake('local');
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

    public function test_6387_a_directory_is_not_a_verified_copy_even_for_an_empty_attachment(): void
    {
        $public = Storage::fake('public');
        $local = Storage::fake('local');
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
        $local = Storage::fake('local');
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
        $proxy->shouldReceive('allFiles')->andReturnUsing(function (string $dir) use ($public): array {
            if ($dir === 'bug-reports') {
                throw UnableToListContents::atLocation($dir, true, new \RuntimeException('synthetic-unlisted'));
            }

            return $public->allFiles($dir);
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
