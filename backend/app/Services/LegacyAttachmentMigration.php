<?php

namespace App\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use League\Flysystem\FilesystemException;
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

    public function __construct(
        private readonly Filesystem $public,
        private readonly Filesystem $local,
    ) {}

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
            if (!$this->local->exists($path)) {
                $failure = $this->publish($path, $bytes, $digest);
                if ($failure !== null) {
                    return $failure;
                }
            }
            // A previous run may already have published the file but failed to remove the source.
            $copy = $this->identity($this->local, $path);
            if ($copy === null || $copy === $source || !$this->matches($this->local, $path, $digest)) {
                return 'destination_mismatch';
            }
            if (!$this->matches($this->public, $path, $digest)) {
                return 'source_changed';
            }
            // A same-length in-place edit leaves device, inode and size untouched.
            if (!$this->unchanged($this->local, $path, $copy, $digest)) {
                return 'destination_mismatch';
            }
            if (!$this->unchanged($this->public, $path, $source, $digest)) {
                return 'source_changed';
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

    /** Reap only our own work files, including a failed unlink or a previous interrupted run. */
    public function retryCleanup(): int
    {
        $failed = 0;
        try {
            if (!$this->local->exists(self::STAGING)) {
                return 0;
            }
            if (!$this->safeLocation($this->local, self::STAGING)) {
                return 1;
            }
            foreach ($this->local->files(self::STAGING) as $part) {
                if (dirname($part) !== self::STAGING || !preg_match('/\Av1-[a-f0-9]{32}\.part\z/', basename($part))) {
                    continue;
                }
                if (!$this->removeTemporary($part)) {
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
            if (!$this->local->exists($part)) {
                return true;
            }
            return $this->identity($this->local, $part) !== null && $this->deleteAndConfirm($this->local, $part);
        } catch (FilesystemException) {
            return false;
        }
    }

    private function deleteAndConfirm(Filesystem $disk, string $path): bool
    {
        $disk->delete($path);

        return !$disk->exists($path);
    }

    private function matches(Filesystem $disk, string $path, string $digest): bool
    {
        $bytes = $this->readFile($disk, $path);

        return $bytes !== null && hash('sha256', $bytes) === $digest;
    }

    private function publish(string $path, string $bytes, string $digest): ?string
    {
        // Signed downloads try local first. A direct put can mask the original on a short write.
        // Flysystem may chmod an existing directory on makeDirectory(). Preserve the host's access rules.
        $parent = dirname($path);
        if (!is_dir($this->local->path($parent)) && !$this->local->makeDirectory($parent)) {
            return $this->directoryFailure($path);
        }
        $temporary = self::STAGING.'/v1-'.bin2hex(random_bytes(16)).'.part';
        if (!$this->safeLocation($this->local, $temporary) || $this->local->exists($temporary)) {
            return 'write_copy';
        }
        $failure = null;
        try {
            if (!$this->local->put($temporary, $bytes) || !$this->matches($this->local, $temporary, $digest)) {
                $failure = 'write_copy';
            } elseif (!$this->matches($this->public, $path, $digest)) {
                $failure = 'source_changed';
            } elseif (!$this->safeLocation($this->local, $path) || !$this->safeLocation($this->local, $temporary)) {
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
