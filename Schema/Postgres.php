<?php

namespace Kanboard\Plugin\Lookout\Schema;

use PDO;

require_once __DIR__ . '/Tables.php';

const VERSION = 2;

function version_1(PDO $pdo): void
{
    create_tables($pdo, 'SERIAL PRIMARY KEY');
    foreach (indexes() as $name => [$table, $columns]) {
        $pdo->exec("CREATE INDEX IF NOT EXISTS $name ON $table ($columns)");
    }
}

function version_2(PDO $pdo): void
{
    create_page_tables($pdo, 'SERIAL PRIMARY KEY');
    foreach (page_indexes() as $name => [$table, $columns]) {
        $pdo->exec("CREATE INDEX IF NOT EXISTS $name ON $table ($columns)");
    }
}
