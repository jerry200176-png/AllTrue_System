<?php

namespace App\Services;

use App\Support\PrivateAttachmentFolders;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use League\Flysystem\FilesystemException;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToCreateDirectory;

/** Move one legacy attachment between the two local disks. Never publish a partial copy. */
final class LegacyAttachmentMigration
{
    public const FAILURES = [
        'list', 'read_source', 'create_directory', 'directory_conflict', 'directory_unwritable', 'storage',
        'write_copy', 'source_changed', 'publish_copy', 'remove_temporary', 'destination_mismatch', 'remove_source',
    ];

    // Private work directory outside public uploads, chat/bug downloads and upload backups.
    private const STAGING = '.legacy-attachment-migration';

    private readonly bool $localDisks;

    public function __construct(
        private readonly Filesystem $public,
        private readonly Filesystem $local,
    ) {
        // Never interpret object-store keys or read-only adapters as host filesystem paths.
        $this->localDisks = $public instanceof FilesystemAdapter && $public->getAdapter() instanceof LocalFilesystemAdapter
            && $local instanceof FilesystemAdapter && $local->getAdapter() instanceof LocalFilesystemAdapter;
    }

    /** A null result means verified. Failures are fixed, path-free categories for the daily summary. */
    public function transfer(string $path): ?string
    {
        try {
            $source = $this->identity($this->public, $path);
            $bytes = $this->readFile($this->public, $path);
            if ($source === null || $bytes === null) {
                return 'read_source';
            }
            $digest = hash('sha256', $bytes);
            if (!$this->safeLocation($this->local, $path)) {
                return 'destination_mismatch';
            }
            $existing = $this->local->exists($path);
            if (!$existing) {
                $failure = $this->publish($path, $bytes, $digest, $source);
                if ($failure !== null) {
                    return $failure;
                }
            }
            // A previous run may already have published the file but failed to remove the source.
            $copy = $this->identity($this->local, $path);
            if ($copy === null || $copy === $source || !$this->matches($this->local, $path, $digest)) {
                return 'destination_mismatch';
            }
            // A fresh publication already performed the application-level reread before linking.
            if ($existing && !$this->matches($this->public, $path, $digest)) {
                return 'source_changed';
            }
            // A same-length in-place edit leaves device, inode and size untouched.
            if (!$this->unchanged($this->local, $path, $copy, $digest)) {
                return 'destination_mismatch';
            }
            if (!$this->unchanged($this->public, $path, $source, $digest)) {
                return 'source_changed';
            }
            if (!PrivateAttachmentFolders::sharedCopy($this->local, $path)) {
                return 'destination_mismatch';
            }
            if (!$this->deleteAndConfirm($this->public, $path)) {
                return 'remove_source';
            }

            return null;
        } catch (UnableToCreateDirectory) {
            return $this->directoryFailure($path);
        } catch (FilesystemException) {
            return 'storage';
        }
    }

    /**
     * Only the configured roots may resolve through a mount alias. Entries can change between checks.
     *
     * @phpstan-impure
     */
    private function safeLocation(Filesystem $disk, string $path): bool
    {
        if (!$this->localDisks) {
            return false;
        }
        clearstatcache(true);
        $root = realpath($disk->path(''));
        if ($root === false || str_contains($path, '\\')) {
            return false;
        }
        $target = $root;
        foreach (explode('/', $path) as $segment) {
            if (in_array($segment, ['', '.', '..'], true)) {
                return false;
            }
            $target .= DIRECTORY_SEPARATOR.$segment;
            if (is_link($target)) {
                return false;
            }
        }
        if ($disk === $this->public) {
            return true;
        }
        $public = realpath($this->public->path(''));

        return $public !== false && $target !== $public && !str_starts_with($target, $public.DIRECTORY_SEPARATOR);
    }

    /** @return array{int,int,int}|null Local device, inode and length of a regular file. */
    private function identity(Filesystem $disk, string $path): ?array
    {
        if (!$this->safeLocation($disk, $path)) {
            return null;
        }
        $stat = @lstat($disk->path($path));
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            return null;
        }

        return [$stat['dev'], $stat['ino'], $stat['size']];
    }

    /** @param array{int,int,int} $original */
    private function unchanged(Filesystem $disk, string $path, array $original, string $digest): bool
    {
        return $original === $this->identity($disk, $path)
            && @hash_file('sha256', $disk->path($path)) === $digest;
    }

    private function readFile(Filesystem $disk, string $path): ?string
    {
        $before = $this->identity($disk, $path);
        if ($before === null) {
            return null;
        }
        $bytes = $disk->get($path);

        return $bytes !== null && strlen($bytes) === $before[2] && $before === $this->identity($disk, $path)
            ? $bytes : null;
    }

    /**
     * Flysystem can silently omit files in a directory that allows listing but not searching.
     * Only a verifiably absent or empty directory means there is no work.
     *
     * @return list<string>|null
     */
    private function entries(Filesystem $disk, string $directory): ?array
    {
        if (!$this->safeLocation($disk, $directory)) {
            return null;
        }
        $native = $disk->path($directory);
        if (!file_exists($native)) {
            return is_executable(dirname($native)) ? [] : null;
        }
        if (!is_dir($native) || !is_executable($native)) {
            return null;
        }
        $names = @scandir($native, SCANDIR_SORT_NONE);

        return $names === false ? null : array_values(array_diff($names, ['.', '..']));
    }

    /** @return \Generator<int,string|null> A null entry reports only the affected directory. */
    public function sources(string $prefix): \Generator
    {
        $pending = [$prefix];
        while ($pending !== []) {
            $directory = array_pop($pending);
            $names = $this->entries($this->public, $directory);
            if ($names === null) {
                yield null;
                continue;
            }
            foreach ($names as $name) {
                $path = $directory.'/'.$name;
                if (is_dir($this->public->path($path))) {
                    $pending[] = $path;
                } else {
                    yield $path;
                }
            }
        }
    }

    /** Reap only our own work files, including a failed unlink or a previous interrupted run. */
    public function retryCleanup(): int
    {
        $failed = 0;
        try {
            $entries = $this->entries($this->local, self::STAGING);
            if ($entries === null) {
                return 1;
            }
            foreach ($entries as $name) {
                if (!preg_match('/\Av1-[a-f0-9]{32}\.part\z/', $name)) {
                    continue;
                }
                if (!$this->removeTemporary(self::STAGING.'/'.$name)) {
                    ++$failed;
                }
            }
        } catch (FilesystemException) {
            ++$failed;
        }

        return $failed;
    }

    private function removeTemporary(string $part): bool
    {
        try {
            if (!$this->safeLocation($this->local, $part)) {
                return false;
            }
            $native = $this->local->path($part);
            if (!file_exists($native)) {
                // A failed put may not have created the work directory at all.
                $parent = dirname($native);
                return is_executable($parent) || (!file_exists($parent) && is_executable(dirname($parent)));
            }
            return $this->identity($this->local, $part) !== null && $this->deleteAndConfirm($this->local, $part);
        } catch (FilesystemException) {
            return false;
        }
    }

    private function deleteAndConfirm(Filesystem $disk, string $path): bool
    {
        if (!$disk->delete($path)) {
            return false;
        }
        clearstatcache(true);
        $native = $disk->path($path);

        return is_executable(dirname($native)) && !is_link($native) && !file_exists($native);
    }

    private function matches(Filesystem $disk, string $path, string $digest): bool
    {
        $bytes = $this->readFile($disk, $path);

        return $bytes !== null && hash('sha256', $bytes) === $digest;
    }

    /** @param array{int,int,int} $source */
    private function publish(string $path, string $bytes, string $digest, array $source): ?string
    {
        // Signed downloads try local first. A direct put can mask the original on a short write.
        // Flysystem may chmod an existing directory on makeDirectory(). Preserve the host's access rules.
        $parent = dirname($path);
        if (!is_dir($this->local->path($parent)) && !PrivateAttachmentFolders::make($this->local, $parent)) {
            return $this->directoryFailure($path);
        }
        $temporary = self::STAGING.'/v1-'.bin2hex(random_bytes(16)).'.part';
        if (!$this->safeLocation($this->local, $temporary) || $this->local->exists($temporary)) {
            return 'write_copy';
        }
        $failure = null;
        try {
            if (!$this->local->put($temporary, $bytes)
                || ($candidate = $this->identity($this->local, $temporary)) === null
                || !$this->matches($this->local, $temporary, $digest)
                || !PrivateAttachmentFolders::finishNewFile($this->local, $temporary, $path)) {
                $failure = 'write_copy';
            } elseif (!$this->matches($this->public, $path, $digest)) {
                $failure = 'source_changed';
            } elseif (!$this->unchanged($this->local, $temporary, $candidate, $digest)) {
                $failure = 'write_copy';
            } elseif (!$this->unchanged($this->public, $path, $source, $digest)) {
                $failure = 'source_changed';
            } elseif (!$this->safeLocation($this->local, $path)) {
                $failure = 'destination_mismatch';
            } elseif (!function_exists('link') || !@link($this->local->path($temporary), $this->local->path($path))) {
                // Same-volume hard link publishes atomically and cannot overwrite a concurrent writer.
                // If another writer won, transfer() still requires byte-for-byte agreement.
                if (!$this->local->exists($path)) {
                    $failure = 'publish_copy';
                }
            }
        } finally {
            if (!$this->removeTemporary($temporary)) {
                $failure = 'remove_temporary';
            }
        }

        return $failure;
    }

    private function directoryFailure(string $path): string
    {
        $root = rtrim($this->local->path(''), DIRECTORY_SEPARATOR);
        $directory = dirname($this->local->path($path));
        while (str_starts_with($directory, $root.DIRECTORY_SEPARATOR) && !file_exists($directory)) {
            $directory = dirname($directory);
        }
        if (is_file($directory)) {
            return 'directory_conflict';
        }
        if (is_dir($directory) && (!is_writable($directory) || !is_executable($directory))) {
            return 'directory_unwritable';
        }

        return 'create_directory';
    }
}
