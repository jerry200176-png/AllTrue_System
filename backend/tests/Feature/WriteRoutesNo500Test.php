<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * #6197 step 1: every API write route, called by a super admin with an empty body and a missing id, answers with a
 * 4xx (validation, not found, forbidden) and never a 500. #6194 (empty campus form -> 500 on every save) is this shape.
 * tests/Fixtures/write_routes_500_baseline.txt lists the routes that still 500 (lines are only deleted); a new 500
 * fails, and so does a listed route that no longer 500s, so the list shrinks as each is fixed.
 * ponytail: one empty body per route, not generated inputs (schemathesis); widen when this list is empty.
 */
class WriteRoutesNo500Test extends TestCase
{
    use RefreshDatabase;

    public function test_write_routes_never_answer_500_to_an_empty_body(): void
    {
        config(['app.debug' => true]); // the failure list shows each exception class and message
        Http::fake();
        Queue::fake();
        Mail::fake();
        Notification::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        $user = User::create(['LoginName' => 'no500-' . uniqid() . '@test.com', 'Name' => 'Super', 'PSW' => 'secret', 'type' => 'S', 'phone' => 912000002]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        $failing = [];
        $detail = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (!str_starts_with($route->uri(), 'api/')) {
                continue;
            }
            foreach (array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) as $method) {
                $uri = '/' . preg_replace('/\{[^}]+\}/', '999999', $route->uri());
                $res = $this->withToken($token)->json($method, $uri, []);
                if ($res->getStatusCode() >= 500) {
                    $key = $method . ' ' . $route->uri();
                    $failing[] = $key;
                    $detail[] = $key . '  ' . class_basename((string) $res->json('exception')) . ': ' . mb_substr((string) $res->json('message'), 0, 140);
                }
            }
        }
        sort($failing);
        $baseline = array_values(array_filter(
            array_map('trim', file(base_path('tests/Fixtures/write_routes_500_baseline.txt'), FILE_IGNORE_NEW_LINES) ?: []),
            static fn (string $line): bool => $line !== '' && !str_starts_with($line, '#')
        ));

        $this->assertSame([], array_values(array_diff($failing, $baseline)),
            "New 500s on an empty body (fix them; never add to the baseline):\n" . implode("\n", $detail));
        $this->assertSame([], array_values(array_diff($baseline, $failing)),
            'These no longer 500: delete their lines from tests/Fixtures/write_routes_500_baseline.txt.');
    }
}
