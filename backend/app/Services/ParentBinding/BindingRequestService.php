<?php

namespace App\Services\ParentBinding;

use App\Helpers\FeatureFlag;
use App\Models\BindingRequest;
use App\Models\Guardian;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\StudentLineBinding;
use App\Support\StudentContactPhone;
use App\Support\Utf8mb3SearchSanitizer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use SensitiveParameter;

/**
 * PB-06 (#1442): the parent fills in the child's name, their relationship and their phone; the campus approves.
 * Nothing the parent typed is proof. An approval therefore opens exactly one student, like the one-time QR, and the
 * typed phone never links this LINE account to another child and is never saved on the student: name + phone is a login.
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
    public function submit(int $campusId, string $lineUserId, string $name, string $relationship, #[SensitiveParameter] string $phone, int $sentAtMs): bool
    {
        return $this->withoutValues($campusId, fn () => $this->lock->withLock($lineUserId, fn () => DB::transaction(function () use ($campusId, $lineUserId, $name, $relationship, $phone, $sentAtMs) {
            $mine = BindingRequest::query()->where('campus_id', $campusId)->where('line_user_id', $lineUserId);
            // LINE may deliver a message twice, and late: it must not undo a correction or reopen a decided request.
            if ((clone $mine)->where('claimed_name', $name)->where('sent_at_ms', '>=', $sentAtMs)->exists()) {
                return true;
            }
            $pending = $mine->where('status', BindingRequest::PENDING);
            (clone $pending)->where('claimed_name', $name)->delete();
            if ($pending->count() >= self::PENDING_CAP) {
                return false;
            }
            BindingRequest::query()->create([
                'campus_id' => $campusId, 'line_user_id' => $lineUserId, 'claimed_name' => $name,
                'relationship' => $relationship, 'phone' => $phone, 'sent_at_ms' => $sentAtMs, 'status' => BindingRequest::PENDING,
            ]);

            return true;
        })));
    }

    public function pendingCount(int $campusId): int
    {
        return self::enabled($campusId)
            ? BindingRequest::query()->where('campus_id', $campusId)->where('status', BindingRequest::PENDING)->count() : 0;
    }

    /** @return list<array<string,mixed>> oldest first */
    public function pending(int $campusId): array
    {
        return $this->withoutValues($campusId, fn () => BindingRequest::query()->where('campus_id', $campusId)->where('status', BindingRequest::PENDING)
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
                    'candidates' => $this->choices($same),
                ];
            })->all());
    }

    /** The reviewer looks for the right child when the typed name matches nobody. @return list<array<string,mixed>> */
    public function searchStudents(int $campusId, #[SensitiveParameter] string $name): array
    {
        return $this->withoutValues($campusId, function () use ($campusId, $name) {
            $query = Student::query()->where('CampusID', $campusId)->where('enable', 1);
            Utf8mb3SearchSanitizer::applyLike($query, 'name', $name);

            return $this->choices($query->orderBy('id')->limit(20)->get());
        });
    }

    /** @param Collection<int, Student> $students @return list<array<string,mixed>> */
    private function choices(Collection $students): array
    {
        return $students->map(fn (Student $s) => [
            'id' => (int) $s->id, 'name' => $s->name, 'school' => (string) $s->SchoolName, 'grade_id' => (int) $s->ClassID,
        ])->values()->all();
    }

    /**
     * @param int|null $studentId the student the reviewer saw; approval is refused when it is no longer the right one
     * @param string $seen the verdict the reviewer saw; a different one now means they decided on something else
     * @param bool $confirmed a person checked this one request by hand
     * @return array{result:string,request?:BindingRequest,student?:Student}
     */
    public function approve(int $campusId, int $requestId, ?int $studentId, string $seen, bool $confirmed, int $actorId): array
    {
        $lineUserId = BindingRequest::query()->where('campus_id', $campusId)->whereKey($requestId)->value('line_user_id');
        if (!is_string($lineUserId)) {
            return ['result' => 'gone'];
        }

        return $this->lock->withLock($lineUserId, fn () => DB::transaction(function () use ($campusId, $requestId, $studentId, $seen, $confirmed, $actorId) {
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
            // The reviewer may have searched for another student: the warning follows the student being bound.
            $verdict = $this->removal($campusId, [(int) $student->id], $request->line_user_id) ?? $this->verdict($request, $same);
            if ($verdict !== $seen) {
                return ['result' => in_array($verdict, ['removed_before', 'confirm_person'], true) ? $verdict : 'changed'];
            }
            if (!$confirmed && (!in_array($verdict, self::READY, true) || (int) $same->first()?->id !== (int) $student->id)) {
                return ['result' => 'needs_check'];
            }

            // 'pairing_code': campus staff vouch for one parent and one child. It is not a proven phone, so siblings
            // sharing the typed number stay closed.
            $binding = $this->writer->bind($student, $request->line_user_id, 'pairing_code', 'binding_request');
            // bind() only logs when the guardian link fails. Without it the parent sees nothing: undo, and leave the request waiting.
            if (GuardianSyncService::dualWriteEnabled() && StudentGuardian::query()->where('student_id', $student->id)
                ->where('student_line_binding_id', $binding->getKey())->where('status', StudentGuardian::STATUS_ACTIVE)->doesntExist()) {
                throw new RuntimeException('binding request: guardian link missing');
            }
            $request->update([
                'status' => BindingRequest::APPROVED, 'phone' => null, 'student_id' => $student->id, 'binding_id' => $binding->getKey(),
                'reviewed_by' => $actorId, 'reviewed_at' => now(),
            ]);
            $this->audit($request, 'approved', $actorId, $confirmed);

            return ['result' => 'approved', 'request' => $request, 'student' => $student];
        }));
    }

    /** @return array{result:string,request?:BindingRequest} */
    public function reject(int $campusId, int $requestId, bool $confirmed, int $actorId): array
    {
        return DB::transaction(function () use ($campusId, $requestId, $confirmed, $actorId) {
            $request = BindingRequest::query()->where('campus_id', $campusId)->whereKey($requestId)->lockForUpdate()->first();
            if (!$request || $request->status !== BindingRequest::PENDING) {
                return ['result' => 'gone'];
            }
            $request->update(['status' => BindingRequest::REJECTED, 'phone' => null, 'reviewed_by' => $actorId, 'reviewed_at' => now()]);
            $this->audit($request, 'rejected', $actorId, $confirmed);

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
        $removal = $this->removal((int) $request->campus_id, $same->pluck('id')->map(fn ($id) => (int) $id)->all(), $request->line_user_id);
        if ($removal !== null) {
            return $removal;
        }
        if ($same->count() !== 1) {
            return $same->isEmpty() ? 'not_found' : 'same_name';
        }
        /** @var Student $student */
        $student = $same->first();
        $parents = StudentLineBinding::query()->verified()->where('student_id', $student->id)->where('line_user_id', '!=', $request->line_user_id)->pluck('campus_id');
        // One is enough, also next to one of this campus, or without a campus.
        $boundElsewhere = $parents->contains(fn ($campusId) => (int) $campusId !== (int) $request->campus_id);
        // The shared login rule also accepts a guardian another campus recorded. Clear only when this campus's own records agree.
        $phonesHere = $this->phonesHere($student, (int) $request->campus_id);
        $matchesHere = $phonesHere->contains(Guardian::normalizePhone($request->phone));
        if (StudentContactPhone::matchesNormalizedInput($student, $request->phone) !== $matchesHere) {
            return 'confirm_person';
        }
        if ($matchesHere) {
            return $boundElsewhere ? 'confirm_person' : 'phone_match';
        }
        if (StudentContactPhone::hasUsableContactPhone($student)) {
            return $phonesHere->isEmpty() ? 'confirm_person' : 'phone_differs';
        }
        if ($parents->isNotEmpty()) {
            return $boundElsewhere ? 'confirm_person' : 'has_parent';
        }

        return $this->phoneInUse((int) $request->campus_id, $request->phone, (int) $student->id) ? 'phone_shared' : 'phone_new';
    }

    /**
     * This LINE account was taken off one of these children earlier, or limited. A link keeps the campus that made it when the
     * child transfers: what another campus did still stops a batch, but as 'confirm_person', which does not say why.
     *
     * @param array<int, int> $studentIds
     */
    private function removal(int $campusId, array $studentIds, string $lineUserId): ?string
    {
        $campuses = GuardianSyncService::dualWriteEnabled() ? StudentGuardian::query()->whereIn('student_id', $studentIds)
            ->where('status', '!=', StudentGuardian::STATUS_ACTIVE)
            ->whereHas('guardian', fn ($g) => $g->where('line_user_id', $lineUserId))->pluck('campus_id') : collect();

        return $campuses->isEmpty() ? null : ($campuses->contains($campusId) ? 'removed_before' : 'confirm_person');
    }

    /**
     * StudentContactPhone's rule on this campus's records only: the guardians it recorded, or else the number on the student.
     *
     * @return Collection<int, string>
     */
    private function phonesHere(Student $student, int $campusId): Collection
    {
        $guardians = GuardianSyncService::enabled() && GuardianSyncService::dualWriteEnabled()
            ? StudentGuardian::query()->activeAccess()->contactProven()->with('guardian')->where('student_id', $student->id)->where('campus_id', $campusId)
                ->get()->map(fn (StudentGuardian $l) => (string) $l->guardian?->phone_normalized)->filter()->values()
            : collect();

        return $guardians->isNotEmpty() ? $guardians
            : collect([Guardian::normalizePhone(trim((string) $student->parent_phone) ?: (string) $student->Phone)])->filter()->values();
    }

    /** This campus only: the verdict is shown to its reviewers, so it must not depend on another campus's families. */
    private function phoneInUse(int $campusId, string $phone, int $exceptStudentId): bool
    {
        $phone = Guardian::normalizePhone($phone);

        return Student::query()->where('CampusID', $campusId)->where('id', '!=', $exceptStudentId)
            ->where(fn ($q) => $q->whereRaw("REGEXP_REPLACE(COALESCE(parent_phone, ''), '[^0-9]', '') = ?", [$phone])
                ->orWhereRaw("REGEXP_REPLACE(COALESCE(Phone, ''), '[^0-9]', '') = ?", [$phone]))->exists()
            || (GuardianSyncService::dualWriteEnabled() && Guardian::query()->where('phone_normalized', $phone)
                ->whereHas('studentGuardians', fn ($l) => $l->where('campus_id', $campusId)->whereHas('student', fn ($s) => $s->where('CampusID', $campusId)))->exists());
    }

    /**
     * A failed query's message carries its values (name, phone) into the error log. Only the campus and the kind of error may go there.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function withoutValues(int $campusId, callable $work): mixed
    {
        try {
            return $work();
        } catch (QueryException $e) {
            Log::error('line.binding_request.query_failed', ['campus_id' => $campusId, 'error_class' => $e::class]);
        }

        throw new RuntimeException('binding request: query failed');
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
