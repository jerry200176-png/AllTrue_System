<?php

use Illuminate\Support\Facades\DB;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/alltrueTestDatabase.php';

$data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
alltrue_boot_race_worker($data);
DB::statement('SET SESSION innodb_lock_wait_timeout = 10');
DB::beginTransaction();
try {
    // Make this the heavier transaction so InnoDB chooses the small repair as victim.
    $rows = [];
    foreach (range(9510, 9550) as $id) {
        $rows[] = ['id' => $id, 'name' => 'test', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1];
    }
    DB::table('Student')->insert($rows);
    touch($data['started']);
    $limit = microtime(true) + 12;
    while (!file_exists($data['release'])) {
        if (microtime(true) > $limit) throw new RuntimeException('No receipt attempt within worker deadline.');
        usleep(5000);
    }
    // The repair still holds this lock when it tries to read our row.
    if ($data['cycle']) DB::table('StudentClass')->where('ID', 9101)->lockForUpdate()->first();
} finally {
    DB::rollBack();
}
echo json_encode(['rolled_back' => true], JSON_THROW_ON_ERROR);
