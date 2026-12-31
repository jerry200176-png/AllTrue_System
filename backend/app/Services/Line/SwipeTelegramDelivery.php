<?php

namespace App\Services\Line;

use App\Models\{Campus, Guardian, SecurityAuditEvent, Student, StudentGuardian, StudentLineBinding, StudentSignIn};
use App\Services\ParentBinding\VerifiedTelegramRecipients;
use App\Support\LineNotifySettings;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{Cache, DB, Http, Log};
use Throwable;

/** Both the reader and the separate photo request must omit parents routed to a private Telegram chat. */
final class SwipeTelegramDelivery
{
    /** @return Collection<int, StudentLineBinding> */
    public function route(Student $student, Campus $campus, ?StudentSignIn $record, ?string $action = null): Collection
    {
        $campusId = (int) $campus->getKey();
        $studentId = (int) $student->getKey();
        $settings = LineNotifySettings::get($campusId);
        $line = $settings['swipe'] ? app(ParentLinePush::class)->bindings($studentId, $campusId) : collect();
        if ((int) $student->CampusID !== $campusId) {
            return $line;
        }

        $omit = [];
        try {
            $targets = $settings['swipe_telegram'] ? $this->targets($campus, $studentId) : [];
            foreach ($targets as $row) {
                $omit[] = SecurityAuditEvent::ref('swipe_line', $row['line_user_id']);
            }
            if ($settings['swipe_telegram'] && $line->isNotEmpty()) {
                $line = $this->activeBindings($line, $campusId, $studentId);
            }
            if ($record && (int) $record->CampusID === $campusId && (int) $record->StudentID === $studentId) {
                $event = $record->SignOutDT ? 'sign_out' : 'sign_in';
                $key = "swipe:telegram:{$campusId}:{$studentId}:{$event}";
                if ($targets && $action === $event) {
                    DB::afterCommit(fn () => $this->schedule($key, $record, $event, $targets, $omit));
                } elseif ($action === null || $action === 'duplicate_ignored') {
                    // A photo can arrive after a setting or binding change.
                    $last = Cache::get($key);
                    if (($last['record'] ?? null) === (int) $record->id) {
                        $omit = array_merge($omit, $last['omit']);
                    }
                }
            }
        } catch (Throwable $e) {
            $this->failed($e);
            return collect();
        }

        return !$omit ? $line : $line->reject(fn ($b) => in_array(SecurityAuditEvent::ref('swipe_line', $b->line_user_id), $omit, true));
    }

    /** @param Collection<int, StudentLineBinding> $line
     *  @return Collection<int, StudentLineBinding>
     */
    private function activeBindings(Collection $line, int $campusId, int $studentId): Collection
    {
        // A revoked guardian's stale binding must not become a fallback. Keep verified LINE-only families.
        $guardians = Guardian::whereIn('line_user_id', $line->pluck('line_user_id'))
            ->with(['studentGuardians' => fn ($q) => $q->where('student_id', $studentId)])
            ->get()->keyBy(fn ($g) => strtolower((string) $g->line_user_id));

        return $line->filter(function ($binding) use ($guardians, $campusId) {
            $guardian = $guardians->get(strtolower((string) $binding->line_user_id));
            if (!$guardian) return true;
            $link = $guardian->studentGuardians->first();

            return $guardian->line_user_id === $binding->line_user_id && $link instanceof StudentGuardian
                && $link->isAccessGranted() && !$link->revoked_at && (int) $link->campus_id === $campusId
                && ($link->student_line_binding_id === null || (int) $link->student_line_binding_id === (int) $binding->getKey());
        });
    }

    private function schedule(string $key, StudentSignIn $record, string $event, array $targets, array $omit): void
    {
        try {
            // Keep at most two short-lived receipts per student. No raw chat or LINE identifiers in the cache.
            $claimed = Cache::lock($key . ':lock', 5)->get(function () use ($key, $record, $omit) {
                if ((Cache::get($key)['record'] ?? null) === (int) $record->id) return false;
                return Cache::put($key, ['record' => (int) $record->id, 'omit' => $omit], 300);
            });
            if (!$claimed) return;

            $pending = fn () => $this->deliver($record, $event, $targets);
            app()->terminating(static function () use (&$pending) {
                $send = $pending;
                $pending = null; // A reused application must not replay this event.
                if ($send) $send();
            });
        } catch (Throwable $e) {
            $this->failed($e);
        }
    }

    private function targets(Campus $campus, int $studentId): array
    {
        if (!LineNotifySettings::telegramReady($campus)) {
            return [];
        }
        $targets = [];
        foreach (app(VerifiedTelegramRecipients::class)->forStudent($studentId, (int) $campus->getKey()) as $row) {
            $row['bot'] = SecurityAuditEvent::ref('swipe_bot', (string) $campus->TelegramToken);
            $targets[$row['line_user_id']] ??= $row;
        }
        return $targets;
    }

    private function deliver(StudentSignIn $original, string $event, array $targets): void
    {
        $campusId = (int) $original->CampusID;
        $studentId = (int) $original->StudentID;
        $field = $event === 'sign_in' ? 'SignInDT' : 'SignOutDT';
        $label = $event === 'sign_in' ? '到班' : '離班';
        foreach ($targets as $line => $expected) {
            try {
                $record = $original->fresh();
                $campus = Campus::find($campusId);
                if (!$record || $record->VoidedAt || (int) $record->CampusID !== $campusId
                    || (int) $record->StudentID !== $studentId || (string) $record->$field !== (string) $original->$field
                    || !$campus || !LineNotifySettings::enabled($campusId, 'swipe_telegram')) {
                    return;
                }
                $name = Student::whereKey($studentId)->where('CampusID', $campusId)->where('enable', 1)->value('name');
                if (!$name || ($this->targets($campus, $studentId)[$line] ?? null) !== $expected) {
                    continue;
                }
                $at = Carbon::parse($record->$field)->format('H:i');
                $text = "【{$campus->name}】{$name} 已於 {$at} {$label}";
                $this->send($campus, $studentId, $event, $expected, $text);
            } catch (Throwable $e) {
                $this->failed($e);
            }
        }
    }

    private function send(Campus $campus, int $studentId, string $event, array $target, string $text): void
    {
        $outcome = 'unknown';
        try {
            $token = trim((string) $campus->TelegramToken);
            $response = Http::withoutRedirecting()->connectTimeout(2)->timeout(4)
                ->post("https://api.telegram.org/bot{$token}/sendMessage", [
                    'chat_id' => $target['chat_id'], 'text' => $text, 'protect_content' => true,
                    'link_preview_options' => ['is_disabled' => true],
                ]);
            if ($response->successful() && $response->json('ok') === true) {
                $outcome = 'success';
            } elseif ($response->clientError() || $response->json('ok') === false) {
                $outcome = 'failure';
            }
        } catch (Throwable) {
            // The exception may contain bot credentials. An ambiguous result is never replayed on either channel.
        }
        SecurityAuditEvent::append('notification.delivery', $outcome, [
            'campus_id' => $campus->getKey(), 'subject_type' => 'student', 'subject_id' => $studentId,
            'binding_id' => 'telegram:' . $target['link_id'],
        ], [
            'method' => 'telegram_push', 'notification_type' => 'swipe_' . $event, 'binding_verified' => true,
            'delivery_status' => match ($outcome) { 'success' => 'delivered', 'failure' => 'failed', default => 'unknown' },
        ]);
    }

    private function failed(Throwable $error): void
    {
        Log::warning('swipe.telegram.unavailable', ['error_class' => $error::class]);
    }
}
