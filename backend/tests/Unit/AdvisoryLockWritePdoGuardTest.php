<?php

namespace Tests\Unit;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;

/**
 * Guard against #6827-class lock leaks & self-deadlocks across backend/app/:
 * config/database.php configures sticky read/write PDOs ('read' => [], 'write' => [], 'sticky' => true),
 * so any MySQL/MariaDB GET_LOCK() / RELEASE_LOCK() call via DB::selectOne()/select() without an
 * explicit $useReadPdo = false acquires on the read PDO and then leaks on the write PDO after any write.
 */
final class AdvisoryLockWritePdoGuardTest extends TestCase
{
    public function test_every_advisory_lock_call_in_app_pins_use_read_pdo_to_false(): void
    {
        $root = base_path('app');
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
        $violations = [];
        $checkedCalls = 0;

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            if ($source === false || (!str_contains($source, 'GET_LOCK(') && !str_contains($source, 'RELEASE_LOCK('))) {
                continue;
            }

            $relPath = str_replace(base_path() . DIRECTORY_SEPARATOR, '', $file->getPathname());
            // Match ->selectOne(...) or ::selectOne(...) or ->select(...) / ::select(...) containing GET_LOCK( or RELEASE_LOCK(
            if (preg_match_all('/(?:->|::)select(?:One)?\s*\([^;]*?(?:GET_LOCK|RELEASE_LOCK)\s*\([^;]*?\)\s*;/s', $source, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as [$call, $offset]) {
                    $checkedCalls++;
                    $line = substr_count(substr($source, 0, $offset), "\n") + 1;
                    // Require explicit third argument `false` or named `useReadPdo: false` before the closing `)`.
                    if (!preg_match('/,\s*(?:useReadPdo\s*:\s*)?false\s*\)\s*;$/s', $call)) {
                        $violations[] = "{$relPath}:{$line}: {$call}";
                    }
                }
            }
        }

        $this->assertGreaterThanOrEqual(8, $checkedCalls, 'Expected to audit LineSubjectAccessLock + PopOperationService + InappStandingPolicy lock calls.');
        $this->assertSame([], $violations, "Found MySQL advisory lock call(s) missing \$useReadPdo = false:\n" . implode("\n", $violations));
    }
}
