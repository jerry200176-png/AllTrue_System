<?php

// ABOUTME: Finds the standing rule, if any, that may approve a catalog entry in place of a person.
// ABOUTME: PopOperationService asks here so each rule keeps its own checks and kill switches and the service names none of them.

namespace App\Operations;

use App\Operations\Inapp\InappStandingPolicy;
use RuntimeException;

final class StandingPolicies
{
    /** null = no standing rule covers this entry: only the catalog's human roles can approve it. */
    public static function governing(array $entry, PopOperationCatalog $catalog): InappStandingPolicy|PackageTotalCutStandingPolicy|null
    {
        return match (true) {
            InappStandingPolicy::governs($entry) => new InappStandingPolicy($catalog),
            PackageTotalCutStandingPolicy::governs($entry) => new PackageTotalCutStandingPolicy($catalog),
            default => null,
        };
    }

    /** Called right before a policy-approved request runs. Throws when its rule was switched off since the approval. */
    public static function assertKillSwitchesOpen(array $entry, string $requestId, PopOperationCatalog $catalog): void
    {
        $policy = self::governing($entry, $catalog) ?? throw new RuntimeException('POP standing-policy approval is not valid here.');
        $policy instanceof InappStandingPolicy ? InappStandingPolicy::assertKillSwitchesOpen($requestId) : $policy->assertKillSwitchesOpen($requestId);
    }
}
