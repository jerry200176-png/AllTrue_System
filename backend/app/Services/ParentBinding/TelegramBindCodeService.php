<?php

namespace App\Services\ParentBinding;

use App\Models\ParentSession;
use App\Models\Student;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** #1139 / AT#6818. The code proves one guardian relationship to the session's student, including read-only (#5012). */
final class TelegramBindCodeService
{
    public const TTL_MINUTES = 10;

    public function __construct(
        private readonly VerifiedTelegramRecipients $recipients,
        private readonly LineSubjectAccessLock $lineLocks,
    ) {
    }

    private static function key(string $code): string
    {
        return 'tg_bind_code:' . hash('sha256', strtolower(trim($code)));
    }

    /** @return array{code: string, expires_in: int}|null */
    public function issueForSession(ParentSession $session): ?array
    {
        $line = (string) $session->getAttribute('line_user_id');
        if (!preg_match('/\AU[0-9a-fA-F]{32}\z/', $line) || !config('app.key')) {
            return null;
        }

        $row = $this->recipients->eligible((int) $session->StudentID)->where('g.line_user_id', $line)->first();
        if (!$row || $row->getAttribute('line_user_id') !== $line
            || ($row->getAttribute('bound_line_user_id') ?? $line) !== $line) {
            return null;
        }

        $code = bin2hex(random_bytes(5));
        Cache::put(self::key($code), [
            'student' => $row->id, 'campus' => (int) $row->CampusID, 'session' => $session->getKey(),
            'link' => $row->getAttribute('link_id'), 'digest' => $this->recipients->codeDigest($row),
        ], now()->addMinutes(self::TTL_MINUTES));

        return ['code' => $code, 'expires_in' => self::TTL_MINUTES * 60];
    }

    /** Consume a code without binding a chat. */
    public function redeem(string $code, int $campusId): ?Student
    {
        return $this->redeemAndBind($code, $campusId, null)['student'] ?? null;
    }

    /** @return array{student: Student, outcome: string}|null */
    public function redeemAndBind(string $code, int $campusId, ?string $privateChat): ?array
    {
        // Consume even on failed rechecks. Codes issued before the identity snapshot was added must be reissued.
        $p = Cache::lock(self::key($code) . ':lock', 5)->block(5, fn () => Cache::pull(self::key($code)));
        if (!is_array($p) || !isset($p['digest'], $p['session']) || (int) $p['campus'] !== $campusId
            || !config('app.key') || ($privateChat !== null && !VerifiedTelegramRecipients::validChat($privateChat))) {
            return null;
        }

        // #4335. Serialize with LINE unbind and guardian changes through commit, then release before any bot reply.
        $line = ParentSession::query()->whereKey($p['session'])->where('StudentID', $p['student'])
            ->where('ExpiresAt', '>', now())->value('line_user_id');
        if (!is_string($line) || $line === '') {
            return null;
        }

        return $this->lineLocks->withLock($line, fn () => DB::transaction(function () use ($p, $campusId, $privateChat, $line) {
            $row = $this->recipients->eligible((int) $p['student'])->where('Student.CampusID', $campusId)
                ->where('sg.id', $p['link'])->lockForUpdate()->first();
            if (!$row || !hash_equals($p['digest'], $this->recipients->codeDigest($row))) {
                return null;
            }
            $session = ParentSession::query()->where('StudentID', $row->id)->where('ExpiresAt', '>', now())
                ->lockForUpdate()->find($p['session']);
            if (!$session || $session->getAttribute('line_user_id') !== $line || $row->getAttribute('line_user_id') !== $line) {
                return null;
            }

            $outcome = $privateChat === null ? 'consumed' : $this->bind($row, $privateChat);

            return ['student' => $row, 'outcome' => $outcome];
        }, 3));
    }

    private function bind(Student $student, string $chat): string
    {
        $free = null;
        foreach (VerifiedTelegramRecipients::SLOTS as $slot => $column) {
            $current = (string) $student->getAttribute($column);
            if ($current === $chat) {
                // Reverify in place even if all slots are occupied or an earlier slot is empty.
                return $this->recipients->record($student, $slot) ? 'reverified' : 'existing';
            }
            if ($current === '' && $free === null) {
                $free = $slot;
            }
        }

        if ($free === null) {
            return 'full';
        }

        $student->setAttribute(VerifiedTelegramRecipients::SLOTS[$free], $chat);
        $student->MDT = now();
        $student->saveOrFail();
        $this->recipients->record($student, $free);

        return 'bound';
    }
}
