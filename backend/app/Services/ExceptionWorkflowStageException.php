<?php

namespace App\Services;

/** A refusal in the leave teacher stage; the controller renders it as {code, message} with this status. */
final class ExceptionWorkflowStageException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status, public readonly string $errorCode)
    {
        parent::__construct($message);
    }
}
