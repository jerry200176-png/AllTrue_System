<?php

use App\Services\PackageSessionBatchService;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/alltrueTestDatabase.php';

$data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
try { alltrue_boot_race_worker($data); } catch (InvalidArgumentException $e) { exit(90); }
DB::purge();
DB::statement('SET SESSION innodb_lock_wait_timeout = 5');
alltrue_install_sql_pause($data['pause'] ?? null, 'Isolated booking barrier timed out');
request()->attributes->set('auth_user', (object) ['id' => $data['actor']]);
file_put_contents($data['connection_file'], (string) DB::selectOne('SELECT CONNECTION_ID() AS id')->id);
touch($data['started']);
$result = app(PackageSessionBatchService::class)->evaluate($data['id'], $data['slots'], $data['actor'], [1], $data['digest']);
echo json_encode($result, JSON_THROW_ON_ERROR);
