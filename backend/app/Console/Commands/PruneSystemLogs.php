<?php

namespace App\Console\Commands;

use App\Models\AssistantSentence;
use App\Models\ChatMessage;
use App\Models\BindingRequest;
use App\Models\LineParentMessage;
use App\Models\ParentBindingAttempt;
use App\Models\PasswordResetRequest;
use App\Models\User;
use App\Models\UserLoginActivity;
use App\Services\LegacyAttachmentMigration;
use App\Services\Line\ParentMessageLog;
use App\Support\PublicAvatarUrl;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;

/**
 * 資料保存期限 (Founder 2026-11-17, #889 option A; extended #6278): system logs are kept only while useful.
 * Money, students and lessons are never touched here. Windows: login history 1 year; assistant sentence shapes
 * 180 days (#6468); password-reset requests 30 days; parent binding attempts 90 days (parent-binding:report
 * reads up to 90); parents' LINE messages 90 days (#6440); parents' binding requests 90 days (#1442); deleted chat
 * messages >30 days lose text and attachments while keeping their 「已刪除」 placeholder; legacy public-disk
 * bug/chat attachments migrate to private local disk with SHA-256 verification before removing the public copy;
 * unreferenced orphan avatar files under public/avatars/ are swept nightly.
 */
class PruneSystemLogs extends Command
{
    protected $signature = 'privacy:prune-logs';

    protected $description = 'Delete expired logs, migrate legacy public attachments, and prune orphan avatars (#889, #6278)';

    public function handle(): int
    {
        $counts = [
            'login' => UserLoginActivity::query()->where('created_at', '<', now()->subYear())->delete(),
            // A deploy serves the new code shortly before it migrates; the other logs must still be pruned then.
            'assistant' => Schema::hasTable('assistant_sentences')
                ? AssistantSentence::query()->where('created_on', '<', now()->subDays(AssistantSentence::KEEP_DAYS)->toDateString())->delete() : 0,
            'reset' => PasswordResetRequest::query()->where('created_at', '<', now()->subDays(30))->delete(),
            'binding' => ParentBindingAttempt::query()->where('occurred_at', '<', now()->subDays(90))->delete(),
            // A deploy serves the new code shortly before it migrates; the other logs must still be pruned then.
            'line' => Schema::hasTable('line_parent_messages')
                ? LineParentMessage::query()->where('sent_at', '<', now()->subDays(ParentMessageLog::RETENTION_DAYS))->delete() : 0,
            'binding_requests' => Schema::hasTable('binding_requests')
                ? BindingRequest::query()->where('created_at', '<', now()->subDays(BindingRequest::RETENTION_DAYS))->delete() : 0,
        ];
        $migration = new LegacyAttachmentMigration(Storage::disk('public'), Storage::disk('local'));
        $stale = $migration->retryCleanup();
        [$counts['chat'], $stuckChat] = $this->scrubDeletedChat();
        [$migratedAttachments, $stuckMigrate] = $this->migrateLegacyPublicAttachments($migration, $stale);
        [$orphanAvatars, $stuckAvatars] = $this->pruneOrphanAvatars();

        Log::info('Pruned system logs', $counts + [
            'chat_files_not_deleted' => $stuckChat,
            'legacy_attachments_migrated' => $migratedAttachments,
            'legacy_attachments_stuck' => $stuckMigrate,
            'orphan_avatars_pruned' => $orphanAvatars,
            'orphan_avatars_stuck' => $stuckAvatars,
        ]);
        $this->info('Pruned ' . array_sum($counts) . ' rows (' . http_build_query($counts, '', ', ') . ').');
        if ($migratedAttachments > 0 || $orphanAvatars > 0) {
            $this->info("Storage privacy cleanup: migrated_attachments={$migratedAttachments}, orphan_avatars={$orphanAvatars}.");
        }

        $totalStuck = $stuckChat + $stuckMigrate + $stuckAvatars;
        if ($totalStuck > 0) {
            // Rows / files keep their state so the next scheduled run retries and reports clearly.
            $this->error("Could not complete {$totalStuck} file operation(s) (chat={$stuckChat}, migrate={$stuckMigrate}, avatars={$stuckAvatars}); kept for the next run.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** @return array{0: int, 1: int} scrubbed messages, attachments that could not be deleted */
    private function scrubDeletedChat(): array
    {
        [$scrubbed, $stuck] = [0, 0];
        ChatMessage::query()->where('deleted_at', '<', now()->subDays(30))
            ->where(fn ($q) => $q->where('body', '!=', '')->orWhereNotNull('media_url'))
            ->chunkById(500, function ($messages) use (&$scrubbed, &$stuck): void {
                foreach ($messages as $message) {
                    $path = (string) $message->media_url;
                    // ponytail: a legacy absolute media path (leading '/') is not on either disk; only its link is cleared.
                    if ($path !== '' && !str_starts_with($path, '/')) {
                        $failedDelete = false;
                        foreach (['local', 'public'] as $diskName) {
                            $disk = Storage::disk($diskName);
                            if (!$disk->delete($path) && $disk->exists($path)) {
                                $failedDelete = true;
                            }
                        }
                        if ($failedDelete) {
                            $stuck++;
                            continue;
                        }
                    }
                    $message->forceFill(['body' => '', 'media_url' => null, 'media_name' => null])->save();
                    $scrubbed++;
                }
            });

        return [$scrubbed, $stuck];
    }

    /**
     * #6278: Move legacy pre-2026-11-28 bug/chat attachments from public disk to private local disk.
     * Copy -> SHA-256 verify -> delete public copy; skips legacy leading-'/storage/' chat links so nothing breaks.
     *
     * @return array{0: int, 1: int} migrated file count, stuck file count
     */
    private function migrateLegacyPublicAttachments(LegacyAttachmentMigration $migration, int $stale): array
    {
        $public = Storage::disk('public');
        [$migrated, $stuck] = [0, $stale];

        $absolutePublicChatPaths = [];
        ChatMessage::query()
            ->where('media_url', 'like', '/storage/%')
            ->pluck('media_url')
            ->each(function ($url) use (&$absolutePublicChatPaths): void {
                $rel = PublicAvatarUrl::storedPath((string) $url);
                if ($rel !== null) {
                    $absolutePublicChatPaths[$rel] = true;
                }
            });

        $failures = $stale ? ['remove_temporary' => $stale] : [];
        foreach (['bug-reports', 'chat-attachments'] as $prefix) {
            try {
                $complete = true;
                foreach ($migration->sources($prefix) as $path) {
                    if ($path === null) {
                        $complete = false;
                    } elseif (str_contains($path, '..') || isset($absolutePublicChatPaths[$path])) {
                        continue;
                    }

                    $reason = $path === null ? 'list' : $migration->transfer($path);
                    if ($reason !== null) {
                        $failures[$reason] = ($failures[$reason] ?? 0) + 1;
                        $stuck++;
                        continue;
                    }
                    $migrated++;
                }

                if ($complete) {
                    $this->pruneEmptySubdirectories($public, $prefix);
                }
            } catch (FilesystemException) {
                // Failure to list one prefix must not suppress the other prefix or the avatar sweep.
                $failures['list'] = ($failures['list'] ?? 0) + 1;
                $stuck++;
            }
        }
        if ($failures !== []) {
            Log::warning('[Privacy] Legacy attachment migration incomplete', $failures);
            $this->warn('Legacy attachment failures: '.http_build_query($failures, '', ', '));
        }

        return [$migrated, $stuck];
    }

    /**
     * #6278: Remove unreferenced files under public/avatars/ (e.g. cleared avatars, deleted users, old extensions).
     *
     * @return array{0: int, 1: int} pruned file count, stuck file count
     */
    private function pruneOrphanAvatars(): array
    {
        if (!Schema::hasColumn('User', 'AvatarUrl')) {
            return [0, 0];
        }

        $public = Storage::disk('public');
        $files = $public->allFiles('avatars');
        if ($files === []) {
            return [0, 0];
        }

        $active = [];
        User::query()
            ->whereNotNull('AvatarUrl')
            ->where('AvatarUrl', '!=', '')
            ->pluck('AvatarUrl')
            ->each(function ($raw) use (&$active): void {
                $path = PublicAvatarUrl::storedPath((string) $raw);
                if ($path !== null) {
                    $active[$path] = true;
                }
            });

        [$pruned, $stuck] = [0, 0];
        foreach ($files as $path) {
            if (!str_starts_with($path, 'avatars/') || str_contains($path, '..') || isset($active[$path])) {
                continue;
            }
            // A first upload can be on disk before the profile is saved. Skip only the busy owner.
            $owner = preg_match('~^avatars/([1-9][0-9]*)/~', $path, $match) ? (int) $match[1] : null;
            $lock = $owner === null ? null : PublicAvatarUrl::ownerLock($owner);
            if ($lock !== null && !$lock->get()) {
                continue;
            }
            try {
                // An upload can also have finished since the initial lookup. Only re-read possible orphans.
                if ($owner !== null && PublicAvatarUrl::storedPath(User::query()->whereKey($owner)->value('AvatarUrl')) === $path) {
                    continue;
                }
                if (!$public->delete($path) && $public->exists($path)) {
                    $stuck++;
                    continue;
                }
                $pruned++;
            } finally {
                $lock?->release();
            }
        }

        $this->pruneEmptySubdirectories($public, 'avatars');

        return [$pruned, $stuck];
    }

    private function pruneEmptySubdirectories(\Illuminate\Contracts\Filesystem\Filesystem $disk, string $root): void
    {
        foreach ($disk->directories($root) as $dir) {
            if ($disk->allFiles($dir) === []) {
                // The public disk is local. rmdir can only remove an empty directory, even if a file
                // arrived after the listing. A busy or already removed directory needs no cleanup.
                @rmdir($disk->path($dir));
            }
        }
    }
}
