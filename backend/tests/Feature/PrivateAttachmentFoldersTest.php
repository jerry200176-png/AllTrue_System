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

    private function mode(string $dir): string
    {
        clearstatcache();

        return sprintf('%04o', fileperms("{$this->root}/{$dir}") & 0777);
    }
}
