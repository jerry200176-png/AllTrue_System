<?php

namespace App\Console\Commands;

use App\Models\Student;
use App\Models\StudentLineBinding;
use App\Services\ParentBinding\LineBindingWriter;
use App\Support\StudentContactPhone;
use Illuminate\Console\Command;

/**
 * #6695: families bound before one message bound every sibling. For each binding proven by phone, the campus's other
 * enabled students with the same contact phone get the same LINE user. Default is a preview; prints counts only.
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

        // Only 'contact_phone' is a phone proof; a QR scan or an unknown method spreads to no one.
        $sources = StudentLineBinding::query()->verified()->where('verification_method', 'contact_phone')->with('student')->orderBy('id')->get();
        $planned = []; // campus id => LINE user id => student id => [Student, phone]
        foreach ($sources as $source) {
            $student = $source->student;
            $campusId = (int) $source->campus_id;
            // A binding left behind by a transfer says nothing about the old campus.
            if (!$student instanceof Student || (int) $student->CampusID !== $campusId) {
                continue;
            }
            $phone = StudentContactPhone::normalizedDigits($student);
            foreach ($writer->unboundSiblings($campusId, (string) $source->line_user_id, $phone) as $sibling) {
                // No parent typed a phone here, so both contact phones must be equal: a match through
                // another guardian's phone would let the next run spread from family to family.
                if (StudentContactPhone::normalizedDigits($sibling) === $phone) {
                    $planned[$campusId][(string) $source->line_user_id][(int) $sibling->id] = [$sibling, $phone];
                }
            }
        }

        ksort($planned);
        $total = 0;
        foreach ($planned as $campusId => $lineUsers) {
            $count = array_sum(array_map('count', $lineUsers));
            $total += $count;
            $this->line(sprintf('campus_id=%d line_users=%d bindings=%d', $campusId, count($lineUsers), $count));
            foreach ($apply ? $lineUsers : [] as $lineUserId => $siblings) {
                foreach ($siblings as [$sibling, $phone]) {
                    $writer->bind($sibling, (string) $lineUserId, 'contact_phone', 'line_bind_siblings', $phone);
                }
            }
        }
        $this->info(sprintf('mode=%s bindings=%d', $apply ? 'apply' : 'preview', $total));

        return self::SUCCESS;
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
