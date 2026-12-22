<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * #6387: two accounts work in the private attachment folders, the web server (uploads, downloads) and the scheduler
 * (nightly move of old public attachments, off-site backup). Folders the web server made before the local disk had
 * its own folder mode are 0700, so the scheduler can neither move files into them nor back them up. Only the owner
 * may change a mode, so the web server opens its own folders after it stores an attachment.
 */
final class PrivateAttachmentFolders
{
    /** rwx owner and group; others may only pass through, not list. Same value in config/filesystems.php. */
    public const MODE = 0771;

    /**
     * Make $directory on the scheduler's side. Every folder made here gets its parent's group (the web server's) and the
     * shared mode, or the next upload into that chat or report would be refused. Existing folders are not touched.
     */
    public static function make(Filesystem $disk, string $directory): bool
    {
        $made = [];
        for ($d = $directory; !in_array($d, ['', '.', '/'], true) && !file_exists($disk->path($d)); $d = dirname($d)) {
            array_unshift($made, $disk->path($d));
        }
        if (!$disk->makeDirectory($directory)) {
            return false;
        }
        foreach ($made as $path) {
            clearstatcache();
            $group = @filegroup(dirname($path));
            if (($group !== @filegroup($path) && !@chgrp($path, $group)) || !@chmod($path, self::MODE)) {
                array_map(static fn ($p) => @rmdir($p), array_reverse($made)); // empty: better none than one uploads cannot use

                return false;
            }
        }

        return true;
    }

    /**
     * Also the old public folders of the same prefix: the nightly move deletes each file there after its private copy is
     * verified, and a folder the web server made with 0755 lets the scheduler read but not delete (remove_source).
     */
    public static function openToGroup(string $prefix): void
    {
        foreach (['local', 'public'] as $disk) {
            $root = Storage::disk($disk)->path($prefix);
            // ponytail: folders are at most prefix/<id>/<uuid>; a stat per folder on each upload (hundreds, not thousands).
            foreach ([$root, ...(glob($root . '/*', GLOB_ONLYDIR) ?: []), ...(glob($root . '/*/*', GLOB_ONLYDIR) ?: [])] as $dir) {
                $mode = @fileperms($dir) & 0777;
                // A new folder also loses group write to the usual umask (022), so this is not only for old ones.
                // Only bits are added: a public 0755 folder becomes 0775 and stays readable as before.
                if (!is_link($dir) && ($mode & 0070) !== 0070) {
                    @chmod($dir, $mode | self::MODE); // another owner's folder simply stays as it is
                }
            }
        }
    }
}
