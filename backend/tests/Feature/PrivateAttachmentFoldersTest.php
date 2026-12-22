<?php

namespace Tests\Feature;

use App\Support\PrivateAttachmentFolders;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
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

    public function test_old_public_folders_are_opened_so_the_nightly_move_can_delete_the_source(): void
    {
        $publicRoot = $this->root . '-public';
        Storage::set('public', Storage::build(['root' => $publicRoot] + config('filesystems.disks.public')));
        foreach (['bug-reports', 'bug-reports/7', 'bug-reports/7/u', 'avatars'] as $dir) {
            mkdir("{$publicRoot}/{$dir}", 0755, true);
            chmod("{$publicRoot}/{$dir}", 0755);
        }
        chmod("{$publicRoot}/bug-reports/7", 0555);
        PrivateAttachmentFolders::openToGroup('bug-reports');
        $mode = fn ($d) => sprintf('%04o', fileperms("{$publicRoot}/{$d}") & 0777);
        clearstatcache();
        $this->assertSame(['0775', '0775', '0775', '0755'], array_map($mode, ['bug-reports', 'bug-reports/7', 'bug-reports/7/u', 'avatars']));
        File::deleteDirectory($publicRoot);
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

    public function test_a_chat_upload_that_was_not_stored_saves_no_message(): void
    {
        $file = \Mockery::mock(UploadedFile::fake()->create('a.txt', 1))->makePartial();
        $file->shouldReceive('storeAs')->andReturn(false);
        $this->expectExceptionMessage('檔案沒有存成功');
        \App\Services\ChatService::uploadAttachment(1, 0, $file);
    }

    private function mode(string $dir): string
    {
        clearstatcache();

        return sprintf('%04o', fileperms("{$this->root}/{$dir}") & 0777);
    }
}
