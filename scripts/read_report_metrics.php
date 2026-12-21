<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;

// CLI only. The caller supplies one fixed report name, never SQL or application code.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

function slowMetrics(Connection $db): array
{
    $config = $db->selectOne(
        'SELECT @@global.slow_query_log AS enabled, CAST(ROUND(@@global.long_query_time * 1000) AS UNSIGNED) AS threshold_ms'
    );
    $total = $db->selectOne("SHOW GLOBAL STATUS WHERE Variable_name = 'Slow_queries'");
    $active = $db->selectOne(
        'SELECT COUNT(*) AS n FROM information_schema.processlist WHERE db = DATABASE() AND command IN (?, ?) AND time > ?',
        ['Query', 'Execute', 3]
    );

    return [
        'enabled' => $config->enabled ?? null,
        'threshold_ms' => $config->threshold_ms ?? null,
        'active_over_3s' => $active->n ?? null,
        'slow_since_start' => $total->Value ?? null,
    ];
}

function packageMetrics(Connection $db): array
{
    $active = $db->table('StudentClass')->where('PackageID', '>', 0)->where('Stop', 0);
    $members = (clone $active)->select('ID');
    $packages = (clone $active)->select('PackageID')->groupBy('PackageID')->havingRaw('COUNT(*) > 1');
    $deductions = $db->table('session_deduction_ledger')->whereIn('student_class_id', $members);
    $partial = (clone $deductions)->where('minutes', '>', 0);

    return [
        'multi_member_packages' => $db->query()->fromSub($packages, 'groups_found')->count(),
        'partial_minutes_signal' => (clone $partial)->count(),
        'partial_minutes_reverse' => (clone $partial)->where('event_type', 'reverse')->count(),
        'null_minutes_deduct_blind_spot' => (clone $deductions)->where('event_type', 'deduct')->whereNull('minutes')->count(),
        'package_session_ledger_rows' => $active->exists() ? $db->table('package_session_ledger')->count() : 0,
        'personal_partial_member_courses' => (clone $partial)->distinct()->count('student_class_id'),
    ];
}

try {
    $kind = getenv('REPORT_KIND');
    if (!in_array($kind, ['slow-query', 'td059-decision-b'], true)) {
        throw new RuntimeException();
    }
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    (new LoadEnvironmentVariables())->bootstrap($app);
    (new LoadConfiguration())->bootstrap($app);
    (new DatabaseServiceProvider($app))->register();
    $db = $app['db']->connection();
    $pdo = $db->getPdo();
    if ($db->getDriverName() !== 'mysql' || $pdo->inTransaction()
        || $pdo->exec('SET TRANSACTION READ ONLY') === false) {
        throw new RuntimeException();
    }
    $db->beginTransaction();
    try {
        // The read/write split must not move a statement outside this transaction.
        if (!$pdo->inTransaction() || $db->getPdo() !== $pdo || $db->getReadPdo() !== $pdo) {
            throw new RuntimeException();
        }
        $values = $kind === 'slow-query' ? slowMetrics($db) : packageMetrics($db);
        foreach ($values as $key => $value) {
            if (!is_string($value) && !is_int($value)) {
                throw new RuntimeException();
            }
            $values[$key] = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($values[$key] === false) {
                throw new RuntimeException();
            }
        }
    } finally {
        $db->rollBack();
    }
    echo json_encode(['ok' => true, 'monitor' => $kind] + $values, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable) {
    exit(1);
}
