<?php

namespace App\Services\ParentBinding;

use App\Helpers\FeatureFlag;
use App\Models\PairingCredential;
use App\Models\Student;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * PB-05 (#1441): one-time LINE pairing codes. The raw code exists only in the issuing response (inside the chat link);
 * the table keeps sha256(code). Consume is one conditional UPDATE, so a replay or a race binds at most once.
 */
class LinePairingService
{
    public const FLAG = 'parent_binding_pairing';
    public const TTL_HOURS = [24, 72, 168];
    public const ACTIVE_CAP = 4;

    /** UI hints only. The existing director endpoint rechecks authorization, campus and flag on issuance. */
    public static function canOffer(Student $student): bool
    {
        return (int) $student->CampusID > 0 && (bool) $student->enable
            && FeatureFlag::enabled(self::FLAG, (int) $student->CampusID);
    }

    /** @return array{line_pairing_student?: array{id: int, branch_id: int}} */
    public static function slipEntry(Student $student, int $bound): array
    {
        if ($bound !== 0 || !self::canOffer($student)) {
            return [];
        }

        return ['line_pairing_student' => ['id' => (int) $student->getKey(), 'branch_id' => (int) $student->CampusID]];
    }

    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    private static function hash(string $code): string
    {
        return hash('sha256', strtoupper(trim($code)));
    }

    private function active(int $studentId, int $campusId)
    {
        return PairingCredential::where('student_id', $studentId)->where('campus_id', $campusId)
            ->whereNull('used_at')->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    /** @return array{id: int, code: string, expires_at: \Illuminate\Support\Carbon}|null null when the student already has ACTIVE_CAP active codes */
    public function issue(Student $student, int $campusId, ?int $actorId, int $ttlHours): ?array
    {
        return DB::transaction(function () use ($student, $campusId, $actorId, $ttlHours) {
            // The student row lock serialises concurrent issues so the cap cannot be beaten by a race.
            // A director can work at both campuses. A stale screen is not permission to issue at the new one.
            $current = Student::whereKey($student->getKey())->lockForUpdate()->first();
            if (!$current || !$current->enable || (int) $current->CampusID !== $campusId) {
                abort(409, 'Student changed. Reload before issuing a pairing code.');
            }
            if ($this->active((int) $student->getKey(), $campusId)->count() >= self::ACTIVE_CAP) {
                return null;
            }
            $code = '';
            foreach (str_split(random_bytes(16)) as $byte) {
                $code .= self::ALPHABET[ord($byte) & 31]; // 256 % 32 == 0: no modulo bias
            }
            $row = PairingCredential::create([
                'student_id' => $student->getKey(),
                'campus_id' => $campusId,
                'token_hash' => self::hash($code),
                'expires_at' => now()->addHours($ttlHours),
                'created_by' => $actorId,
            ]);

            return ['id' => (int) $row->id, 'code' => $code, 'expires_at' => $row->expires_at];
        });
    }

    public function listActive(int $studentId, int $campusId)
    {
        return $this->active($studentId, $campusId)->orderBy('id')->get(['id', 'created_at', 'expires_at']);
    }

    public function revoke(int $id, int $studentId, int $campusId, ?int $actorId): bool
    {
        return $this->active($studentId, $campusId)->where('id', $id)
            ->update(['revoked_at' => now(), 'revoked_by' => $actorId]) === 1;
    }

    public function find(string $code, int $campusId): ?PairingCredential
    {
        return PairingCredential::where('token_hash', self::hash($code))->where('campus_id', $campusId)
            ->whereNull('used_at')->whereNull('revoked_at')->where('expires_at', '>', now())->first();
    }

    public function consume(PairingCredential $credential, int $bindingId): bool
    {
        return PairingCredential::where('id', $credential->id)
            ->whereNull('used_at')->whereNull('revoked_at')->where('expires_at', '>', now())
            ->update(['used_at' => now(), 'binding_id' => $bindingId]) === 1;
    }

    /** The bot's LINE basic id, cached per campus; a failed lookup is not cached. */
    public function basicId(object $campus): ?string
    {
        $token = (string) ($campus->messaging_channel_token ?? '');
        if ($token === '') {
            return null;
        }
        $key = 'line_basic_id:' . $campus->id;
        $id = Cache::get($key);
        if (!is_string($id) || $id === '') {
            try {
                $res = Http::withToken($token)->timeout(10)->get('https://api.line.me/v2/bot/info');
                $id = $res->successful() ? $res->json('basicId') : null;
            } catch (\Throwable $e) {
                $id = null;
            }
            if (!is_string($id) || $id === '') {
                Log::warning('line.pairing_code.bot_info_unavailable', ['campus_id' => $campus->id, 'error_class' => isset($e) ? $e::class : null]);

                return null;
            }
            Cache::put($key, $id, now()->addDay());
        }

        return $id;
    }

    /** Link that opens the campus's LINE chat with the message already typed; null when the bot id is unknown. */
    public function linkFor(object $campus, string $code): ?string
    {
        $basicId = $this->basicId($campus);

        return $basicId === null ? null
            : 'https://line.me/R/oaMessage/' . rawurlencode($basicId) . '/?' . rawurlencode('綁定碼 ' . $code);
    }
}
