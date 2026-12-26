<?php

namespace Tests\Feature;

use App\Support\PrivateAttachmentFolders;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** #6387: a folder made by the web server must stay usable for the scheduler (same group), never listable for others. */
class PrivateAttachmentFoldersTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/private-folders-' . uniqid();
        Storage::set('local', Storage::build(['root' => $this->root] + config('filesystems.disks.local')));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_new_folders_are_passable_at_once_and_shared_after_the_upload(): void
    {
        UploadedFile::fake()->create('a.txt', 1)->storeAs('bug-reports/10/x', 'a.txt', 'local');
        $this->assertSame(1, fileperms($this->root . '/bug-reports/10') & 1, 'a folder made by the scheduler must let the web server through');
        PrivateAttachmentFolders::openToGroup('bug-reports');
        foreach (['bug-reports', 'bug-reports/10', 'bug-reports/10/x'] as $dir) {
            $this->assertSame('0771', $this->mode($dir), $dir);
        }
    }

    public function test_old_closed_folders_are_opened_and_other_modes_are_left_alone(): void
    {
        foreach (['bug-reports' => 0700, 'bug-reports/7' => 0700, 'bug-reports/7/u' => 0700, 'bug-reports/8' => 0770, 'other' => 0700] as $dir => $mode) {
            mkdir("{$this->root}/{$dir}", 0777, true);
            chmod("{$this->root}/{$dir}", 0777);
        }
        foreach (['bug-reports/7/u' => 0700, 'bug-reports/7' => 0700, 'bug-reports/8' => 0770, 'bug-reports' => 0700, 'other' => 0700] as $dir => $mode) {
            chmod("{$this->root}/{$dir}", $mode);
        }
        PrivateAttachmentFolders::openToGroup('bug-reports');
        $this->assertSame(['0771', '0771', '0771', '0770', '0700'],
            array_map(fn ($d) => $this->mode($d), ['bug-reports', 'bug-reports/7', 'bug-reports/7/u', 'bug-reports/8', 'other']));
        PrivateAttachmentFolders::openToGroup('chat-attachments'); // nothing there yet: no error
    }

    public function test_old_public_folders_gain_only_the_group_bits_and_links_are_never_followed(): void
    {
        $publicRoot = $this->root . '-public';
        $outside = $this->root . '-outside';
        Storage::set('public', Storage::build(['root' => $publicRoot] + config('filesystems.disks.public')));
        // Deepest first: once a folder is read-only for its owner, nothing can be made inside it.
        foreach (['bug-reports/7/u' => 0750, 'bug-reports/7' => 0555, 'bug-reports' => 0755, 'chat-attachments' => 02755, 'avatars' => 0755] as $dir => $mode) {
            is_dir("{$publicRoot}/{$dir}") || mkdir("{$publicRoot}/{$dir}", 0755, true);
            chmod("{$publicRoot}/{$dir}", $mode);
        }
        mkdir("{$outside}/inner", 0755, true);
        mkdir("{$publicRoot}/avatars/kept", 0755);
        mkdir("{$this->root}/exports", 0700, true); // another private folder of the same disk
        symlink($outside, "{$publicRoot}/bug-reports/linked");
        symlink("{$publicRoot}/avatars", "{$publicRoot}/chat-attachments/same-disk"); // a link that stays inside the disk

        PrivateAttachmentFolders::openAll(); // one upload of either kind opens both kinds

        clearstatcache();
        $mode = fn ($path) => sprintf('%04o', fileperms($path) & 07777);
        $this->assertSame(
            ['0775', '0575', '0770', '2775', '0755'],
            array_map(fn ($d) => $mode("{$publicRoot}/{$d}"), ['bug-reports', 'bug-reports/7', 'bug-reports/7/u', 'chat-attachments', 'avatars']),
            'group bits only: no bit for others is added, setgid and the owner bits stay'
        );
        $this->assertSame(['0755', '0755'], [$mode($outside), $mode("{$outside}/inner")], 'a link out of the disk is not followed');
        $this->assertSame(['0755', '0700'], [$mode("{$publicRoot}/avatars/kept"), $mode("{$this->root}/exports")],
            'other folders of the same disks stay as they were, also when a link inside the tree points at them');
        chmod("{$publicRoot}/bug-reports/7", 0755); // owner write back, so the cleanup can empty it
        File::deleteDirectory($publicRoot);
        File::deleteDirectory($outside);
    }

    public function test_a_link_inside_the_same_tree_does_not_extend_the_two_level_limit(): void
    {
        $root = "{$this->root}/bug-reports";
        mkdir("{$root}/7/u/unrelated", 0700, true);
        symlink("{$root}/7/u", "{$root}/alias");
        chmod("{$root}/7/u/unrelated", 0700);

        PrivateAttachmentFolders::openToGroup('bug-reports');

        $this->assertSame('0771', $this->mode('bug-reports/7/u'));
        $this->assertSame('0700', $this->mode('bug-reports/7/u/unrelated'));
    }

    public function test_a_different_group_cannot_inherit_folder_access_from_a_later_upload(): void
    {
        $path = $this->root . '/bug-reports/22';
        mkdir($path, 0700, true);
        $groups = array_values(array_diff(posix_getgroups(), [posix_getegid()]));
        if ($groups) {
            $this->assertTrue(chgrp($path, $groups[0]));
        }
        PrivateAttachmentFolders::openAll();
        $this->assertSame($groups ? '0700' : '0771', $this->mode('bug-reports/22'));
    }

    public function test_only_attachment_prefixes_can_be_opened(): void
    {
        mkdir("{$this->root}/exports", 0700, true);

        PrivateAttachmentFolders::openToGroup('exports');

        $this->assertSame('0700', $this->mode('exports'));
    }

    public function test_a_folder_the_scheduler_made_is_shared_with_the_group_of_its_parent(): void
    {
        $groups = array_values(array_diff(posix_getgroups(), [posix_getegid()]));
        if ($groups !== []) {
            chgrp($this->root, $groups[0]);
        }
        $this->assertTrue(PrivateAttachmentFolders::make(Storage::disk('local'), 'chat-attachments/5'));
        $this->assertSame(['0771', '0771'], [$this->mode('chat-attachments'), $this->mode('chat-attachments/5')]);
        clearstatcache();
        $this->assertSame(filegroup($this->root), filegroup($this->root . '/chat-attachments/5'));
    }

    public function test_the_nightly_move_leaves_folders_the_web_server_can_write(): void
    {
        $public = Storage::build(['driver' => 'local', 'root' => $this->root . '-public']);
        $public->put('chat-attachments/5/a.txt', 'x');
        $result = (new \App\Services\LegacyAttachmentMigration($public, Storage::disk('local')))->transfer('chat-attachments/5/a.txt');
        File::deleteDirectory($this->root . '-public');
        $this->assertNull($result);
        $this->assertSame(['0771', '0771'], [$this->mode('chat-attachments'), $this->mode('chat-attachments/5')]);
    }

    public function test_migration_with_a_restrictive_umask_keeps_both_accounts_able_to_read(): void
    {
        $public = Storage::build(['driver' => 'local', 'root' => $this->root . '-public']);
        $path = 'chat-attachments/5/a.txt';
        $public->put($path, 'synthetic');
        $old = umask(0077);
        try {
            $local = Storage::disk('local');
            $this->assertNull((new \App\Services\LegacyAttachmentMigration($public, $local))->transfer($path));
            $this->assertSame('0640', $this->mode($path));
            $this->assertSame('synthetic', $local->get($path));
            $this->assertSame(filegroup($this->root), filegroup($local->path($path)));
        } finally {
            umask($old);
            File::deleteDirectory($this->root . '-public');
        }
    }

    public function test_retry_never_opens_an_existing_unreadable_copy_or_removes_its_source(): void
    {
        $public = Storage::build(['driver' => 'local', 'root' => $this->root . '-public']);
        $path = 'bug-reports/9/a.txt';
        $public->put($path, 'synthetic');
        try {
            $local = Storage::disk('local');
            $local->put($path, 'synthetic');
            chmod($local->path($path), 0600);
            $this->assertSame('destination_mismatch', (new \App\Services\LegacyAttachmentMigration($public, $local))->transfer($path));
            $this->assertSame('0600', $this->mode($path));
            $this->assertSame('synthetic', $public->get($path));
        } finally {
            File::deleteDirectory($this->root . '-public');
        }
    }

    public function test_unsearchable_parent_stops_removal_even_if_the_copy_matches(): void
    {
        $public = Storage::build(['driver' => 'local', 'root' => $this->root . '-public']);
        $path = 'bug-reports/9/job/a.txt';
        $public->put($path, 'synthetic');
        try {
            $local = Storage::disk('local');
            $local->put($path, 'synthetic');
            chmod($local->path($path), 0640);
            chmod($local->path('bug-reports/9'), 0700);
            $this->assertSame('destination_mismatch', (new \App\Services\LegacyAttachmentMigration($public, $local))->transfer($path));
            $this->assertSame('0700', $this->mode('bug-reports/9'));
            $this->assertTrue($local->delete($path));
            $this->assertSame('write_copy', (new \App\Services\LegacyAttachmentMigration($public, $local))->transfer($path));
            $this->assertFalse($local->exists($path));
            $this->assertSame('synthetic', $public->get($path));
        } finally {
            File::deleteDirectory($this->root . '-public');
        }
    }

    public function test_rejected_paths_and_linked_files_are_never_opened(): void
    {
        $local = Storage::disk('local');
        $local->put('private/dummy', 'synthetic');
        $local->makeDirectory('bug-reports/1');
        chmod($local->path('private/dummy'), 0600);
        $this->assertTrue(symlink($local->path('private/dummy'), $local->path('bug-reports/1/link')));
        $this->assertTrue(link($local->path('private/dummy'), $local->path('bug-reports/1/alias')));
        foreach (['bug-reports/1/link', 'bug-reports/1/alias', 'private/dummy', 'bug-reports/../private/dummy'] as $key) {
            $this->assertFalse(PrivateAttachmentFolders::finishNewFile($local, $key));
            $this->assertSame('0600', $this->mode('private/dummy'));
        }
    }

    public function test_trusted_disk_alias_works_for_upload_and_migration_without_allowing_redirects_below_it(): void
    {
        $alias = $this->root . '-alias';
        $public = Storage::build(['driver' => 'local', 'root' => $this->root . '-public']);
        $this->assertTrue(symlink($this->root, $alias));
        try {
            foreach (['', '/sub'] as $suffix) {
                $local = Storage::build(['root' => $alias . $suffix] + config('filesystems.disks.local'));
                $path = 'chat-attachments/1/a.txt';
                $this->assertTrue($local->put($path, 'synthetic'));
                chmod($local->path('chat-attachments'), 0770);
                chmod($local->path('chat-attachments/1'), 0770);
                chmod($local->path($path), 0600);
                $this->assertTrue(PrivateAttachmentFolders::finishNewFile($local, $path));
                $this->assertTrue(PrivateAttachmentFolders::sharedCopy($local, $path));
                $this->assertTrue(symlink($local->path('chat-attachments/1'), $local->path('chat-attachments/2')));
                $this->assertFalse(PrivateAttachmentFolders::sharedCopy($local, 'chat-attachments/2/a.txt'));
                chmod($local->path($path), 0600);
                $this->assertFalse(PrivateAttachmentFolders::finishNewFile($local, 'chat-attachments/2/a.txt'));
                clearstatcache();
                $this->assertSame(0600, fileperms($local->path($path)) & 0777);
                $legacy = 'bug-reports/3/b.txt';
                $this->assertTrue($public->put($legacy, 'synthetic'));
                $this->assertNull((new \App\Services\LegacyAttachmentMigration($public, $local))->transfer($legacy));
                $this->assertTrue(PrivateAttachmentFolders::sharedCopy($local, $legacy));
                $this->assertSame('synthetic', $local->get($legacy));
            }
        } finally {
            unlink($alias);
            File::deleteDirectory($this->root . '-public');
        }
    }

    public function test_legacy_disk_setup_failure_does_not_interrupt_either_private_tree(): void
    {
        $local = Storage::disk('local');
        foreach (PrivateAttachmentFolders::PREFIXES as $prefix) {
            $this->assertTrue($local->put("$prefix/4/a.txt", 'synthetic'));
            chmod($local->path("$prefix/4"), 0700);
        }
        Storage::forgetDisk('public');
        config(['filesystems.disks.public.driver' => 'unavailable-synthetic']);
        Log::spy();
        PrivateAttachmentFolders::openAll();
        foreach (PrivateAttachmentFolders::PREFIXES as $prefix) {
            $this->assertSame('0771', $this->mode("$prefix/4"));
            $this->assertSame('synthetic', $local->get("$prefix/4/a.txt"));
        }
        Log::shouldHaveReceived('warning')->once()->with('Legacy attachment folder maintenance unavailable');
    }

    private function mode(string $dir): string
    {
        clearstatcache();

        return sprintf('%04o', fileperms("{$this->root}/{$dir}") & 0777);
    }
}
