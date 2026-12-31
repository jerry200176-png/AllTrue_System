<?php

namespace App\Services\ParentBinding;

use App\Helpers\FeatureFlag;
use App\Models\BindingRequest;
use App\Models\Guardian;
use App\Models\ParentSession;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\StudentLineBinding;
use App\Support\StudentContactPhone;
use App\Support\Utf8mb3SearchSanitizer;
use Illuminate\Support\Collection;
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
    public const PENDING_CAP = 5;
    public const REVIEW_CAP = 50;

    /** Verdicts a batch may approve. Everything else needs a person to confirm that one request. */
    private const READY = ['phone_match', 'phone_new'];

    public function __construct(private readonly LineSubjectAccessLock $lock, private readonly LineBindingWriter $writer) {}

    public static function enabled(int $campusId): bool
    {
        // The code is served shortly before the migration runs.
        return FeatureFlag::enabled(self::FLAG, $campusId) && Schema::hasTable('binding_requests');
    }

    /**
     * $lineUserId comes from LINE's signed event, never from a link or a form: whoever sent the message is who gets bound.
     * Naming the same child again replaces the waiting request with a new id, so an approval of the old one finds nothing.
     *
     * @return bool false when this LINE account already has PENDING_CAP requests waiting
     */
    public function submit(int $campusId, string $lineUserId, string $name, string $relationship, string $phone): bool
    {
        return $this->lock->withLock($lineUserId, fn () => DB::transaction(function () use ($campusId, $lineUserId, $name, $relationship, $phone) {
            $pending = BindingRequest::query()->where('campus_id', $campusId)->where('line_user_id', $lineUserId)
                ->where('status', BindingRequest::PENDING);
            (clone $pending)->where('claimed_name', $name)->delete();
            if ($pending->count() >= self::PENDING_CAP) {
                return false;
            }
            BindingRequest::query()->create([
                'campus_id' => $campusId, 'line_user_id' => $lineUserId, 'claimed_name' => $name,
                'relationship' => $relationship, 'phone' => $phone, 'status' => BindingRequest::PENDING,
            ]);

            return true;
        }));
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
                $request->phone_saved = true;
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

    /**
     * Unbinding also takes off the phone this parent's approval put on the student; name + phone would let them straight
     * back in. A phone staff typed or changed since stays. Call inside the transaction that removes the binding.
     */
    public function forgetSavedPhone(int $studentId, string $lineUserId): void
    {
        if (!Schema::hasTable('binding_requests')) {
            return;
        }
        $saved = BindingRequest::query()->where('student_id', $studentId)->where('line_user_id', $lineUserId)->where('phone_saved', true);
        $phones = (clone $saved)->pluck('phone')->all();
        $student = $phones === [] ? null : Student::query()->whereKey($studentId)->lockForUpdate()->first();
        if ($student && in_array(Guardian::normalizePhone($student->parent_phone), $phones, true)) {
            $phone = Guardian::normalizePhone($student->parent_phone);
            if (GuardianSyncService::dualWriteEnabled()) {
                StudentGuardian::query()->where('student_id', $studentId)->where('source', StudentGuardian::SOURCE_LEGACY_PHONE)
                    ->where('status', '!=', StudentGuardian::STATUS_REVOKED)
                    ->whereHas('guardian', fn ($g) => $g->where('phone_normalized', $phone))->get()
                    ->each(fn (StudentGuardian $link) => app(GuardianSyncService::class)->revoke($link));
            }
            Student::query()->whereKey($studentId)->update(['parent_phone' => null]);
            // It was the student's only phone, so every phone login came from it.
            ParentSession::query()->where('StudentID', $studentId)->whereNull('line_user_id')->where('ExpiresAt', '>', now())->update(['ExpiresAt' => now()]);
        }
        $saved->update(['phone_saved' => false]);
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
        if ($this->removedBefore((int) $student->id, $request->line_user_id)) {
            return 'removed_before';
        }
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

    /** The campus took this LINE account off this child earlier, or limited it. */
    private function removedBefore(int $studentId, string $lineUserId): bool
    {
        return GuardianSyncService::dualWriteEnabled() && StudentGuardian::query()->where('student_id', $studentId)
            ->where('status', '!=', StudentGuardian::STATUS_ACTIVE)
            ->whereHas('guardian', fn ($g) => $g->where('line_user_id', $lineUserId))->exists();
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
