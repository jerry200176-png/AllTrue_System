<?php

namespace App\Exceptions;

use RuntimeException;

class SessionAlreadyStartedException extends RuntimeException
{
    public function __construct(string $message = '這堂課已經開始了，請直接和分校聯絡，由分校幫您處理。')
    {
        parent::__construct($message);
    }
}
