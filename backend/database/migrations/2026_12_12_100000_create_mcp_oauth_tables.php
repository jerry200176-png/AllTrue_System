<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #6223 AI connector (MCP) sign-in. Additive only: two new tables, four nullable columns on auth_tokens.
 * Off by default (config/ai_mcp.php); nothing reads these until the flag is on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('mcp_oauth_clients')) {
            Schema::create('mcp_oauth_clients', function (Blueprint $table) {
                $table->string('client_id', 64)->primary();
                $table->string('name', 120);
                $table->text('redirect_uris'); // JSON list, exact-match on authorize
                $table->timestamp('created_at')->nullable();
            });
        }
        if (!Schema::hasTable('mcp_oauth_codes')) {
            Schema::create('mcp_oauth_codes', function (Blueprint $table) {
                $table->string('code_hash', 64)->primary(); // sha256 of the one-time code
                $table->string('client_id', 64);
                $table->unsignedBigInteger('user_id');
                $table->string('redirect_uri', 1024);
                $table->string('code_challenge', 64);
                $table->timestamp('expires_at');
                $table->timestamp('used_at')->nullable();
            });
        }
        if (Schema::hasTable('auth_tokens')) {
            Schema::table('auth_tokens', function (Blueprint $table) {
                if (!Schema::hasColumn('auth_tokens', 'scope')) {
                    $table->string('scope', 16)->nullable();
                }
                if (!Schema::hasColumn('auth_tokens', 'client_id')) {
                    $table->string('client_id', 64)->nullable();
                }
                if (!Schema::hasColumn('auth_tokens', 'refresh_hash')) {
                    $table->string('refresh_hash', 64)->nullable()->index();
                }
                if (!Schema::hasColumn('auth_tokens', 'refresh_expires_at')) {
                    $table->timestamp('refresh_expires_at')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_oauth_codes');
        Schema::dropIfExists('mcp_oauth_clients');
        if (Schema::hasTable('auth_tokens')) {
            Schema::table('auth_tokens', function (Blueprint $table) {
                $table->dropIndex(['refresh_hash']);
                $table->dropColumn(['refresh_hash', 'refresh_expires_at', 'client_id', 'scope']);
            });
        }
    }
};
