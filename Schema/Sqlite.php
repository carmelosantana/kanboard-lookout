<?php

namespace Kanboard\Plugin\Lookout\Schema;

use PDO;

require_once __DIR__ . '/Tables.php';

const VERSION = 1;

function version_1(PDO $pdo): void
{
    create_tables($pdo, 'INTEGER PRIMARY KEY AUTOINCREMENT');
    foreach (indexes() as $name => [$table, $columns]) {
        $pdo->exec("CREATE INDEX IF NOT EXISTS $name ON $table ($columns)");
    }
}
