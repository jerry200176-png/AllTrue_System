<?php

namespace App\Console\Commands;

use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\StudentLineBinding;
use App\Services\ParentBinding\GuardianSyncService;
use App\Services\ParentBinding\LineBindingWriter;
use App\Services\ParentBinding\LineSiblingLinkUnavailable;
use App\Support\StudentContactPhone;
use Illuminate\Console\Command;

/**
 * #6695: families bound before one message bound every sibling. For each binding proven by phone
 * and still backed by an active guardian link with that phone, the campus's other enabled students with the same contact phone get the same LINE user. Default is a preview; prints counts only.
 * Not scheduled. Production writes need --apply --force and ALLOW_PROD_REPAIR=1, like the other repair commands.
 */
class BindLineSiblingsCommand extends Command
{
    protected $signature = 'line:bind-siblings
                            {--apply : Write the bindings (default is a preview)}
                            {--force : Required with --apply outside local/testing}';

    protected $description = 'Preview / apply: bind siblings who share the contact phone of a phone-proven LINE binding';

    public function handle(LineBindingWriter $writer): int
    {
        $apply = (bool) $this->option('apply');
        if ($apply && !$this->assertProductionAllowed()) {
            return self::FAILURE;
        }

        if (!GuardianSyncService::dualWriteEnabled()) {
            $this->error('guardian tables unavailable; migrate first');
            return self::FAILURE;
        }

        // Only 'contact_phone' is a phone proof; a QR scan or an unknown method spreads to no one.
        $sources = StudentLineBinding::query()->verified()->where('verification_method', 'contact_phone')->orderBy('id')->get();
        $found = []; // campus id => LINE user id => student id => true
        foreach ($sources as $source) {
            $lineUserId = (string) $source->line_user_id;
            $phone = $this->provenPhone($source);
            if ($phone === '') {
                continue;
            }
            // Read again when called: on --apply that is under the lock, after any removal in between.
            $choose = fn () => $this->provenPhone($source) !== $phone ? collect()
                : $writer->unboundSiblings((int) $source->campus_id, $lineUserId, $phone)
                    // No parent typed a phone here, so both contact phones must be equal: a match through
                    // another guardian's phone would let the next run spread from family to family.
                    ->filter(fn (Student $s) => StudentContactPhone::normalizedDigits($s) === $phone);
            try {
                $siblings = $apply ? $writer->bindSiblings(
                    (int) $source->student_id, (int) $source->campus_id, $lineUserId, $phone, 'line_bind_siblings', $choose
                ) : $choose();
            } catch (LineSiblingLinkUnavailable $e) {
                $this->error('The current family was not added. Re-run the preview before retrying.');
                return self::FAILURE;
            }
            foreach ($siblings as $sibling) {
                $found[(int) $source->campus_id][$lineUserId][(int) $sibling->id] = true;
            }
        }

        ksort($found);
        $total = 0;
        foreach ($found as $campusId => $lineUsers) {
            $count = array_sum(array_map('count', $lineUsers));
            $total += $count;
            $this->line(sprintf('campus_id=%d line_users=%d bindings=%d', $campusId, count($lineUsers), $count));
        }
        $this->info(sprintf('mode=%s bindings=%d', $apply ? 'apply' : 'preview', $total));

        return self::SUCCESS;
    }

    /**
     * The child's contact phone, if this LINE user is still shown to be the guardian who has it: binding still verified,
     * child enabled and in this campus, and an active link to a guardian with this LINE ID and this phone. Else ''.
     */
    private function provenPhone(StudentLineBinding $source): string
    {
        $student = Student::query()->whereKey($source->student_id)->where('enable', 1)->where('CampusID', $source->campus_id)->first();
        if (!$student instanceof Student || !StudentLineBinding::query()->whereKey($source->getKey())->verified()->exists()) {
            return '';
        }
        $phone = StudentContactPhone::normalizedDigits($student);
        $proven = $phone !== '' && StudentGuardian::query()->contactProven()
            ->where('student_id', $student->id)->where('status', StudentGuardian::STATUS_ACTIVE)
            ->where('student_line_binding_id', $source->getKey())->where('campus_id', $source->campus_id)
            ->whereNull('revoked_at')
            ->whereHas('guardian', fn ($g) => $g->where('line_user_id', $source->line_user_id)->where('phone_normalized', $phone))
            ->exists();

        return $proven ? $phone : '';
    }

    private function assertProductionAllowed(): bool
    {
        if (in_array((string) config('app.env', 'production'), ['local', 'testing'], true)) {
            return true;
        }
        if (!(bool) $this->option('force')) {
            $this->error('--force required with --apply outside local/testing');
            return false;
        }
        if (getenv('ALLOW_PROD_REPAIR') !== '1' && ($_ENV['ALLOW_PROD_REPAIR'] ?? null) !== '1') {
            $this->error('ALLOW_PROD_REPAIR=1 required for production apply');
            return false;
        }

        return true;
    }
}
