<?php

namespace App\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use League\Flysystem\UnableToCreateDirectory;

/** Move one legacy attachment between the two local disks. Never publish a partial copy. */
final class LegacyAttachmentMigration
{
    public const FAILURES = [
        'list', 'read_source', 'create_directory', 'directory_conflict', 'directory_unwritable', 'storage',
        'write_copy', 'source_changed', 'publish_copy', 'remove_temporary', 'destination_mismatch', 'remove_source',
    ];

    public function __construct(
        private readonly Filesystem $public,
        private readonly Filesystem $local,
    ) {}

    /** A null result means verified. Failures are fixed, path-free categories for the daily summary. */
    public function transfer(string $path): ?string
    {
        try {
            $bytes = $this->readFile($this->public, $path);
            if ($bytes === null) {
                return 'read_source';
            }
            $digest = hash('sha256', $bytes);
            if (!$this->local->exists($path)) {
                $failure = $this->publish($path, $bytes, $digest);
                if ($failure !== null) {
                    return $failure;
                }
            }
            // A previous run may already have published the file but failed to remove the source.
            if (!$this->matches($this->local, $path, $digest)) {
                return 'destination_mismatch';
            }
            if (!$this->matches($this->public, $path, $digest)) {
                return 'source_changed';
            }
            if (!$this->public->delete($path) && $this->public->exists($path)) {
                return 'remove_source';
            }

            return null;
        } catch (UnableToCreateDirectory) {
            return $this->directoryFailure($path);
        } catch (FilesystemException) {
            return 'storage';
        }
    }

    /** A directory may read as '' on Linux. Identical short reads are not proof of a complete copy either. */
    private function readFile(Filesystem $disk, string $path): ?string
    {
        $absolute = $disk->path($path);
        clearstatcache(true, $absolute);
        if (!is_file($absolute) || is_link($absolute)) {
            return null;
        }
        $bytes = $disk->get($path);
        clearstatcache(true, $absolute);

        return $bytes !== null && is_file($absolute) && !is_link($absolute) && $disk->size($path) === strlen($bytes)
            ? $bytes : null;
    }

    private function matches(Filesystem $disk, string $path, string $digest): bool
    {
        $bytes = $this->readFile($disk, $path);

        return $bytes !== null && hash('sha256', $bytes) === $digest;
    }

    private function publish(string $path, string $bytes, string $digest): ?string
    {
        // Signed downloads try local first. A direct put can mask the original on a short write.
        $temporary = dirname($path).'/.transfer-'.Str::uuid();
        $failure = null;
        try {
            if (!$this->local->put($temporary, $bytes) || !$this->matches($this->local, $temporary, $digest)) {
                $failure = 'write_copy';
            } elseif (!$this->matches($this->public, $path, $digest)) {
                $failure = 'source_changed';
            } elseif (!function_exists('link') || !@link($this->local->path($temporary), $this->local->path($path))) {
                // Same-directory hard link is atomic and cannot overwrite a concurrent writer.
                // If another writer won, transfer() still requires byte-for-byte agreement.
                if (!$this->local->exists($path)) {
                    $failure = 'publish_copy';
                }
            }
        } finally {
            if ($this->local->exists($temporary) && !$this->local->delete($temporary)) {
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
