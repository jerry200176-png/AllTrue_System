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
use Illuminate\Foundation\Testing\RefreshDatabase;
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
