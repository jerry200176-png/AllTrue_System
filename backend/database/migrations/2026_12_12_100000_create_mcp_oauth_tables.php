<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** #6223 AI connector (MCP) sign-in. Additive only: two new tables, nullable columns on auth_tokens. Off by default (config/ai_mcp.php). */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('mcp_oauth_clients')) {
            Schema::create('mcp_oauth_clients', function (Blueprint $table) {
                $table->string('client_id', 64)->primary();
                $table->string('name', 120);
                $table->text('redirect_uris'); // JSON list, exact match on authorize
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
        $columns = ['scope' => 16, 'client_id' => 64, 'refresh_hash' => 64, 'prev_refresh_hash' => 64];
        Schema::table('auth_tokens', function (Blueprint $table) use ($columns) {
            foreach ($columns as $name => $length) {
                if (!Schema::hasColumn('auth_tokens', $name)) {
                    $column = $table->string($name, $length)->nullable();
                    if (str_ends_with($name, 'refresh_hash')) {
                        $column->index();
                    }
                }
            }
            if (!Schema::hasColumn('auth_tokens', 'refresh_expires_at')) {
                $table->timestamp('refresh_expires_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_oauth_codes');
        Schema::dropIfExists('mcp_oauth_clients');
        Schema::table('auth_tokens', function (Blueprint $table) {
            $table->dropIndex(['refresh_hash']);
            $table->dropIndex(['prev_refresh_hash']);
            $table->dropColumn(['prev_refresh_hash', 'refresh_hash', 'refresh_expires_at', 'client_id', 'scope']);
        });
    }
};
