<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * #4286 step 4: drop the rank/XP tables. Founder 2026-12-10 removed the whole rank/XP system and on 2026-12-11
 * approved dropping its tables. #6183 stopped every write and read; #6208 deleted the models. No foreign keys
 * point at either table. The rows (XP history) are discarded on purpose; the pre-deploy backup keeps a copy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('user_engagement_xp_events');
        Schema::dropIfExists('user_engagement');
    }

    // One-way: nothing reads these tables; the 2026_05_10 create migrations keep the old shape.
    public function down(): void
    {
    }
};
