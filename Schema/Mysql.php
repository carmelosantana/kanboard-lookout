<?php

namespace Kanboard\Plugin\Lookout\Schema;

use PDO;

require_once __DIR__ . '/Tables.php';

const VERSION = 2;

function version_1(PDO $pdo): void
{
    create_tables($pdo, 'INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY', ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    add_indexes($pdo, indexes());
}

function version_2(PDO $pdo): void
{
    create_page_tables($pdo, 'INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY', ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    add_indexes($pdo, page_indexes());
}

/** MySQL has no CREATE INDEX IF NOT EXISTS, so ask first. @param array<string, array{string, string}> $indexes */
function add_indexes(PDO $pdo, array $indexes): void
{
    $known = $pdo->prepare('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?');
    foreach ($indexes as $name => [$table, $columns]) {
        $known->execute([$table, $name]);
        if ((int) $known->fetchColumn() === 0) {
            $pdo->exec("CREATE INDEX $name ON $table ($columns)");
        }
    }
}
