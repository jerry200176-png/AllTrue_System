<?php

namespace Tests\Feature;

use App\Services\StaffReads\SearchHelp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\Concerns\BuildsMcpClient;
use Tests\TestCase;

final class SearchHelpCurrentAnswerTest extends TestCase
{
    use BuildsMcpClient;
    use RefreshDatabase;

    private const CURRENT = '「需核對（舊資料標已收，查無收款）」怎麼處理才算入帳？';
    private const RETIRED = '舊資料已收不再待確認';

    public function test_old_paid_terms_find_current_guidance_without_the_competing_announcement(): void
    {
        config(['ai_mcp.enabled' => true]);
        $director = $this->connect($this->allowedUser())['access_token'];
        foreach (['已收（舊資料）', '已收(舊資料)', self::RETIRED, '勾了已繳為什麼還要核對', '月對帳表怎麼還有需核對'] as $query) {
            $results = $this->tool($director, 'search_help', ['query' => $query, 'limit' => 10])['results'];
            self::assertSame(self::CURRENT, $results[0]['title'] ?? null, $query);
            self::assertNotContains(self::RETIRED, array_column($results, 'title'));
            self::assertStringContainsString('月對帳表會顯示「需核對」', $results[0]['text']);
            self::assertStringContainsString('請勿重複收錢', $results[0]['text']);
            self::assertStringContainsString('已收過，補登收款', $results[0]['text']);
            self::assertStringContainsString('不確定有沒有收過，先不要按', $results[0]['text']);
            self::assertSame(['title', 'date', 'text'], array_keys($results[0]));
        }
    }

    public function test_cached_catalog_respects_roles_and_keeps_unrelated_updates(): void
    {
        $help = new SearchHelp();
        $read = static function (string $role, string $query) use ($help): array {
            $request = Request::create('/');
            $request->attributes->set('auth_role', $role);

            return array_column($help->read($request, ['query' => $query, 'limit' => 10])['results'], 'title');
        };

        foreach (['director', 'teacher', 'parent', 'super_admin', 'teacher', 'director'] as $role) {
            $titles = $read($role, self::RETIRED);
            self::assertNotContains(self::RETIRED, $titles);
            self::assertSame(in_array($role, ['director', 'super_admin'], true), in_array(self::CURRENT, $titles, true));
        }
        self::assertContains('結案欠款可確認不收', $read('director', '結案欠款可確認不收'));
        self::assertContains(self::CURRENT, $read('director', '補登收款在哪裡'));
    }
}
