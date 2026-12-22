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

    /** Attachment kinds that have both a private folder tree and an old public one. */
    public const PREFIXES = ['bug-reports', 'chat-attachments'];

    /**
     * Only the owner may change a mode, and the owner of the old folders is the web server, so this has to run in a web
     * request. Every attachment upload opens both kinds: old bug-report folders do not wait for the next bug report.
     */
    public static function openAll(): void
    {
        foreach (self::PREFIXES as $prefix) {
            self::openToGroup($prefix);
        }
    }

    /**
     * Also the old public folders of the same prefix: the nightly move deletes each file there after its private copy is
     * verified, and a folder the web server made with 0755 lets the scheduler read but not delete (remove_source).
     * A public folder only gains the group bits; every other bit stays as it was.
     */
    public static function openToGroup(string $prefix): void
    {
        if (!in_array($prefix, self::PREFIXES, true)) {
            return;
        }
        foreach (['local' => self::MODE, 'public' => 0070] as $disk => $add) {
            $root = rtrim(Storage::disk($disk)->path($prefix), '/');
            $base = is_link($root) ? false : realpath($root);
            if ($base !== false) {
                self::openFolder($base, $add, 2);
            }
        }
    }

    /** Visit prefix, id and uuid only. A link is not a directory, even if its target is in the same tree. */
    private static function openFolder(string $path, int $add, int $levels): void
    {
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0040000 || realpath($path) !== $path) {
            return;
        }
        $mode = $stat['mode'] & 07777;
        // Umask may remove group write even for a new folder. Another owner's folder simply stays as it is.
        if (($mode & 0070) !== 0070) {
            @chmod($path, $mode | $add);
        }
        if ($levels === 0) {
            return;
        }
        foreach (@scandir($path, SCANDIR_SORT_NONE) ?: [] as $child) {
            if (!str_starts_with($child, '.')) {
                self::openFolder($path . DIRECTORY_SEPARATOR . $child, $add, $levels - 1);
            }
        }
    }
}
