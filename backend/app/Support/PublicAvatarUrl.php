<?php

namespace App\Support;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Canonical URL and storage lifecycle helper for User.AvatarUrl (#6278).
 * Turns stored path, /storage/..., or legacy full URL into a root-relative browser URL,
 * resolves safe disk-relative paths under public disk, and deletes only the owning user's old file.
 */
class PublicAvatarUrl
{
    /** Coordinate the web and scheduler processes on the same local storage, one owner at a time. */
    public static function ownerLock(int $userId): Lock
    {
        $store = Cache::store('file')->getStore();
        if (!$store instanceof LockProvider) {
            throw new \LogicException('Avatar storage requires shared locks.');
        }

        return $store->lock("avatar-owner:{$userId}", 120);
    }

    public static function forBrowser(?string $stored): ?string
    {
        if ($stored === null || $stored === '') {
            return null;
        }

        $s = trim($stored);

        if (str_starts_with($s, '/storage/')) {
            return $s;
        }

        if (str_starts_with($s, 'http://') || str_starts_with($s, 'https://')) {
            if (preg_match('~/storage/[^?\s#]+~', $s, $m)) {
                return $m[0];
            }

            return $s;
        }

        return '/storage/' . ltrim($s, '/');
    }

    /**
     * Resolve disk-relative path under storage/app/public (e.g. avatars/1/avatar.jpg).
     * Rejects path traversal and non-local URLs.
     */
    public static function storedPath(?string $stored): ?string
    {
        if ($stored === null || $stored === '') {
            return null;
        }
        $s = trim($stored);
        $path = null;
        if (str_starts_with($s, '/storage/')) {
            $path = substr($s, strlen('/storage/'));
            $path = explode('?', $path, 2)[0];
            $path = explode('#', $path, 2)[0];
            $path = rawurldecode($path);
        } elseif (str_starts_with($s, 'http://') || str_starts_with($s, 'https://')) {
            // Delimiter must NOT be '#': '#' also appears inside [^?\s#].
            if (preg_match('~/storage/([^?\s#]+)~', $s, $m)) {
                $path = rawurldecode($m[1]);
            }
        } elseif (!str_contains($s, '://')) {
            $path = explode('?', ltrim($s, '/'), 2)[0];
            $path = rawurldecode(explode('#', $path, 2)[0]);
        }

        if ($path === null || $path === '' || str_contains($path, '..') || str_contains($path, '\\') || preg_match('/[\x00-\x1f\x7f]/', $path)) {
            return null;
        }

        // Match Flysystem's handling of redundant separators and "." before comparing keep/delete paths.
        $segments = array_filter(explode('/', $path), static fn (string $part) => $part !== '' && $part !== '.');

        return implode('/', $segments) ?: null;
    }

    /**
     * Delete a user's previously stored avatar file from public disk when cleared or replaced.
     * Strictly scoped to avatars/{userId}/ so one user can never trigger deletion of another user's file.
     */
    public static function deleteOwnedFile(?string $stored, int $userId, ?string $keepPath = null): bool
    {
        $oldPath = self::storedPath($stored);
        if ($oldPath === null || $oldPath === $keepPath) {
            return false;
        }
        $ownedPrefix = "avatars/{$userId}/";
        if (!str_starts_with($oldPath, $ownedPrefix)) {
            return false;
        }

        try {
            $disk = Storage::disk('public');
            if (!$disk->exists($oldPath)) {
                return false;
            }

            return $disk->delete($oldPath);
        } catch (\Throwable $e) {
            Log::warning('[Avatar] Delete old file failed: ' . $e->getMessage(), [
                'user_id' => $userId,
                'old_path' => $oldPath,
            ]);

            return false;
        }
    }
}
