<?php

namespace App\Services\ParentBinding;

use App\Helpers\FeatureFlag;
use App\Models\BindingRequest;
use App\Models\Guardian;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentLineBinding;
use App\Support\StudentContactPhone;
use App\Support\Utf8mb3SearchSanitizer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * PB-06 (#1442): the parent fills in the child's name, their relationship and their phone; the campus approves.
 * Nothing the parent typed is proof. An approval therefore opens exactly one student, like the one-time QR, and the
 * typed phone never links this LINE account to another child.
 */
final class BindingRequestService
{
    public const FLAG = 'parent_binding_requests';
    public const RELATIONSHIPS = ['mother', 'father', 'other'];
    public const PENDING_CAP = 5;
    public const REVIEW_CAP = 50;

    private const TICKET_DAYS = 7;

    /** Verdicts a batch may approve. Everything else needs a person to confirm that one request. */
    private const READY = ['phone_match', 'phone_new'];

    public function __construct(private readonly LineSubjectAccessLock $lock, private readonly LineBindingWriter $writer) {}

    public static function enabled(int $campusId): bool
    {
        // The code is served shortly before the migration runs.
        return FeatureFlag::enabled(self::FLAG, $campusId) && Schema::hasTable('binding_requests');
    }

    /** Sent only inside the parent's own LINE chat: whoever opens it acts for that LINE account at that campus. */
    public function ticket(int $campusId, string $lineUserId): string
    {
        $plain = json_encode(['p' => 'bind', 'c' => $campusId, 'u' => $lineUserId, 'e' => now()->addDays(self::TICKET_DAYS)->getTimestamp()], JSON_THROW_ON_ERROR);

        return rtrim(strtr(Crypt::encryptString($plain), '+/', '-_'), '=');
    }

    /** @return array{campus_id:int,line_user_id:string}|null */
    public function readTicket(string $ticket): ?array
    {
        try {
            $data = json_decode(Crypt::decryptString(strtr($ticket, '-_', '+/')), true, 4, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($data) || ($data['p'] ?? null) !== 'bind' || !is_int($data['c'] ?? null) || !is_string($data['u'] ?? null)
            || $data['u'] === '' || (int) ($data['e'] ?? 0) < now()->getTimestamp() || !self::enabled($data['c'])) {
            return null;
        }

        return ['campus_id' => $data['c'], 'line_user_id' => $data['u']];
    }

    /** @return Collection<int, BindingRequest> what this LINE account asked for here; only what the parent typed */
    public function mine(int $campusId, string $lineUserId): Collection
    {
        return BindingRequest::query()->where('campus_id', $campusId)->where('line_user_id', $lineUserId)
            ->orderByDesc('id')->limit(10)->get();
    }

    /** False when this LINE account already has PENDING_CAP requests waiting. Sending the same name again corrects the first. */
    public function submit(int $campusId, string $lineUserId, string $name, string $relationship, string $phone): bool
    {
        return $this->lock->withLock($lineUserId, function () use ($campusId, $lineUserId, $name, $relationship, $phone) {
            $pending = BindingRequest::query()->where('campus_id', $campusId)->where('line_user_id', $lineUserId)
                ->where('status', BindingRequest::PENDING);
            // Conditional on still pending: a review that lands in between is not reopened or changed.
            if ((clone $pending)->where('claimed_name', $name)->exists()) {
                (clone $pending)->where('claimed_name', $name)->update(['relationship' => $relationship, 'phone' => $phone, 'updated_at' => now()]);

                return true;
            }
            if ($pending->count() >= self::PENDING_CAP) {
                return false;
            }
            BindingRequest::query()->create([
                'campus_id' => $campusId, 'line_user_id' => $lineUserId, 'claimed_name' => $name,
                'relationship' => $relationship, 'phone' => $phone, 'status' => BindingRequest::PENDING,
            ]);

            return true;
        });
    }

    public function pendingCount(int $campusId): int
    {
        return self::enabled($campusId)
            ? BindingRequest::query()->where('campus_id', $campusId)->where('status', BindingRequest::PENDING)->count() : 0;
    }

    /** @return list<array<string,mixed>> oldest first */
    public function pending(int $campusId): array
    {
        return BindingRequest::query()->where('campus_id', $campusId)->where('status', BindingRequest::PENDING)
            ->orderBy('id')->limit(200)->get()->map(function (BindingRequest $r) use ($campusId) {
                $same = $this->sameName($campusId, $r->claimed_name);
                $verdict = $this->verdict($r, $same);

                return [
                    'id' => (int) $r->id,
                    'claimed_name' => $r->claimed_name,
                    'relationship' => $r->relationship,
                    'phone' => $r->phone,
                    'created_at' => $r->created_at?->toIso8601String(),
                    'check' => $verdict,
                    'ready' => in_array($verdict, self::READY, true),
                    'candidates' => $same->map(fn (Student $s) => [
                        'id' => (int) $s->id, 'name' => $s->name, 'school' => (string) $s->SchoolName, 'grade_id' => (int) $s->ClassID,
                    ])->values()->all(),
                ];
            })->all();
    }

    /**
     * @param int|null $studentId the student the reviewer saw; approval is refused when it is no longer the right one
     * @param bool $confirmed a person checked this one request by hand
     * @return array{result:string,request?:BindingRequest,student?:Student}
     */
    public function approve(int $campusId, int $requestId, ?int $studentId, bool $confirmed, int $actorId): array
    {
        $lineUserId = BindingRequest::query()->where('campus_id', $campusId)->whereKey($requestId)->value('line_user_id');
        if (!is_string($lineUserId)) {
            return ['result' => 'gone'];
        }

        return $this->lock->withLock($lineUserId, fn () => DB::transaction(function () use ($campusId, $requestId, $studentId, $confirmed, $actorId) {
            $request = BindingRequest::query()->where('campus_id', $campusId)->whereKey($requestId)->lockForUpdate()->first();
            if (!$request || $request->status !== BindingRequest::PENDING) {
                return ['result' => 'gone'];
            }
            $student = Student::query()->whereKey($studentId)->where('CampusID', $campusId)->where('enable', 1)->lockForUpdate()->first();
            if (!$student) {
                return ['result' => 'changed'];
            }
            // Judged again on the locked rows, never on what the screen showed.
            $same = $this->sameName($campusId, $request->claimed_name);
            if (!$confirmed && (!in_array($this->verdict($request, $same), self::READY, true) || (int) $same->first()?->id !== (int) $student->id)) {
                return ['result' => 'needs_check'];
            }

            // 'pairing_code': campus staff vouch for one parent and one child. It is not a proven phone, so siblings
            // sharing the typed number stay closed.
            $binding = $this->writer->bind($student, $request->line_user_id, 'pairing_code', 'binding_request');
            if (!StudentContactPhone::hasUsableContactPhone($student) && !$this->phoneInUse($request->phone, (int) $student->id)) {
                $student->parent_phone = $request->phone;
                $student->save();
                app(GuardianSyncService::class)->syncPrimaryFromStudent($student);
            }
            $request->update([
                'status' => BindingRequest::APPROVED, 'student_id' => $student->id, 'binding_id' => $binding->getKey(),
                'reviewed_by' => $actorId, 'reviewed_at' => now(),
            ]);
            $this->audit($request, 'approved', $actorId, $confirmed);

            return ['result' => 'approved', 'request' => $request, 'student' => $student];
        }));
    }

    /** @return array{result:string,request?:BindingRequest} */
    public function reject(int $campusId, int $requestId, int $actorId): array
    {
        return DB::transaction(function () use ($campusId, $requestId, $actorId) {
            $request = BindingRequest::query()->where('campus_id', $campusId)->whereKey($requestId)->lockForUpdate()->first();
            if (!$request || $request->status !== BindingRequest::PENDING) {
                return ['result' => 'gone'];
            }
            $request->update(['status' => BindingRequest::REJECTED, 'reviewed_by' => $actorId, 'reviewed_at' => now()]);
            $this->audit($request, 'rejected', $actorId, true);

            return ['result' => 'rejected', 'request' => $request];
        });
    }

    /** @return Collection<int, Student> */
    private function sameName(int $campusId, string $name): Collection
    {
        // A 4-byte character can never be in the 3-byte name column and makes MySQL fail (#5572).
        return Utf8mb3SearchSanitizer::hasFourByte($name) ? collect()
            : Student::query()->whereRaw('TRIM(name) = ?', [$name])->where('CampusID', $campusId)->where('enable', 1)->orderBy('id')->get();
    }

    /** @param Collection<int, Student> $same */
    private function verdict(BindingRequest $request, Collection $same): string
    {
        if ($same->count() !== 1) {
            return $same->isEmpty() ? 'not_found' : 'same_name';
        }
        /** @var Student $student */
        $student = $same->first();
        if (StudentContactPhone::matchesNormalizedInput($student, $request->phone)) {
            return 'phone_match';
        }
        if (StudentContactPhone::hasUsableContactPhone($student)) {
            return 'phone_differs';
        }
        if (StudentLineBinding::query()->verified()->where('student_id', $student->id)->where('line_user_id', '!=', $request->line_user_id)->exists()) {
            return 'has_parent';
        }

        return $this->phoneInUse($request->phone, (int) $student->id) ? 'phone_shared' : 'phone_new';
    }

    /** Any campus: a number that already identifies another family must not be given to this student automatically. */
    private function phoneInUse(string $phone, int $exceptStudentId): bool
    {
        $phone = Guardian::normalizePhone($phone);

        return Student::query()->where('id', '!=', $exceptStudentId)
            ->where(fn ($q) => $q->whereRaw("REGEXP_REPLACE(COALESCE(parent_phone, ''), '[^0-9]', '') = ?", [$phone])
                ->orWhereRaw("REGEXP_REPLACE(COALESCE(Phone, ''), '[^0-9]', '') = ?", [$phone]))->exists()
            || (GuardianSyncService::dualWriteEnabled() && Guardian::query()->where('phone_normalized', $phone)->exists());
    }

    private function audit(BindingRequest $request, string $outcome, int $actorId, bool $confirmed): void
    {
        SecurityAuditEvent::append('line.binding_request.reviewed', $outcome, [
            'campus_id' => $request->campus_id, 'actor_id' => $actorId, 'binding_id' => $request->binding_id,
            'subject_type' => 'student', 'subject_id' => $request->student_id,
        ], ['method' => $confirmed ? 'one_by_one' : 'batch']);
        Log::info('line.binding_request.reviewed', ['id' => $request->id, 'campus_id' => $request->campus_id, 'outcome' => $outcome]);
    }
}
