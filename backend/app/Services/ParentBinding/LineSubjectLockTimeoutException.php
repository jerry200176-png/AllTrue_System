<?php

namespace App\Services\ParentBinding;

/** Thrown when acquiring the per-LINE MySQL advisory lock times out. */
final class LineSubjectLockTimeoutException extends \RuntimeException
{
}
