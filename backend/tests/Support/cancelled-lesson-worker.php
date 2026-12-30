<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/alltrueTestDatabase.php';

$data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
alltrue_boot_race_worker($data);
Carbon::setTestNow(Carbon::parse('2026-12-25 09:00:00', 'Asia/Taipei'));
Http::preventStrayRequests();
DB::statement('SET SESSION innodb_lock_wait_timeout = 7');
alltrue_install_sql_pause($data['pause'] ?? null, 'Student lock did not resume');
if (isset($data['attempt'])) {
    DB::connection()->beforeExecuting(static function (string $sql) use ($data): void {
        $sql = strtolower($sql);
        if (str_contains($sql, $data['attempt_match'] ?? 'from `student`') && str_contains($sql, 'for update')) touch($data['attempt']);
    });
}
touch($data['started']);
[$path, $body] = $data['request'];
$request = Request::create($path, $data['request'][2] ?? 'POST', [], [], [], [
    'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer '.$data['token'],
], json_encode($body, JSON_THROW_ON_ERROR));
$response = app(Kernel::class)->handle($request);
if (isset($data['done'])) touch($data['done']);
echo json_encode(['status' => $response->getStatusCode(), 'code' => json_decode($response->getContent(), true)['code'] ?? null]);
