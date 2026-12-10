<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PairingCredentialsSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_table_keeps_only_a_hash_and_refuses_a_duplicate_code(): void
    {
        $this->assertTrue(Schema::hasColumns('pairing_credentials', [
            'id', 'student_id', 'campus_id', 'token_hash', 'expires_at', 'created_by', 'used_at', 'binding_id', 'revoked_at', 'revoked_by', 'created_at',
        ]));
        // Nothing that could hold the raw code or who sent it.
        $this->assertSame([], array_values(array_intersect(Schema::getColumnListing('pairing_credentials'), ['token', 'code', 'line_user_id', 'LineUserID'])));

        $row = ['student_id' => 1, 'campus_id' => 1, 'token_hash' => hash('sha256', 'a'), 'expires_at' => now()->addDay()];
        DB::table('pairing_credentials')->insert($row);
        $this->expectException(QueryException::class);
        DB::table('pairing_credentials')->insert($row);
    }
}
