<?php

namespace App\Services\ParentBinding;

use App\Models\Guardian;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\StudentLineBinding;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Additive dual-write / dual-read bridge between legacy Student.parent_* and
 * guardians + student_guardians. Safe when tables missing (pre-migration).
 */
final class GuardianSyncService
{
    public static function enabled(): bool
    {
        return (bool) config('perfflags.multi_guardian_enabled', false);
    }

    public static function dualWriteEnabled(): bool
    {
        // Dual-write is intentionally ON whenever tables exist so cutover can
        // flip read paths without a data scramble. Flag only gates dual-read /
        // staff multi-guardian UX.
        return Schema::hasTable('guardians') && Schema::hasTable('student_guardians');
    }

    /**
     * Mirror Student.parent_name / parent_phone into a primary StudentGuardian.
     * Never deletes legacy columns. Idempotent.
     */
    public function syncPrimaryFromStudent(Student $student): ?StudentGuardian
    {
        if (!self::dualWriteEnabled()) {
            return null;
        }

        $studentId = (int) $student->getKey();
        // Dual-write MUST read legacy Student columns only. Never StudentContactPhone
        // (dual-read): when PERF_MULTI_GUARDIAN is on that resolver prefers guardian
        // phone and would re-sync stale guardian values after staff edits parent_phone.
        $parentPhone = trim((string) ($student->getAttribute('parent_phone') ?? ''));
        $legacyPhone = trim((string) ($student->getAttribute('Phone') ?? ''));
        $phone = $parentPhone !== '' ? $parentPhone : $legacyPhone;
        $name = trim((string) ($student->getAttribute('parent_name') ?? ''));
        $normalized = Guardian::normalizePhone($phone);

        if ($normalized === '' && $name === '') {
            return null;
        }

        return DB::transaction(function () use ($student, $studentId, $phone, $name, $normalized) {
            $guardian = $this->findOrCreateGuardian($name !== '' ? $name : null, $phone, $normalized, null);

            /** @var StudentGuardian|null $existingPrimary */
            $existingPrimary = StudentGuardian::query()
                ->where('student_id', $studentId)
                ->where('status', '!=', StudentGuardian::STATUS_REVOKED)
                ->where('is_primary', true)
                ->lockForUpdate()
                ->first();

            if ($existingPrimary && (int) $existingPrimary->guardian_id === (int) $guardian->getKey()) {
                $existingPrimary->fill([
                    'campus_id' => (int) ($student->CampusID ?? 0) ?: null,
                    'status' => StudentGuardian::STATUS_ACTIVE,
                    'source' => StudentGuardian::SOURCE_LEGACY_PHONE,
                ])->save();
                return $existingPrimary->fresh(['guardian']);
            }

            // Demote other primaries (keep rows; only one primary at a time).
            StudentGuardian::query()
                ->where('student_id', $studentId)
                ->where('status', '!=', StudentGuardian::STATUS_REVOKED)
                ->where('is_primary', true)
                ->update(['is_primary' => false]);

            /** @var StudentGuardian $link */
            $link = StudentGuardian::query()->firstOrNew([
                'student_id' => $studentId,
                'guardian_id' => $guardian->getKey(),
            ]);
            $link->fill([
                'campus_id' => (int) ($student->CampusID ?? 0) ?: null,
                'role' => $link->exists ? ($link->role ?: StudentGuardian::ROLE_GUARDIAN) : StudentGuardian::ROLE_GUARDIAN,
                'is_primary' => true,
                'status' => StudentGuardian::STATUS_ACTIVE,
                'notify_learning_feedback' => $link->exists ? (bool) $link->notify_learning_feedback : true,
                'notify_tuition' => $link->exists ? (bool) $link->notify_tuition : true,
                'source' => StudentGuardian::SOURCE_LEGACY_PHONE,
                'revoked_at' => null,
            ]);
            $link->save();

            Log::info('guardian.dual_write.primary_synced', [
                'student_id' => $studentId,
                'guardian_id' => (int) $guardian->getKey(),
                'student_guardian_id' => (int) $link->getKey(),
            ]);

            return $link->fresh(['guardian']);
        });
    }

    /**
     * Attach / update a non-primary guardian for a student (staff CRUD).
     *
     * @param  array{display_name?:?string,phone?:?string,line_user_id?:?string,role?:string,is_primary?:bool,notify_learning_feedback?:bool,notify_tuition?:bool}  $attrs
     * @param  array{actor:int,offer:string,confirmation:?string}|null  $phoneAdd
     */
    public function upsertRelationship(Student $student, array $attrs, string $source = StudentGuardian::SOURCE_STAFF, ?array $phoneAdd = null): StudentGuardian
    {
        if (!self::dualWriteEnabled()) {
            throw new \RuntimeException('guardian tables unavailable');
        }

        $studentId = (int) $student->getKey();
        $phone = trim((string) ($attrs['phone'] ?? ''));
        $normalized = Guardian::normalizePhone($phone);
        $lineUserId = trim((string) ($attrs['line_user_id'] ?? ''));
        $lineUserId = $lineUserId !== '' ? $lineUserId : null;
        $name = trim((string) ($attrs['display_name'] ?? ''));
        $name = $name !== '' ? $name : null;

        if ($normalized === '' && $lineUserId === null) {
            throw new \InvalidArgumentException('guardian requires phone or line_user_id');
        }

        $addPhone = $phoneAdd !== null;
        $restore = $phoneAdd['confirmation'] ?? null;
        $initialLineIds = $this->candidateLineIds($lineUserId, $normalized, null);

        return $this->runWithDiscoveredLineLocks($initialLineIds, fn (array $lockedLineIds) => DB::transaction(function () use ($lockedLineIds, $student, $studentId, $attrs, $source, $phone, $normalized, $lineUserId, $name, $addPhone, $restore, $phoneAdd) {
            if ($addPhone) {
                // Serialize retries before looking for an existing contact. A form
                // opened before a campus transfer must not move that relationship.
                $locked = Student::query()->whereKey($studentId)->lockForUpdate()->first();
                if (!$locked || (int) $locked->CampusID !== (int) $student->CampusID || $lineUserId !== null) {
                    throw new \InvalidArgumentException('學生資料已變更，請重新整理。');
                }
                $student = $locked;
            }
            $guardian = $this->findOrCreateGuardian($name, $phone !== '' ? $phone : null, $normalized, $lineUserId, $addPhone);
            $actualLineId = trim((string) ($guardian->line_user_id ?? ''));
            if ($actualLineId !== '' && !in_array($actualLineId, $lockedLineIds, true)) {
                return ['__retry_line_id' => $actualLineId];
            }

            if ($addPhone) {
                $existing = StudentGuardian::query()->where('student_id', $studentId)
                    ->where('guardian_id', $guardian->getKey())->lockForUpdate()->first();
                if ($existing && (int) $existing->campus_id !== (int) $student->CampusID) {
                    throw new \DomainException('學生分校已變更，請先核對監護人關係。');
                }
                if ($existing && $existing->status === StudentGuardian::STATUS_REVOKED
                    && $existing->revoked_at && $phoneAdd['actor'] > 0) {
                    // A link can be removed twice in one second. Supersede old
                    // prompts under the same row lock, even for concurrent tabs.
                    $key = 'guardian-readd:'.$existing->getKey();
                    $fields = $attrs;
                    ksort($fields);
                    $stamp = [$phoneAdd['actor'], $studentId, (int) $student->CampusID,
                        $existing->revoked_at->getTimestamp(), hash('sha256', serialize($fields))];
                    if ($restore === null) {
                        Cache::put($key, [$phoneAdd['offer'], $stamp], now()->addMinutes(2));
                    } elseif (Cache::get($key) !== [$restore, $stamp] || !Cache::forget($key)) {
                        throw new \DomainException('確認已失效，請重新核對家長資料。');
                    }
                } elseif ($restore !== null) {
                    throw new \DomainException('家長資料已變更，請重新核對。');
                }
                // An add must not overwrite the primary, relationship or preferences.
                if ($existing && $restore === null) {
                    return $existing->setRelation('guardian', $guardian);
                }
            }
            $makePrimary = (bool) ($attrs['is_primary'] ?? false);
            if ($makePrimary) {
                StudentGuardian::query()
                    ->where('student_id', $studentId)
                    ->where('status', '!=', StudentGuardian::STATUS_REVOKED)
                    ->where('is_primary', true)
                    ->update(['is_primary' => false]);
            }

            /** @var StudentGuardian $link */
            $link = StudentGuardian::query()->firstOrNew([
                'student_id' => $studentId,
                'guardian_id' => $guardian->getKey(),
            ]);
            $link->fill([
                'campus_id' => (int) ($student->CampusID ?? 0) ?: null,
                'role' => (string) ($attrs['role'] ?? $link->role ?: StudentGuardian::ROLE_GUARDIAN),
                'is_primary' => $makePrimary || ((!$link->exists || $restore !== null) && !StudentGuardian::query()->where('student_id', $studentId)->where('status', '!=', StudentGuardian::STATUS_REVOKED)->where('is_primary', true)->exists()),
                'status' => StudentGuardian::STATUS_ACTIVE,
                'notify_learning_feedback' => array_key_exists('notify_learning_feedback', $attrs)
                    ? (bool) $attrs['notify_learning_feedback']
                    : ($link->exists ? (bool) $link->notify_learning_feedback : true),
                'notify_tuition' => array_key_exists('notify_tuition', $attrs)
                    ? (bool) $attrs['notify_tuition']
                    : ($link->exists ? (bool) $link->notify_tuition : true),
                'source' => $source,
                'revoked_at' => null,
            ]);
            $link->save();

            if ($link->is_primary) {
                $this->mirrorPrimaryToLegacyStudent($student, $guardian);
            }

            return $addPhone ? $link->load('guardian') : $link->fresh(['guardian']);
        }));
    }

    /**
     * Update a specific student_guardian relationship in place when possible.
     * If the guardian identity is shared and the edit would affect other
     * students, safely re-point only this relationship.
     *
     * @param  array{display_name?:?string,phone?:?string,line_user_id?:?string,role?:string,is_primary?:bool,notify_learning_feedback?:bool,notify_tuition?:bool}  $attrs
     */
    public function updateRelationship(Student $student, StudentGuardian $link, array $attrs, string $source = StudentGuardian::SOURCE_STAFF): StudentGuardian
    {
        if (!self::dualWriteEnabled()) {
            throw new \RuntimeException('guardian tables unavailable');
        }

        $studentId = (int) $student->getKey();
        $phone = trim((string) ($attrs['phone'] ?? ''));
        $normalized = Guardian::normalizePhone($phone);
        $lineUserId = trim((string) ($attrs['line_user_id'] ?? ''));
        $lineUserId = $lineUserId !== '' ? $lineUserId : null;
        $name = trim((string) ($attrs['display_name'] ?? ''));
        $name = $name !== '' ? $name : null;

        if ($normalized === '' && $lineUserId === null) {
            throw new \InvalidArgumentException('guardian requires phone or line_user_id');
        }

        $initialLineIds = $this->candidateLineIds($lineUserId, $normalized, $link);

        return $this->runWithDiscoveredLineLocks($initialLineIds, fn (array $lockedLineIds) => DB::transaction(function () use ($lockedLineIds, $student, $studentId, $link, $attrs, $source, $phone, $normalized, $lineUserId, $name) {
            /** @var StudentGuardian|null $currentLink */
            $currentLink = StudentGuardian::query()
                ->whereKey((int) $link->getKey())
                ->lockForUpdate()
                ->first();
            if (!$currentLink) {
                throw new \RuntimeException('guardian link not found');
            }
            $currentLink->load('guardian');

            $currentGuardian = $currentLink->guardian;
            $currentActualLineId = trim((string) ($currentGuardian->line_user_id ?? ''));
            if ($currentActualLineId !== '' && !in_array($currentActualLineId, $lockedLineIds, true)) {
                return ['__retry_line_id' => $currentActualLineId];
            }
            $targetGuardian = $currentGuardian;

            if (!$currentGuardian) {
                $targetGuardian = $this->findOrCreateGuardian(null, $phone !== '' ? $phone : null, $normalized, $lineUserId);
            } else {
                $currentNormalized = Guardian::normalizePhone(trim((string) ($currentGuardian->phone ?? '')));
                $currentLineUserId = trim((string) ($currentGuardian->line_user_id ?? ''));
                $currentLineUserId = $currentLineUserId !== '' ? $currentLineUserId : null;

                $identityChanged =
                    ($normalized !== '' && $normalized !== $currentNormalized) ||
                    ($lineUserId !== null && $lineUserId !== $currentLineUserId);

                if ($identityChanged) {
                    $isShared = StudentGuardian::query()
                        ->where('guardian_id', (int) $currentGuardian->getKey())
                        ->where('id', '!=', (int) $currentLink->getKey())
                        ->where('status', '!=', StudentGuardian::STATUS_REVOKED)
                        ->exists();

                    if ($isShared) {
                        $targetGuardian = $this->findOrCreateGuardian(null, $phone !== '' ? $phone : null, $normalized, $lineUserId);
                    }
                }

                if ($targetGuardian && (int) $targetGuardian->getKey() === (int) $currentGuardian->getKey()) {
                    if ($phone !== '') {
                        $currentGuardian->phone = $phone;
                        $currentGuardian->phone_normalized = $normalized;
                    }
                    if ($lineUserId !== null) {
                        $existingLine = trim((string) ($currentGuardian->line_user_id ?? ''));
                        if ($existingLine !== '' && $existingLine !== $lineUserId) {
                            throw new \InvalidArgumentException('line_user_id already belongs to another guardian');
                        }
                        $currentGuardian->line_user_id = $lineUserId;
                    }
                    $targetGuardian = $currentGuardian;
                }
            }

            // Resolve the final identity before checking the name, including on a phone change.
            if ($name !== null && self::outsideCampus($student, $targetGuardian)) {
                if ($name !== self::localContactName($student, $targetGuardian)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['display_name' => '此聯絡人跨分校共用，請保留原稱呼。']);
                }
            } elseif ($name !== null) {
                $targetGuardian->display_name = $name;
            }
            if ($targetGuardian->isDirty()) {
                $targetGuardian->save();
            }

            $targetActualLineId = trim((string) ($targetGuardian->line_user_id ?? ''));
            if ($targetActualLineId !== '' && !in_array($targetActualLineId, $lockedLineIds, true)) {
                throw new \RuntimeException('__retry_line_id:' . $targetActualLineId);
            }

            $targetLink = $currentLink;
            if ($targetGuardian && (int) $targetGuardian->getKey() !== (int) $currentLink->guardian_id) {
                /** @var StudentGuardian|null $existingLink */
                $existingLink = StudentGuardian::query()
                    ->where('student_id', $studentId)
                    ->where('guardian_id', (int) $targetGuardian->getKey())
                    ->where('status', '!=', StudentGuardian::STATUS_REVOKED)
                    ->lockForUpdate()
                    ->first();

                if ($existingLink) {
                    $currentLink->status = StudentGuardian::STATUS_REVOKED;
                    $currentLink->is_primary = false;
                    $currentLink->revoked_at = now();
                    $currentLink->save();
                    $targetLink = $existingLink;
                } else {
                    $currentLink->guardian_id = (int) $targetGuardian->getKey();
                    $targetActualLineId = trim((string) ($targetGuardian->line_user_id ?? ''));
            if ($targetActualLineId !== '' && !in_array($targetActualLineId, $lockedLineIds, true)) {
                throw new \RuntimeException('__retry_line_id:' . $targetActualLineId);
            }

            $targetLink = $currentLink;
                }
            }

            $makePrimary = (bool) ($attrs['is_primary'] ?? false);
            if ($makePrimary) {
                StudentGuardian::query()
                    ->where('student_id', $studentId)
                    ->where('status', '!=', StudentGuardian::STATUS_REVOKED)
                    ->where('id', '!=', (int) $targetLink->getKey())
                    ->where('is_primary', true)
                    ->update(['is_primary' => false]);
            }

            $shouldBePrimary = $makePrimary
                ? true
                : (
                    (bool) $targetLink->is_primary ||
                    !StudentGuardian::query()
                        ->where('student_id', $studentId)
                        ->where('status', '!=', StudentGuardian::STATUS_REVOKED)
                        ->where('id', '!=', (int) $targetLink->getKey())
                        ->where('is_primary', true)
                        ->exists()
                );

            $targetLink->fill([
                'campus_id' => (int) ($student->CampusID ?? 0) ?: null,
                'role' => (string) ($attrs['role'] ?? $targetLink->role ?: StudentGuardian::ROLE_GUARDIAN),
                'is_primary' => $shouldBePrimary,
                'status' => StudentGuardian::STATUS_ACTIVE,
                'notify_learning_feedback' => array_key_exists('notify_learning_feedback', $attrs)
                    ? (bool) $attrs['notify_learning_feedback']
                    : ($targetLink->exists ? (bool) $targetLink->notify_learning_feedback : true),
                'notify_tuition' => array_key_exists('notify_tuition', $attrs)
                    ? (bool) $attrs['notify_tuition']
                    : ($targetLink->exists ? (bool) $targetLink->notify_tuition : true),
                'source' => $source,
                'revoked_at' => null,
            ]);
            $targetLink->save();

            if ($targetLink->is_primary) {
                $this->mirrorPrimaryToLegacyStudent($student, $targetGuardian);
            }

            return $targetLink->fresh(['guardian']);
        }));
    }

    public function revoke(StudentGuardian $link): void
    {
        if (!self::dualWriteEnabled()) {
            return;
        }

        $initialLineIds = $this->candidateLineIds(null, '', $link);

        $this->runWithDiscoveredLineLocks($initialLineIds, fn (array $lockedLineIds) => DB::transaction(function () use ($lockedLineIds, $link) {
            // #3988 + #4335: per-LINE advisory lock is held outside DB::transaction();
            // keep the binding-then-link InnoDB lock order inside as well.
            $link->load('guardian');
            $lineUserId = trim((string) ($link->guardian->line_user_id ?? ''));
            if ($lineUserId !== '' && !in_array($lineUserId, $lockedLineIds, true)) {
                return ['__retry_line_id' => $lineUserId];
            }
            if ($lineUserId !== '') {
                StudentLineBinding::query()
                    ->where('student_id', (int) $link->student_id)
                    ->where('line_user_id', $lineUserId)
                    ->lockForUpdate()
                    ->get();
            }
            /** @var StudentGuardian|null $lockedLink */
            $lockedLink = StudentGuardian::query()->whereKey((int) $link->getKey())->lockForUpdate()->first();
            if ($lockedLink) {
                $lockedLink->load('guardian');
                $lockedLineId = trim((string) ($lockedLink->guardian->line_user_id ?? ''));
                if ($lockedLineId !== '' && !in_array($lockedLineId, $lockedLineIds, true)) {
                    return ['__retry_line_id' => $lockedLineId];
                }
            }

            $wasPrimary = (bool) $link->is_primary;
            $studentId = (int) $link->student_id;
            $link->loadMissing('guardian');
            $link->status = StudentGuardian::STATUS_REVOKED;
            $link->is_primary = false;
            $link->revoked_at = now();
            $link->save();

            // PB-04: revoke → immediate ParentSession invalidate for this relationship.
            app(ParentGuardianAccessService::class)->invalidateSessionsForLink($link);
            // Canonical cutover: strip verified SLB so legacy path cannot re-grant access.
            app(ParentGuardianAccessService::class)->unverifyLineBindingForLink($link);

            if ($wasPrimary) {
                $next = StudentGuardian::query()
                    ->where('student_id', $studentId)
                    ->where('status', '!=', StudentGuardian::STATUS_REVOKED)
                    ->contactProven() // a QR guardian has no name or phone to mirror
                    ->orderByDesc('id')
                    ->first();
                if ($next) {
                    $next->is_primary = true;
                    $next->save();
                    /** @var Student|null $student */
                    $student = Student::query()->whereKey($studentId)->first();
                    if ($student instanceof Student) {
                        $this->mirrorPrimaryToLegacyStudent($student, $next->guardian);
                    }
                }
            }

            return null;
        }));
    }

    /**
     * $contactProven false (pairing QR): whoever holds the code never showed they own the student's registered phone, so
     * match by LINE subject only. Matching by that phone would open the siblings sharing it to the scanner (#1441).
     */
    public function linkFromLineBinding(Student $student, string $lineUserId, int $bindingId, bool $contactProven = true): ?StudentGuardian
    {
        if (!self::dualWriteEnabled()) {
            return null;
        }
        if ($lineUserId === '') {
            return null;
        }

        $phone = trim((string) ($student->getAttribute('parent_phone') ?? ''));
        if ($phone === '') {
            $phone = trim((string) ($student->getAttribute('Phone') ?? ''));
        }
        $name = trim((string) ($student->getAttribute('parent_name') ?? ''));
        if (!$contactProven) {
            $phone = $name = '';
        }
        $studentId = (int) $student->getKey();

        return app(LineSubjectAccessLock::class)->withLock($lineUserId, fn () => DB::transaction(function () use ($student, $studentId, $lineUserId, $bindingId, $phone, $name, $contactProven) {
            $guardian = $this->findOrCreateGuardian(
                $name !== '' ? $name : null,
                $phone !== '' ? $phone : null,
                Guardian::normalizePhone($phone),
                $lineUserId
            );

            $hasPrimary = StudentGuardian::query()
                ->where('student_id', $studentId)
                ->where('status', '!=', StudentGuardian::STATUS_REVOKED)
                ->where('is_primary', true)
                ->exists();

            /** @var StudentGuardian $link */
            $link = StudentGuardian::query()->firstOrNew([
                'student_id' => $studentId,
                'guardian_id' => $guardian->getKey(),
            ]);
            // A link that already stood on a proven contact keeps its source when its owner also scans a QR.
            $source = $contactProven ? StudentGuardian::SOURCE_LINE_BINDING
                : ($link->exists && $link->isAccessGranted() ? (string) $link->source : StudentGuardian::SOURCE_PAIRING_QR);
            $link->fill([
                'campus_id' => (int) ($student->CampusID ?? 0) ?: null,
                'role' => $link->exists ? ($link->role ?: StudentGuardian::ROLE_GUARDIAN) : StudentGuardian::ROLE_GUARDIAN,
                'is_primary' => $link->exists ? (bool) $link->is_primary : ($contactProven && !$hasPrimary),
                'status' => StudentGuardian::STATUS_ACTIVE,
                'notify_learning_feedback' => $link->exists ? (bool) $link->notify_learning_feedback : true,
                'notify_tuition' => $link->exists ? (bool) $link->notify_tuition : true,
                'source' => $source,
                'student_line_binding_id' => $bindingId,
                'revoked_at' => null,
            ]);
            $link->save();

            return $link->fresh(['guardian']);
        }));
    }

    /** @return list<StudentGuardian> */
    public function listForStudent(int $studentId): array
    {
        if (!self::dualWriteEnabled()) {
            return [];
        }

        return StudentGuardian::query()
            ->with('guardian')
            ->where('student_id', $studentId)
            ->where('status', '!=', StudentGuardian::STATUS_REVOKED)
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->get()
            ->all();
    }

    public function primaryContactPhone(Student $student): ?string
    {
        if (!self::enabled() || !self::dualWriteEnabled()) {
            return null;
        }

        $primary = StudentGuardian::query()
            ->with('guardian')
            ->where('student_id', (int) $student->getKey())
            ->where('status', '!=', StudentGuardian::STATUS_REVOKED)
            ->where('is_primary', true)
            ->first();

        $guardian = $primary?->guardian;
        $phone = trim((string) ($guardian !== null ? ($guardian->phone ?? '') : ''));
        return $phone !== '' ? $phone : null;
    }

    private function findOrCreateGuardian(?string $name, ?string $phone, string $normalized, ?string $lineUserId, bool $preserveContact = false): Guardian
    {
        $guardian = null;
        if ($preserveContact) {
            $contacts = Guardian::query()->where('phone_normalized', $normalized)
                ->orderBy('id')->limit(2)->lockForUpdate()->get();
            if ($contacts->count() > 1) {
                throw new \InvalidArgumentException('請先核對家長手機和綁定關係。');
            }
            // A second child can share a contact, not rename it for every campus.
            if ($contacts->isNotEmpty()) return $contacts->first();
        }
        if ($lineUserId) {
            $guardian = Guardian::query()->where('line_user_id', $lineUserId)->lockForUpdate()->first();
        }
        if (!$preserveContact && !$guardian && $normalized !== '') {
            $byPhone = Guardian::query()->where('phone_normalized', $normalized)->lockForUpdate()->first();
            if ($byPhone) {
                $existingLine = trim((string) ($byPhone->line_user_id ?? ''));
                // Never merge two distinct LINE subjects onto one guardian via shared phone.
                if ($lineUserId && $existingLine !== '' && $existingLine !== $lineUserId) {
                    $byPhone = null;
                } else {
                    $guardian = $byPhone;
                }
            }
        }
        if (!$guardian) {
            $guardian = new Guardian();
        }

        if ($name !== null && $name !== '') {
            $guardian->display_name = $name;
        }
        if ($phone !== null && $phone !== '') {
            $guardian->phone = $phone;
            $guardian->phone_normalized = $normalized;
        }
        if ($lineUserId) {
            $existingLine = trim((string) ($guardian->line_user_id ?? ''));
            if ($existingLine === '' || $existingLine === $lineUserId) {
                $guardian->line_user_id = $lineUserId;
            }
        }
        $guardian->save();

        return $guardian;
    }

    /**
     * Collect initial LINE user IDs likely touched by this mutation so GET_LOCK
     * can be acquired before DB::transaction().
     *
     * @return list<string>
     */
    private function candidateLineIds(?string $requestedLineUserId, string $normalizedPhone, ?StudentGuardian $link): array
    {
        $ids = [];
        if ($requestedLineUserId !== null && trim($requestedLineUserId) !== '') {
            $ids[] = trim($requestedLineUserId);
        }
        if ($link !== null) {
            $fresh = StudentGuardian::query()->with('guardian')->whereKey((int) $link->getKey())->first();
            $currentLine = trim((string) ($fresh->guardian->line_user_id ?? $link->guardian->line_user_id ?? ''));
            if ($currentLine !== '') {
                $ids[] = $currentLine;
            }
        }
        if ($normalizedPhone !== '') {
            $byPhoneLine = trim((string) (Guardian::query()->where('phone_normalized', $normalizedPhone)->value('line_user_id') ?? ''));
            if ($byPhoneLine !== '') {
                $ids[] = $byPhoneLine;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Run $callback holding sorted per-LINE advisory locks. If a concurrent write
     * attached a previously unseen LINE user ID before our row lock landed, the
     * transaction exits/rolls back without persisting and retries with the
     * expanded sorted lock set.
     *
     * @template T
     * @param  list<string>  $lineIds
     * @param  callable(list<string>): (T|array{__retry_line_id: string})  $callback
     * @return T
     */
    private function runWithDiscoveredLineLocks(array $lineIds, callable $callback): mixed
    {
        $lock = app(LineSubjectAccessLock::class);
        $ids = array_values(array_unique($lineIds));

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $result = $lock->withLocks($ids, fn () => $callback($ids));
            } catch (\RuntimeException $e) {
                if (str_starts_with($e->getMessage(), '__retry_line_id:')) {
                    $discovered = substr($e->getMessage(), strlen('__retry_line_id:'));
                    if ($discovered !== '' && !in_array($discovered, $ids, true)) {
                        $ids[] = $discovered;
                        continue;
                    }
                }
                throw $e;
            }

            if (is_array($result) && isset($result['__retry_line_id']) && is_string($result['__retry_line_id'])) {
                $discovered = $result['__retry_line_id'];
                if ($discovered !== '' && !in_array($discovered, $ids, true)) {
                    $ids[] = $discovered;
                    continue;
                }
            }

            return $result;
        }

        throw new LineSubjectLockTimeoutException('LINE subject changed repeatedly while acquiring lock');
    }

    /** Phone sharing across campuses does not grant access to another campus's contact label. */
    public static function localContactName(Student $student, ?Guardian $guardian): ?string
    {
        if (!$guardian || !$student->CampusID) return null;
        if (!self::outsideCampus($student, $guardian)) return $guardian->display_name;

        $phone = Guardian::normalizePhone($student->parent_phone);
        return $phone !== '' && $phone === $guardian->phone_normalized ? $student->parent_name : null;
    }

    private static function outsideCampus(Student $student, Guardian $guardian): bool
    {
        return !$student->CampusID || StudentGuardian::query()->where('guardian_id', $guardian->getKey())
            ->where(fn ($q) => $q->whereNull('campus_id')->orWhere('campus_id', '!=', $student->CampusID))
            ->sharedLock()->exists();
    }

    private function mirrorPrimaryToLegacyStudent(Student $student, ?Guardian $guardian): void
    {
        if (!$guardian) {
            return;
        }
        // Keep legacy columns in sync while dual-writing so flag-off rollback stays correct.
        $student->setAttribute('parent_name', self::localContactName($student, $guardian));
        if (trim((string) ($guardian->phone ?? '')) !== '') {
            $student->setAttribute('parent_phone', $guardian->phone);
        }
        $student->save();
    }
}
