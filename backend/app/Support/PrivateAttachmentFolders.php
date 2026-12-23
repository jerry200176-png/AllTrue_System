<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;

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
     * Finalize only a file this request just created. Do not run a chmod on existing
     * uploads, a retried destination or a directory tree. A restrictive umask can
     * leave a verified copy readable by its writer alone.
     */
    public static function finishNewFile(Filesystem $disk, string $path, ?string $destination = null): bool
    {
        if ($destination !== null && !preg_match('~^\.legacy-attachment-migration/v1-[a-f0-9]{32}\.part$~D', $path)) {
            return false;
        }
        $target = $destination ?? $path;
        $location = self::attachmentLocation($disk, $target, $destination !== null);
        if ($location === null || !function_exists('posix_geteuid')) {
            return false;
        }
        [$root, $group] = $location;
        $file = $root . DIRECTORY_SEPARATOR . $path;
        clearstatcache(true);
        $before = @lstat($file);
        if (!$before || realpath($file) !== $file || ($before['mode'] & 0170000) !== 0100000
            || $before['uid'] !== posix_geteuid() || $before['nlink'] !== 1) {
            return false;
        }
        if (($before['gid'] !== $group && !@chgrp($file, $group))
            || (($before['mode'] & 07777) !== 0640 && !@chmod($file, 0640))) {
            return false;
        }
        clearstatcache(true);
        $after = @lstat($file);

        return $after && $after['dev'] === $before['dev'] && $after['ino'] === $before['ino']
            && $after['nlink'] === 1 && $after['gid'] === $group && ($after['mode'] & 07777) === 0640;
    }

    /** Re-check the final location, including on a retry. Never change an existing destination. */
    public static function sharedCopy(Filesystem $disk, string $path): bool
    {
        $location = self::attachmentLocation($disk, $path, true);
        if ($location === null) {
            return false;
        }
        [$root, $group] = $location;
        $file = $root . DIRECTORY_SEPARATOR . $path;
        $stat = @lstat($file);

        return $stat && realpath($file) === $file && ($stat['mode'] & 0170000) === 0100000
            && $stat['nlink'] === 1 && $stat['gid'] === $group && ($stat['mode'] & 0040) === 0040;
    }

    /** @return array{string, int}|null Canonical disk root and shared group. */
    private static function attachmentLocation(Filesystem $disk, string $path, bool $requireTraversal = false): ?array
    {
        $parts = explode('/', $path);
        if (!$disk instanceof FilesystemAdapter || !$disk->getAdapter() instanceof LocalFilesystemAdapter
            || count($parts) < 2 || !in_array($parts[0], self::PREFIXES, true)
            || array_intersect(['', '.', '..'], $parts) || str_contains($path, '\\') || str_contains($path, "\0")) {
            return null;
        }
        clearstatcache(true);
        // A configured disk may use a mount alias. Never resolve away a redirect within the tree.
        $root = realpath($disk->path(''));
        if ($root === false) {
            return null;
        }
        $root = rtrim($root, DIRECTORY_SEPARATOR);
        $dir = dirname($root . DIRECTORY_SEPARATOR . $path);
        $group = realpath($dir) === $dir ? @filegroup($dir) : false;
        // A nested folder must not redirect sharing to a different group.
        $tree = $root . DIRECTORY_SEPARATOR . $parts[0];

        if ($group === false || $group !== @filegroup($root . DIRECTORY_SEPARATOR)) {
            return null;
        }
        while (true) {
            $entry = @lstat($dir);
            if (!$entry || $entry['gid'] !== $group || ($entry['mode'] & 0170000) !== 0040000
                || ($requireTraversal && !($entry['mode'] & 0010))) {
                return null;
            }
            if ($dir === $tree) {
                return [$root, $group];
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                return null;
            }
            $dir = $parent;
        }
    }

    /** Attachment kinds that have both a private folder tree and an old public one. */
    public const PREFIXES = ['bug-reports', 'chat-attachments'];

    /**
     * Only the owner may change a mode, and the owner of the old folders is the web server, so this has to run in a web
     * request. Every attachment upload opens both kinds: old bug-report folders do not wait for the next bug report.
     */
    public static function openAll(): void
    {
        self::openPrefixes(self::PREFIXES);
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
        self::openPrefixes([$prefix]);
    }

    /** @param list<string> $prefixes */
    private static function openPrefixes(array $prefixes): void
    {
        self::openDisk(Storage::disk('local'), $prefixes, self::MODE);
        try {
            self::openDisk(Storage::disk('public'), $prefixes, 0070);
        } catch (\Throwable) {
            // Legacy maintenance is independent of the new private upload. Never log paths or storage errors.
            Log::warning('Legacy attachment folder maintenance unavailable');
        }
    }

    /** @param list<string> $prefixes */
    private static function openDisk(Filesystem $storage, array $prefixes, int $add): void
    {
        foreach ($prefixes as $prefix) {
            $root = rtrim($storage->path($prefix), '/');
            clearstatcache(true);
            $base = is_link($root) ? false : realpath($root);
            $group = @filegroup($storage->path(''));
            if ($base !== false && $group !== false) {
                self::openFolder($base, $group, $add, 2);
            }
        }
    }

    /** Visit prefix, id and uuid only. A link is not a directory, even if its target is in the same tree. */
    private static function openFolder(string $path, int $group, int $add, int $levels): void
    {
        $stat = @lstat($path);
        if ($stat === false || $stat['gid'] !== $group || ($stat['mode'] & 0170000) !== 0040000 || realpath($path) !== $path) {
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
                self::openFolder($path . DIRECTORY_SEPARATOR . $child, $group, $add, $levels - 1);
            }
        }
    }
}
