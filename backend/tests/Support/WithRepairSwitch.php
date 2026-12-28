<?php

namespace Tests\Support;

use Closure;
use RuntimeException;

/** Limit the test fixture to one call, including when a command or assertion throws. */
trait WithRepairSwitch
{
    private function withRepairSwitch(bool $enabled, Closure $operation): mixed
    {
        $key = 'ALLOW_PROD_REPAIR';
        $process = getenv($key);
        $env = array_intersect_key($_ENV, [$key => true]);
        $server = array_intersect_key($_SERVER, [$key => true]);

        try {
            if (!putenv($enabled ? $key.'=1' : $key)) {
                throw new RuntimeException('Could not isolate the repair switch for this test.');
            }
            if ($enabled) {
                $_ENV[$key] = $_SERVER[$key] = '1';
            } else {
                unset($_ENV[$key], $_SERVER[$key]);
            }

            return $operation();
        } finally {
            unset($_ENV[$key], $_SERVER[$key]);
            $_ENV += $env;
            $_SERVER += $server;
            if (!putenv($process === false ? $key : $key.'='.$process)) {
                throw new RuntimeException('Could not restore the test process environment.');
            }
        }
    }
}
