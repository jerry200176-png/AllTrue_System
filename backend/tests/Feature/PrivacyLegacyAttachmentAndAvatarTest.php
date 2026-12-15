<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\BugReport;
use App\Models\BugReportAttachment;
use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\BugReportService;
use App\Services\ChatService;
use App\Support\PublicAvatarUrl;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * #6278 privacy hardening:
 * 1. User.AvatarUrl retention & deletion: immediate file cleanup on clear/replace + nightly orphan sweep.
 * 2. Legacy public-disk bug/chat attachments migrate to private local disk with SHA-256 verification.
 */
final class PrivacyLegacyAttachmentAndAvatarTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_avatar_url_stored_path_normalizes_and_rejects_traversal(): void
    {
        $this->assertSame('avatars/7/avatar.jpg', PublicAvatarUrl::storedPath('avatars/7/avatar.jpg'));
        $this->assertSame('avatars/7/avatar.jpg', PublicAvatarUrl::storedPath('/storage/avatars/7/avatar.jpg?v=123'));
        $this->assertSame('avatars/7/avatar.png', PublicAvatarUrl::storedPath('https://example.test/storage/avatars/7/avatar.png?v=99'));
        $this->assertNull(PublicAvatarUrl::storedPath('https://cdn.example.test/other.png'));
        $this->assertNull(PublicAvatarUrl::storedPath('../secrets/.env'));
        $this->assertNull(PublicAvatarUrl::storedPath('/storage/avatars/../secret.txt'));
    }

    public function test_clearing_avatar_via_profile_update_deletes_only_owned_file_after_save(): void
    {
        Storage::fake('public');

        [$headersA, $userA] = $this->makeUser('avatar-a@example.com');
        [, $userB] = $this->makeUser('avatar-b@example.com');

        $pathA = "avatars/{$userA->id}/avatar.jpg";
        $pathB = "avatars/{$userB->id}/avatar.jpg";
        Storage::disk('public')->put($pathA, 'avatar-bytes-a');
        Storage::disk('public')->put($pathB, 'avatar-bytes-b');
        $userA->update(['AvatarUrl' => $pathA]);
        $userB->update(['AvatarUrl' => $pathB]);

        // Validation failure (wrong current password) must NOT delete avatar file.
        $this->withHeaders($headersA)->putJson('/api/v1/me', [
            'avatar_url' => null,
            'password' => 'NewPass!1234',
            'current_password' => 'wrong-pw',
        ])->assertStatus(422);
        Storage::disk('public')->assertExists($pathA);

        // Successful clear deletes userA's file immediately.
        $this->withHeaders($headersA)->putJson('/api/v1/me', [
            'avatar_url' => null,
        ])->assertOk()->assertJsonPath('avatar_url', null);
        Storage::disk('public')->assertMissing($pathA);
        Storage::disk('public')->assertExists($pathB);

        // UserA pointing AvatarUrl at userB's path and clearing must NEVER delete userB's file.
        $userA->update(['AvatarUrl' => $pathB]);
        $this->withHeaders($headersA)->putJson('/api/v1/me', [
            'avatar_url' => null,
        ])->assertOk();
        Storage::disk('public')->assertExists($pathB);
    }

    public function test_prune_logs_migrates_legacy_public_attachments_and_keeps_signed_urls_working(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        [, $user] = $this->makeUser('legacy-migrate@example.com');

        $bug = BugReport::create([
            'CampusID' => 1,
            'reporter_user_id' => $user->id,
            'title' => '舊公開附件',
            'description' => 'migration test',
            'severity' => 'low',
            'status' => 'new',
        ]);
        $bugPath = "bug-reports/{$bug->id}/legacy.png";
        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        Storage::disk('public')->put($bugPath, $pngBytes);
        $att = BugReportAttachment::create([
            'bug_report_id' => $bug->id,
            'stored_path' => $bugPath,
            'original_name' => 'legacy.png',
            'mime_type' => 'image/png',
            'size' => strlen($pngBytes),
        ]);

        $thread = ChatThread::create(['CampusID' => 1, 'created_by' => $user->id]);
        $chatPath = "chat-attachments/{$thread->id}/legacy.png";
        Storage::disk('public')->put($chatPath, $pngBytes);
        $chatMsg = ChatMessage::create([
            'thread_id' => $thread->id,
            'sender_user_id' => $user->id,
            'sender_name_snapshot' => 'Test',
            'body' => '',
            'message_type' => 'image',
            'media_url' => $chatPath,
            'media_type' => 'image/png',
            'media_name' => 'legacy.png',
        ]);

        // Legacy absolute '/storage/...' chat row must stay on public disk so its direct link never breaks.
        $absPath = "chat-attachments/{$thread->id}/abs-legacy.png";
        Storage::disk('public')->put($absPath, $pngBytes);
        ChatMessage::create([
            'thread_id' => $thread->id,
            'sender_user_id' => $user->id,
            'sender_name_snapshot' => 'Test',
            'body' => '',
            'message_type' => 'image',
            'media_url' => '/storage/' . $absPath,
            'media_type' => 'image/png',
            'media_name' => 'abs-legacy.png',
        ]);

        $this->artisan('privacy:prune-logs')->assertSuccessful();

        Storage::disk('local')->assertExists($bugPath);
        Storage::disk('public')->assertMissing($bugPath);
        $this->assertSame($pngBytes, Storage::disk('local')->get($bugPath));

        Storage::disk('local')->assertExists($chatPath);
        Storage::disk('public')->assertMissing($chatPath);
        $this->assertSame($pngBytes, Storage::disk('local')->get($chatPath));

        Storage::disk('public')->assertExists($absPath);
        Storage::disk('local')->assertMissing($absPath);

        // Signed endpoints continue serving migrated attachments seamlessly.
        $this->get(BugReportService::signedAttachmentUrl((int) $bug->id, (int) $att->id))->assertOk();
        $this->get(ChatService::signedAttachmentUrl((int) $thread->id, (int) $chatMsg->id))->assertOk();

        // Idempotent second run.
        $this->artisan('privacy:prune-logs')->assertSuccessful();
    }

    public function test_prune_logs_refuses_to_overwrite_differing_local_attachment(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $path = 'bug-reports/99/conflict.png';
        Storage::disk('public')->put($path, 'public-version');
        Storage::disk('local')->put($path, 'different-local-version');

        $this->artisan('privacy:prune-logs')->assertFailed();

        Storage::disk('public')->assertExists($path);
        $this->assertSame('different-local-version', Storage::disk('local')->get($path));
    }

    public function test_prune_logs_sweeps_orphan_avatars_and_preserves_active_avatars(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        [, $activeUser] = $this->makeUser('avatar-active@example.com');
        $activePath = "avatars/{$activeUser->id}/avatar.webp";
        $activeUser->update(['AvatarUrl' => $activePath]);

        $oldExtPath = "avatars/{$activeUser->id}/avatar.jpg";
        $deletedUserPath = 'avatars/999999/avatar.png';

        Storage::disk('public')->put($activePath, 'keep-me');
        Storage::disk('public')->put($oldExtPath, 'old-ext');
        Storage::disk('public')->put($deletedUserPath, 'deleted-user');

        $this->artisan('privacy:prune-logs')->assertSuccessful();

        Storage::disk('public')->assertExists($activePath);
        Storage::disk('public')->assertMissing($oldExtPath);
        Storage::disk('public')->assertMissing($deletedUserPath);
    }

    public function test_orphan_sweep_does_not_remove_a_first_avatar_while_its_profile_is_being_saved(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        [$headers, $user] = $this->makeUser('avatar-save@example.com');
        $path = null;
        $orphan = 'avatars/999998/avatar.jpg';
        Storage::disk('public')->put($orphan, 'orphan');
        $observed = false;
        User::saving(function (User $model) use ($user, &$path, &$observed): void {
            if ($model->getKey() !== $user->getKey() || !$model->isDirty('AvatarUrl') || $observed) {
                return;
            }
            $observed = true;
            $path = $model->AvatarUrl;
            $this->assertStringStartsWith("avatars/{$user->id}/", $path);
            Storage::disk('public')->assertExists($path);
            $this->assertNull(User::query()->whereKey($model->getKey())->value('AvatarUrl'));
            $this->artisan('privacy:prune-logs')->assertSuccessful();
        });
        $this->withHeaders($headers)->post('/api/v1/me/avatar', [
            'avatar' => UploadedFile::fake()->image('avatar.png', 40, 40),
        ])->assertOk();
        $this->assertTrue($observed);
        Storage::disk('public')->assertMissing($orphan);
        $this->assertSame($path, $user->refresh()->AvatarUrl);
        Storage::disk('public')->assertExists($path);
    }

    public function test_cleanup_checks_current_avatar_again_if_profile_changed_after_listing(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        [, $user] = $this->makeUser('avatar-snapshot@example.com');
        $path = "avatars/{$user->id}/avatar.jpg";
        Storage::disk('public')->put($path, 'just finished');
        $changed = false;
        DB::listen(function (QueryExecuted $query) use ($user, $path, &$changed): void {
            if (!$changed && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'AvatarUrl')
                && str_contains($query->sql, 'is not null')) {
                $changed = true;
                $user->update(['AvatarUrl' => "/storage/{$path}?v=2"]);
            }
        });
        $this->artisan('privacy:prune-logs')->assertSuccessful();
        $this->assertTrue($changed);
        Storage::disk('public')->assertExists($path);
    }

    public function test_public_cleanup_cannot_recursively_delete_an_arriving_file(): void
    {
        $public = Storage::fake('public');
        Storage::fake('local');
        $dir = 'bug-reports/arrival';
        $new = "$dir/current.png";
        $public->put("$dir/old.png", 'old');
        $proxy = \Mockery::mock($public);
        $proxy->shouldReceive('allFiles')->andReturnUsing(function (string $folder) use ($public, $dir, $new): array {
            $listing = $public->allFiles($folder);
            if ($folder === $dir) {
                $public->put($new, 'new');
            }

            return $listing;
        });
        Storage::set('public', $proxy);
        $this->artisan('privacy:prune-logs')->assertSuccessful();
        $public->assertExists($new);
        $public->assertMissing("$dir/old.png");
        Storage::disk('local')->assertExists("$dir/old.png");
    }

    public function test_busy_owner_blocks_only_that_upload_and_avatar_clear_until_release(): void
    {
        Storage::fake('public');
        [$headers, $user] = $this->makeUser('avatar-owner@example.com');
        [$otherHeaders, $other] = $this->makeUser('other-avatar@example.com');
        $path = "avatars/{$user->id}/avatar.jpg";
        $user->update(['AvatarUrl' => $path]);
        Storage::disk('public')->put($path, 'current');

        $lock = PublicAvatarUrl::ownerLock((int) $user->id);
        $this->assertTrue($lock->get());
        try {
            $this->withHeaders($headers)->post('/api/v1/me/avatar', [
                'avatar' => UploadedFile::fake()->image('avatar.jpg', 24, 24),
            ])->assertStatus(409);
            $this->withHeaders($headers)->putJson('/api/v1/me', [
                'avatar_url' => null,
            ])->assertStatus(409);
            $this->assertSame($path, $user->refresh()->AvatarUrl);
            $this->assertSame('current', Storage::disk('public')->get($path));
            $this->withHeaders($otherHeaders)->post('/api/v1/me/avatar', [
                'avatar' => UploadedFile::fake()->image('avatar.png', 24, 24),
            ])->assertOk();
            Storage::disk('public')->assertExists($other->refresh()->AvatarUrl);
        } finally {
            $lock->release();
        }

        $this->withHeaders($headers)->post('/api/v1/me/avatar', [
            'avatar' => UploadedFile::fake()->image('avatar.png', 24, 24),
        ])->assertOk();
        Storage::disk('public')->assertMissing($path);
        $uploaded = $user->refresh()->AvatarUrl;
        Storage::disk('public')->assertExists($uploaded);
        $this->withHeaders($headers)->putJson('/api/v1/me', [
            'avatar_url' => null,
            'name' => '測試改名',
        ])->assertOk();
        $this->assertNull($user->refresh()->AvatarUrl);
        $this->assertSame('測試改名', $user->Name);
        Storage::disk('public')->assertMissing($uploaded);
    }

    public function test_failed_profile_write_releases_lock_keeps_prior_file_and_allows_retry(): void
    {
        Storage::fake('public');
        [$headers, $user] = $this->makeUser('avatar-veto@example.com');
        $path = "avatars/{$user->id}/avatar.jpg";
        $user->update(['AvatarUrl' => $path]);
        Storage::disk('public')->put($path, 'prior');
        $veto = true;
        User::saving(function (User $model) use ($user, &$veto) {
            if ($veto && $model->getKey() === $user->getKey() && $model->isDirty('AvatarUrl')) {
                $veto = false;

                return false;
            }

            return null;
        });
        $this->withHeaders($headers)->putJson('/api/v1/me', ['avatar_url' => null])->assertStatus(500);
        $this->assertSame($path, $user->refresh()->AvatarUrl);
        Storage::disk('public')->assertExists($path);
        $this->withHeaders($headers)->putJson('/api/v1/me', ['avatar_url' => null])->assertOk();
        $this->assertNull($user->refresh()->AvatarUrl);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_failed_upload_releases_lock_without_clearing_previous_reference(): void
    {
        $public = Storage::fake('public');
        [$headers, $user] = $this->makeUser('avatar-disk@example.com');
        $path = "avatars/{$user->id}/avatar.jpg";
        $user->update(['AvatarUrl' => $path]);
        $public->put($path, 'prior');
        $proxy = \Mockery::mock($public);
        $proxy->shouldReceive('putFileAs')->once()->andThrow(new \RuntimeException('test storage unavailable'));
        Storage::set('public', $proxy);
        $this->withHeaders($headers)->post('/api/v1/me/avatar', [
            'avatar' => UploadedFile::fake()->image('avatar.png', 30, 30),
        ])->assertStatus(500);
        $this->assertSame($path, $user->refresh()->AvatarUrl);
        $public->assertExists($path);
        Storage::set('public', $public);
        $this->withHeaders($headers)->post('/api/v1/me/avatar', [
            'avatar' => UploadedFile::fake()->image('avatar.png', 30, 30),
        ])->assertOk();
        $public->assertMissing($path);
        $public->assertExists($user->refresh()->AvatarUrl);
    }

    public function test_delayed_profile_cannot_restore_the_old_photo_or_clear_a_newer_one(): void
    {
        $public = Storage::fake('public');
        foreach (['echo', 'clear'] as $operation) {
            [$headers, $user] = $this->makeUser("delay-{$operation}@example.com");
            $old = "avatars/{$user->id}/avatar.jpg";
            $new = "avatars/{$user->id}/avatar.png";
            $user->update(['AvatarUrl' => $old]);
            $public->put($old, 'old jpg');

            // A replacement commits after the authenticated user was loaded, before the profile acquires the lock.
            $replaced = false;
            User::retrieved(function (User $read) use ($user, $old, $new, $public, &$replaced): void {
                if ($replaced || $read->getKey() !== $user->getKey()) {
                    return;
                }
                $replaced = true;
                $public->put($new, 'new png');
                DB::table('User')->where('id', $user->id)->update(['AvatarUrl' => $new]);
                $public->delete($old);
            });
            $response = $this->withHeaders($headers)->putJson('/api/v1/me', [
                'avatar_url' => $operation === 'clear' ? null : $old,
                'name' => '這筆不應覆寫',
            ]);

            $this->assertTrue($replaced);
            $this->assertSame($new, $user->refresh()->AvatarUrl);
            $this->assertSame('new png', $public->get($new));
            $this->assertSame('隱私測試', $user->Name);
            $response->assertStatus(409);
        }
    }

    public function test_old_local_url_in_a_later_request_cannot_displace_current_bytes(): void
    {
        $public = Storage::fake('public');
        [$headers, $user] = $this->makeUser('previous-path@example.com');
        $current = "avatars/{$user->id}/avatar.png";
        $missing = "avatars/{$user->id}/avatar.jpg";
        $user->update(['AvatarUrl' => $current]);
        $public->put($current, 'new png');

        $response = $this->withHeaders($headers)->putJson('/api/v1/me', [
            'avatar_url' => "/storage/{$missing}?v=1",
        ]);
        $this->assertSame($current, $user->refresh()->AvatarUrl);
        $this->assertSame('new png', $public->get($current));
        $response->assertStatus(409);
        $this->withHeaders($headers)->putJson('/api/v1/me', ['avatar_url' => "/storage/{$current}?v=2"])->assertOk();
        $this->assertSame('new png', $public->get($current));
    }

    public function test_foreign_reference_does_not_trigger_a_file_lookup_or_remove_the_current_photo(): void
    {
        $public = Storage::fake('public');
        [$headers, $user] = $this->makeUser('retain-avatar@example.com');
        [, $other] = $this->makeUser('unrelated-avatar@example.com');
        $current = "avatars/{$user->id}/avatar.png";
        $foreign = "avatars/{$other->id}/avatar.jpg";
        $user->update(['AvatarUrl' => $current]);
        $public->put($current, 'mine');
        $public->put($foreign, 'theirs');
        $proxy = \Mockery::mock($public);
        $proxy->shouldNotReceive('fileExists');
        Storage::set('public', $proxy);
        $this->withHeaders($headers)->putJson('/api/v1/me', ['avatar_url' => $foreign])->assertStatus(409);
        $this->assertSame($current, $user->refresh()->AvatarUrl);
        $this->assertSame('mine', $public->get($current));
        $this->assertSame('theirs', $public->get($foreign));
    }

    public function test_valid_existing_local_and_external_avatar_references_still_work(): void
    {
        $public = Storage::fake('public');
        [$headers, $user] = $this->makeUser('valid-avatar@example.com');
        $first = "avatars/{$user->id}/avatar.png";
        $other = "avatars/{$user->id}/avatar.jpg";
        $user->update(['AvatarUrl' => $first]);
        $public->put($first, 'png');
        $public->put($other, 'jpg');

        $this->withHeaders($headers)->putJson('/api/v1/me', ['avatar_url' => $other])->assertOk();
        $this->assertSame($other, $user->refresh()->AvatarUrl);
        $this->assertSame('jpg', $public->get($other));
        $public->assertMissing($first);

        $external = 'https://cdn.example.test/picture.png';
        $this->withHeaders($headers)->putJson('/api/v1/me', ['avatar_url' => $external])->assertOk();
        $this->assertSame($external, $user->refresh()->AvatarUrl);
        $public->assertMissing($other);
    }

    public function test_delayed_clear_cannot_delete_a_same_extension_replacement(): void
    {
        $public = Storage::fake('public');
        [$headers, $user] = $this->makeUser('same-extension@example.com');
        $old = "avatars/{$user->id}/avatar.jpg";
        $public->put($old, 'previous');
        $user->update(['AvatarUrl' => $old]);
        $pending = \Illuminate\Http\Request::create('/api/v1/me', 'PUT', ['avatar_url' => null]);
        $pending->attributes->set('auth_user', clone $user);

        $this->withHeaders($headers)->post('/api/v1/me/avatar', [
            'avatar' => UploadedFile::fake()->image('avatar.jpg', 40, 40),
        ])->assertOk();
        $new = $user->refresh()->AvatarUrl;
        $bytes = $public->get($new);
        $response = app(\App\Http\Controllers\AuthController::class)->updateMe($pending);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertNotSame($old, $new);
        $this->assertSame($new, $user->refresh()->AvatarUrl);
        $this->assertNotEmpty($bytes);
        $this->assertSame($bytes, $public->get($new));
        $public->assertMissing($old);
    }

    public function test_same_extension_upload_veto_leaves_only_the_original_bytes(): void
    {
        $public = Storage::fake('public');
        [$headers, $user] = $this->makeUser('veto-jpg@example.com');
        $old = "avatars/{$user->id}/avatar.jpg";
        $public->put($old, 'prior');
        $user->update(['AvatarUrl' => $old]);
        User::saving(fn (User $model) => $model->getKey() !== $user->getKey());

        $this->withHeaders($headers)->post('/api/v1/me/avatar', [
            'avatar' => UploadedFile::fake()->image('avatar.jpg', 32, 32),
        ])->assertStatus(500);
        $this->assertSame($old, $user->refresh()->AvatarUrl);
        $this->assertTrue($public->get($old) === 'prior');
        $this->assertSame([$old], $public->allFiles('avatars'));
    }

    public function test_equivalent_avatar_paths_cannot_retire_the_active_file(): void
    {
        $public = Storage::fake('public');
        Storage::fake('local');
        [$headers, $user] = $this->makeUser('canonical@example.com');
        $old = "avatars/{$user->id}/avatar.jpg";
        $public->put($old, 'prior');
        $user->update(['AvatarUrl' => $old]);
        foreach (['./', '/', '%2E/', '%2F'] as $alias) {
            $url = "/storage/avatars/{$user->id}/{$alias}avatar.jpg?v=1";
            $this->withHeaders($headers)->putJson('/api/v1/me', ['avatar_url' => $url])->assertOk();
            $this->assertSame('prior', $public->get($old));
            $this->assertSame($old, PublicAvatarUrl::storedPath($user->refresh()->AvatarUrl));
        }
        foreach (['%2e%2e/', '%5C', '%00'] as $bad) {
            $url = "/storage/avatars/{$user->id}/{$bad}avatar.jpg";
            $this->withHeaders($headers)->putJson('/api/v1/me', ['avatar_url' => $url])->assertStatus(409);
            $this->assertSame('prior', $public->get($old));
            $this->assertSame($old, $user->refresh()->AvatarUrl);
        }
        // Pre-existing references also need to survive the scheduler.
        $user->update(['AvatarUrl' => "/storage/avatars/{$user->id}//./avatar.jpg"]);
        $this->artisan('privacy:prune-logs')->assertSuccessful();
        $this->assertSame('prior', $public->get($old));
    }

    /** @return array{0: array<string, string>, 1: User} */
    private function makeUser(string $email): array
    {
        $user = User::create([
            'LoginName' => $email,
            'Name' => '隱私測試',
            'PSW' => password_hash('ValidPass!123', PASSWORD_BCRYPT),
            'type' => 'T',
            'phone' => '0900000099',
        ]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 0, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return [['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'], $user];
    }
}
