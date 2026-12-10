<?php

/** Read-only checks against the staged Laravel release's database connection. */

function learningLoopSchemaReady(PDO $pdo): bool
{
    $columns = $pdo->query(<<<'SQL'
        SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'LearningRecord'
          AND COLUMN_NAME IN ('StuckPoints', 'Remedy', 'NextCheck', 'CheckResult',
                              'CheckOfRecordID', 'CheckedText', 'CheckedRemedy')
        SQL)->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);

    $expected = [
        'StuckPoints' => 'text',
        'Remedy' => 'text',
        'NextCheck' => 'text',
        'CheckResult' => 'varchar(16)',
        'CheckOfRecordID' => 'bigint unsigned',
        'CheckedText' => 'text',
        'CheckedRemedy' => 'text',
    ];
    foreach ($expected as $name => $type) {
        $column = $columns[$name] ?? null;
        if ($column === null || $column['IS_NULLABLE'] !== 'YES'
            || !in_array($column['COLUMN_DEFAULT'], [null, 'NULL'], true)) {
            return false;
        }
        // MariaDB may report the integer's display width, which has no effect on its type.
        $actualType = preg_replace('/^bigint\([0-9]+\) unsigned$/D', 'bigint unsigned', $column['COLUMN_TYPE']);
        if ($actualType !== $type) {
            return false;
        }
    }
    return true;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        $mode = $argv[1] ?? '';
        if (PHP_SAPI !== 'cli' || count($argv) !== 2 || !in_array($mode, ['--connection', '--learning-loop'], true)) {
            throw new RuntimeException('invalid_mode');
        }

        $backend = dirname(__DIR__, 2).'/backend';
        require $backend.'/vendor/autoload.php';
        $app = require $backend.'/bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $db = $app['db']->connection();
        $config = $db->getConfig();
        // Match the endpoint used by the existing pre-migration backup.
        if ($app['db']->getDefaultConnection() !== 'mysql' || $db->getName() !== 'mysql'
            || ($config['host'] ?? null) !== '127.0.0.1'
            || (string) ($config['port'] ?? '') !== '3306' || $db->getTablePrefix() !== ''
            || !empty($config['url']) || !empty($config['unix_socket'])) {
            throw new RuntimeException('backup_endpoint_mismatch');
        }

        $writer = $db->getPdo();
        if ($writer->query('SELECT DATABASE()')->fetchColumn() !== 'AllTrue') {
            throw new RuntimeException('backup_database_mismatch');
        }
        if ($mode === '--learning-loop') {
            $reader = $db->getReadPdo();
            if (!learningLoopSchemaReady($writer) || ($reader !== $writer
                && ($reader->query('SELECT DATABASE()')->fetchColumn() !== 'AllTrue' || !learningLoopSchemaReady($reader)))) {
                throw new RuntimeException('schema_not_ready');
            }
        }
        echo "staged_schema=ready\n";
    } catch (Throwable $error) {
        // Exception details can contain configuration or SQL. Keep the deploy log bounded.
        fwrite(STDERR, "staged_schema=hold\n");
        exit(1);
    }
}
