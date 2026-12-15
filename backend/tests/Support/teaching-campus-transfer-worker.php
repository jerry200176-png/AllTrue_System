<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/alltrueTestDatabase.php';

$data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
alltrue_boot_race_worker($data);
alltrue_install_sql_pause($data['pause'] ?? null, 'Campus transfer did not resume');
if (isset($data['attempt'])) {
    DB::connection()->beforeExecuting(function (string $sql) use ($data): void {
        $sql = strtolower($sql);
        if (str_contains($sql, isset($data['room']) ? 'from `rooms`' : 'from `user`') && (str_contains($sql, 'for update')
            || (isset($data['renewal']) && str_contains($sql, 'lock in share mode')))) {
            touch($data['attempt']);
        }
    });
}
touch($data['started']);
$renewal = $data['renewal'] ?? null;
$path = $renewal === null ? '' : (isset($renewal['state_hash']) ? '/renewal-confirm' : '/purchase-batch');
$request = Request::create('/api/v1/student-classes/'.$data['course'].$path, $renewal === null ? 'PUT' : 'POST', [], [], [], [
    'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer '.$data['token'],
], json_encode($renewal ?? ['teaching_campus_id' => 13, 'teacher_id' => $data['teacher']]
    + (isset($data['room']) ? ['room_id' => $data['room']] : []), JSON_THROW_ON_ERROR));
$response = app(Kernel::class)->handle($request);
$body = json_decode($response->getContent(), true);
echo json_encode(['status' => $response->getStatusCode(), 'conflict' => $body['conflicts'][0]['type'] ?? null]);
