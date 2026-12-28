<?php

namespace App\Exceptions;

/** The current feedback transaction must release all locks and authorize afresh. */
final class FeedbackBusy extends \RuntimeException
{
}
