<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class UserEngagementSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_rank_and_xp_tables_are_dropped(): void
    {
        // #4286: the rank/XP system, its readers and its models are gone (Founder 2026-12-10, drop approved 2026-12-11).
        foreach (['user_engagement', 'user_engagement_xp_events'] as $dropped) {
            $this->assertFalse(Schema::hasTable($dropped), $dropped);
        }
    }
}
