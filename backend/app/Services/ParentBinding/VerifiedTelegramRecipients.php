<?php

namespace App\Services\ParentBinding;

use App\Models\Student;
use App\Models\StudentGuardian;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** AT#6818. Telegram slots also hold name-based and imported chats. Only a private bind-code exchange proves their owner. */
class VerifiedTelegramRecipients
{
    public const SLOTS = ['TelegramID', 'TelegramID1', 'TelegramID2'];
    private const TABLE = 'student_telegram_binding_proofs';

    public static function available(): bool
    {
        return config('app.key') && Schema::hasTable(self::TABLE);
    }

    /** @return list<array{chat_id:string,line_user_id:string,guardian_id:int,link_id:int}> */
    public function forStudent(int $studentId, int $campusId): array
    {
        if ($studentId <= 0 || $campusId <= 0 || !self::available()) {
            return [];
        }

        // Read the slot and its current authorization together. Never mint a proof from a lookup.
        $rows = $this->eligible($studentId)
            ->where('Student.CampusID', $campusId)
            ->join(self::TABLE . ' as proof', function ($join) {
                $join->on('proof.student_id', 'Student.id')->on('proof.campus_id', 'Student.CampusID')
                    ->on('proof.link_id', 'sg.id')->on('proof.guardian_id', 'sg.guardian_id');
            })
            ->whereNull('proof.revoked_at')->where('proof.verified_at', '<=', now())
            ->addSelect(['proof.slot', 'proof.recipient_hmac'])->orderBy('proof.slot')->get();

        $recipients = [];
        foreach ($rows as $row) {
            $slot = (int) $row->getAttribute('slot');
            if (!isset(self::SLOTS[$slot])) {
                continue;
            }
            $chat = (string) $row->getAttribute(self::SLOTS[$slot]);
            if (!self::validChat($chat) || !hash_equals($this->digest($row, ['private', $slot, $chat]), (string) $row->getAttribute('recipient_hmac'))) {
                continue;
            }
            $recipients[$chat] ??= [
                'chat_id' => $chat,
                'line_user_id' => (string) $row->getAttribute('line_user_id'),
                'guardian_id' => (int) $row->getAttribute('guardian_id'),
                'link_id' => (int) $row->getAttribute('link_id'),
            ];
        }

        return array_values($recipients);
    }

    public static function validChat(string $chat): bool
    {
        return preg_match('/\A[1-9][0-9]{0,15}\z/', $chat) === 1 && (int) $chat < (1 << 52);
    }

    /**
     * @internal Shared by code issuance, redemption and delivery.
     * @return Builder<Student>
     */
    public function eligible(int $studentId): Builder
    {
        return Student::query()->where('Student.id', $studentId)->where('Student.enable', 1)->where('Student.CampusID', '>', 0)
            ->join('student_guardians as sg', function ($join) {
                $join->on('sg.student_id', 'Student.id')->on('sg.campus_id', 'Student.CampusID');
            })
            ->join('guardians as g', 'g.id', 'sg.guardian_id')
            ->leftJoin('student_line_bindings as slb', function ($join) {
                $join->on('slb.id', 'sg.student_line_binding_id')->on('slb.student_id', 'sg.student_id')
                    ->on('slb.campus_id', 'sg.campus_id')->on('slb.line_user_id', 'g.line_user_id');
            })
            ->whereIn('sg.status', [StudentGuardian::STATUS_ACTIVE, StudentGuardian::STATUS_READ_ONLY])
            ->whereNull('sg.revoked_at')->where('sg.notify_tuition', true)
            ->where(function ($q) {
                // Staff-created guardians can have no separate LINE binding. LINE/QR links must still point to theirs.
                $q->whereNotNull('slb.verified_at')->orWhere(fn ($legacy) => $legacy
                    ->whereNull('sg.student_line_binding_id')
                    ->whereNotIn('sg.source', [StudentGuardian::SOURCE_LINE_BINDING, StudentGuardian::SOURCE_PAIRING_QR]));
            })
            ->select([
                'Student.id', 'Student.name', 'Student.CampusID', 'Student.TelegramID', 'Student.TelegramID1', 'Student.TelegramID2',
                'sg.id as link_id', 'sg.guardian_id', 'g.line_user_id', 'sg.student_line_binding_id',
                'slb.verified_at as line_verified_at', 'slb.line_user_id as bound_line_user_id',
            ]);
    }

    /** @internal A code issued before an unbind or identity change must not restore the old binding. */
    public function codeDigest(Student $row): string
    {
        $last = Schema::hasTable(self::TABLE)
            ? DB::table(self::TABLE)->where('student_id', $row->id)->where('campus_id', $row->CampusID)->max('id')
            : null;

        return $this->digest($row, ['code', $row->TelegramID, $row->TelegramID1, $row->TelegramID2, (int) $last]);
    }

    private function digest(Student $row, array $context): string
    {
        return hash_hmac('sha256', json_encode([
            'telegram-bind-v1', (int) $row->id, (int) $row->CampusID, (int) $row->getAttribute('link_id'),
            (int) $row->getAttribute('guardian_id'), $row->getAttribute('line_user_id'),
            $row->getAttribute('student_line_binding_id'), $row->getAttribute('line_verified_at'),
            $row->getAttribute('bound_line_user_id'), $context,
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /** @internal Called only under the student lock after consuming a verified guardian's code. */
    public function record(Student $row, int $slot): bool
    {
        if (!Schema::hasTable(self::TABLE)) {
            return false;
        }

        $chat = (string) $row->getAttribute(self::SLOTS[$slot]);
        $this->revokeSlot($row, $slot);
        DB::table(self::TABLE)->insert([
            'student_id' => $row->id, 'campus_id' => $row->CampusID, 'slot' => $slot,
            'guardian_id' => $row->getAttribute('guardian_id'), 'link_id' => $row->getAttribute('link_id'),
            'recipient_hmac' => $this->digest($row, ['private', $slot, $chat]), 'verified_at' => now(),
        ]);

        return true;
    }

    public function revokeSlot(Student $student, int $slot): void
    {
        if (Schema::hasTable(self::TABLE)) {
            DB::table(self::TABLE)->where('student_id', $student->id)->where('campus_id', $student->CampusID)
                ->where('slot', $slot)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        }
    }

    public function revokeLink(StudentGuardian $link): void
    {
        if (Schema::hasTable(self::TABLE)) {
            DB::table(self::TABLE)->where('student_id', $link->student_id)->where('link_id', $link->getKey())
                ->whereNull('revoked_at')->update(['revoked_at' => now()]);
        }
    }
}
