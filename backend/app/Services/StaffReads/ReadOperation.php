<?php

namespace App\Services\StaffReads;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request;

/** A bounded read for the authenticated staff member. The caller supplies validated business inputs only. */
interface ReadOperation
{
    public function input(JsonSchema $schema): array;

    public function output(JsonSchema $schema): array;

    public function read(Request $actor, array $input): array;
}
