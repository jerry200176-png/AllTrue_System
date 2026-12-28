<?php

namespace App\Services\ParentBinding;

use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\StudentLineBinding;
use App\Support\StudentContactPhone;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** The one write path for a verified student ↔ LINE binding: LINE webhook and line:bind-siblings (#6695). */
final class LineBindingWriter
{
    /**
     * Enabled students of this campus whose contact mobile matches and who have no existing binding to this LINE user.
     * A child whose link to this parent is anything but active (revoked, e.g. unbound by a director, or suspended,
     * pending, read-only) is left out: only naming that child, as before, can change that link.
     *
     * @return Collection<int, Student>
     */
    public function unboundSiblings(int $campusId, string $lineUserId, string $phone): Collection
    {
        if (!self::mobile($phone)) {
            return collect();
        }

        $guardians = GuardianSyncService::dualWriteEnabled();

        // SQL only narrows the campus down; matchesNormalizedInput() decides.
        return Student::query()->where('CampusID', $campusId)->where('enable', 1)
            ->whereNotIn('id', StudentLineBinding::query()->select('student_id')
                ->where('line_user_id', $lineUserId))
            ->where(function ($q) use ($phone, $guardians) {
                $q->whereRaw("REGEXP_REPLACE(COALESCE(parent_phone, ''), '[^0-9]', '') = ?", [$phone])
                    ->orWhereRaw("REGEXP_REPLACE(COALESCE(Phone, ''), '[^0-9]', '') = ?", [$phone]);
                if ($guardians) {
                    $q->orWhereIn('id', DB::table('student_guardians')->select('student_guardians.student_id')
                        ->join('guardians', 'guardians.id', '=', 'student_guardians.guardian_id')
                        ->where('guardians.phone_normalized', $phone));
                }
            })
            ->when($guardians, fn ($q) => $q->whereNotIn('id', DB::table('student_guardians')->select('student_guardians.student_id')
                ->join('guardians', 'guardians.id', '=', 'student_guardians.guardian_id')
                ->where('student_guardians.status', '!=', StudentGuardian::STATUS_ACTIVE)
                ->where(fn ($g) => $g->where('guardians.line_user_id', $lineUserId)
                    // Restricted before ever using LINE: known by phone only.
                    ->orWhere(fn ($p) => $p->whereNull('guardians.line_user_id')->where('guardians.phone_normalized', $phone)))))
            ->orderBy('id')->get()
            ->filter(fn (Student $s) => StudentContactPhone::matchesNormalizedInput($s, $phone))
            ->values();
    }

    /**
     * Choose and bind the siblings under the lock revoke() takes, so a removal that lands in between is not undone.
     *
     * @param callable(): Collection<int, Student> $choose
     * @return Collection<int, Student> the students bound now
     */
    public function bindSiblings(int $sourceId, int $campusId, string $lineUserId, string $phone, string $via, callable $choose): Collection
    {
        if (!self::mobile($phone) || !GuardianSyncService::dualWriteEnabled()) {
            return collect();
        }

        return app(LineSubjectAccessLock::class)->withLock($lineUserId, function () use ($sourceId, $campusId, $lineUserId, $phone, $via, $choose) {
            $ids = $choose()->pluck('id');
            if ($ids->isEmpty()) {
                return collect();
            }

            // Read eligibility again after locking the exact source and candidates in a consistent order.
            return DB::transaction(function () use ($sourceId, $campusId, $lineUserId, $phone, $via, $choose, $ids) {
                $rows = Student::whereIn('id', $ids->push($sourceId))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $source = $rows->get($sourceId);
                if (!$source || (int) $source->enable !== 1 || (int) $source->CampusID !== $campusId
                    || !StudentContactPhone::matchesNormalizedInput($source, $phone)
                    || !$this->activeGuardianBinding($source, $lineUserId, $phone)) {
                    return collect();
                }

                $bound = collect();
                foreach ($choose() as $student) {
                    if (!$rows->has($student->id) || (int) $student->id === $sourceId) {
                        continue;
                    }
                    $this->bind($student, $lineUserId, 'contact_phone', $via, true);
                    if (!$this->activeGuardianBinding($student, $lineUserId)) {
                        throw new LineSiblingLinkUnavailable();
                    }
                    $bound->push($student);
                }

                return $bound;
            });
        });
    }

    private static function mobile(string $phone): bool
    {
        return preg_match('/\A(?:09|8869)[0-9]{8}\z/', $phone) === 1;
    }

    /** With $phone: that phone must be this parent's own, not another guardian's of the same child. */
    private function activeGuardianBinding(Student $student, string $lineUserId, ?string $phone = null): bool
    {
        $binding = StudentLineBinding::where('student_id', $student->id)->where('line_user_id', $lineUserId)
            ->where('campus_id', $student->CampusID)->verified()->first();

        return $binding !== null && StudentGuardian::query()->contactProven()->where('student_id', $student->id)
            ->where('student_line_binding_id', $binding->id)
            ->where('campus_id', $student->CampusID)
            ->where('status', StudentGuardian::STATUS_ACTIVE)
            ->whereNull('revoked_at')
            ->whereHas('guardian', fn ($g) => $g->where('line_user_id', $lineUserId)
                ->when($phone !== null, fn ($p) => $p->where('phone_normalized', $phone)))
            ->exists();
    }

    /** $via names the caller in the audit row; $keepIdentity: see linkFromLineBinding(). */
    public function bind(Student $student, string $lineUserId, string $method = 'contact_phone', string $via = 'line_webhook', bool $keepIdentity = false): StudentLineBinding
    {
        $binding = StudentLineBinding::query()->firstOrNew([
            'student_id' => $student->id,
            'line_user_id' => $lineUserId,
        ]);
        // A QR scan never downgrades a binding already proven by phone; matching below still uses how this request proved itself.
        $kept = $method === 'pairing_code' && $binding->verified_at !== null ? $binding->verification_method : null;
        $binding->fill([
            'campus_id' => $student->CampusID,
            'bound_at' => now(),
            'verified_at' => now(),
            'verification_method' => $kept ?: $method,
        ]);
        $binding->save();
        SecurityAuditEvent::append(
            $binding->wasRecentlyCreated ? 'line.binding.created' : 'line.binding.validated',
            'success',
            [
                'campus_id' => (int) $student->getAttribute('CampusID'),
                'subject_type' => 'student',
                'subject_id' => $student->getKey(),
                'binding_id' => $binding->getKey(),
            ],
            ['method' => $via, 'verification_method' => $method]
        );
        // Canonical parent LINE identity is student_line_bindings (multi-parent).
        // Do not overwrite legacy Student.LineID — last-writer-wins misleads when
        // dad and mom both bind the same student.
        try {
            app(GuardianSyncService::class)->linkFromLineBinding($student, $lineUserId, (int) $binding->getKey(), $method !== 'pairing_code', $keepIdentity);
        } catch (\Throwable $e) {
            // Inside the pairing-code transaction a deadlock has already rolled the binding back: let it out, so the
            // code is not consumed with no binding behind it. The name+phone flow runs outside a transaction and keeps its binding.
            if ($e instanceof \Illuminate\Database\DeadlockException && DB::transactionLevel() > 0) {
                throw $e;
            }
            Log::warning('guardian.dual_write.line_bind_failed', [
                'student_id' => (int) $student->getKey(),
                'binding_id' => (int) $binding->getKey(),
                'error_type' => get_class($e),
            ]);
        }

        return $binding;
    }
}
