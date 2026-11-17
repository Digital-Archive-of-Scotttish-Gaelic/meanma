<?php

declare(strict_types=1);

namespace migrations;

use PDO;
use RuntimeException;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * Requires a write freeze across the three tables. MySQL commits each ALTER independently.
 */
function migrateParentChildTextIdentifiers(PDO $db, int $lockWaitSeconds = 10): array
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql' || $db->inTransaction()) {
        throw new RuntimeException('Use a dedicated MySQL connection outside a transaction.');
    }
    $server = $db->query('SELECT DATABASE(), VERSION(), @@SESSION.lock_wait_timeout')->fetch(PDO::FETCH_NUM);
    [$schema, $version, $previousTimeout] = $server;
    if (!$schema || !preg_match('/\A(?:8|9)\./', $version) || stripos($version, 'MariaDB') !== false
        || !$db->query("SHOW COLLATION LIKE 'utf8mb4_0900_bin'")->fetch()) {
        throw new RuntimeException('Select a MySQL 8 or 9 database supporting utf8mb4_0900_bin.');
    }
    if ($lockWaitSeconds < 1 || $lockWaitSeconds > 60) {
        throw new RuntimeException('Use a metadata lock timeout between 1 and 60 seconds.');
    }

    $lock = 'meanma-text-id:' . substr(hash('sha256', $schema), 0, 40);
    $statement = $db->prepare('SELECT GET_LOCK(?, ?)');
    $statement->execute([$lock, $lockWaitSeconds]);
    $acquired = (int)$statement->fetchColumn() === 1;
    $statement->closeCursor();
    if (!$acquired) {
        throw new RuntimeException('Could not acquire the text identifier migration lock.');
    }

    $targets = [
        'text' => ['id' => ['varchar(50)', 'NO'], 'partOf' => ['varchar(255)', 'YES']],
        'text_writer' => ['text_id' => ['varchar(255)', 'NO']],
        'slips' => ['text_id' => ['varchar(255)', 'NO']],
    ];
    $changed = [];
    try {
        $db->exec('SET SESSION lock_wait_timeout = ' . $lockWaitSeconds);
        $metadata = $db->query(<<<SQL
            SELECT c.TABLE_NAME, c.COLUMN_NAME, c.COLUMN_TYPE, c.IS_NULLABLE, c.CHARACTER_SET_NAME,
                   c.COLLATION_NAME, c.COLUMN_DEFAULT, c.EXTRA, c.COLUMN_COMMENT, t.ENGINE
            FROM information_schema.COLUMNS c JOIN information_schema.TABLES t
              ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME
            WHERE c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME IN ('text', 'text_writer', 'slips')
            SQL)->fetchAll(PDO::FETCH_ASSOC);
        $columns = [];
        foreach ($metadata as $column) {
            $columns[$column['TABLE_NAME']][$column['COLUMN_NAME']] = $column;
        }

        $plan = [];
        foreach ($targets as $table => $definitions) {
            foreach ($definitions as $name => $target) {
                $column = $columns[$table][$name] ?? null;
                if (!$column || $column['ENGINE'] !== 'InnoDB' || $column['IS_NULLABLE'] !== $target[1]) {
                    throw new RuntimeException("Unexpected definition for $table.$name.");
                }
                if (columnAtTarget($column, $target)) {
                    continue;
                }
                $legacyInteger = $table === 'text' && $name === 'id' && $column['COLUMN_TYPE'] === 'int unsigned';
                $legacyString = $column['COLUMN_TYPE'] === $target[0]
                    && in_array($column['CHARACTER_SET_NAME'], ['utf8mb3', 'utf8mb4'], true);
                if ((!$legacyInteger && !$legacyString) || $column['COLUMN_DEFAULT'] !== null
                    || $column['EXTRA'] !== '' || $column['COLUMN_COMMENT'] !== '') {
                    throw new RuntimeException("Unsupported source definition for $table.$name.");
                }
                $plan[$table][$name] = "MODIFY `$name` {$target[0]} CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin "
                    . ($target[1] === 'YES' ? 'NULL' : 'NOT NULL');
            }
        }
        $primary = ['text' => 'id', 'text_writer' => 'id', 'slips' => 'auto_id'];
        $beforeIndexes = migrationIndexes($db);
        foreach ($primary as $table => $key) {
            $parts = array_values(array_filter($beforeIndexes, static fn(array $index): bool =>
                $index['TABLE_NAME'] === $table && $index['INDEX_NAME'] === 'PRIMARY'));
            if (count($parts) !== 1 || $parts[0]['COLUMN_NAME'] !== $key
                || (int)$parts[0]['SEQ_IN_INDEX'] !== 1 || (int)$parts[0]['NON_UNIQUE'] !== 0
                || $parts[0]['SUB_PART'] !== null || $parts[0]['EXPRESSION'] !== null) {
                throw new RuntimeException("Expected a single-column primary key on $table.$key.");
            }
        }

        // Check dependencies even when every column is already at the target definition.
        $keys = $db->query(<<<SQL
            SELECT TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_SCHEMA, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE REFERENCED_TABLE_NAME IS NOT NULL
              AND (TABLE_SCHEMA = DATABASE() OR REFERENCED_TABLE_SCHEMA = DATABASE())
            SQL)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($keys as $key) {
            if (($key['TABLE_SCHEMA'] === $schema && isset($targets[$key['TABLE_NAME']][$key['COLUMN_NAME']]))
                || ($key['REFERENCED_TABLE_SCHEMA'] === $schema
                    && isset($targets[$key['REFERENCED_TABLE_NAME']][$key['REFERENCED_COLUMN_NAME']]))) {
                throw new RuntimeException('A foreign key involves a text identifier column. Review the dependency before migrating.');
            }
        }

        $checks = $db->query("SELECT TABLE_NAME FROM information_schema.TABLE_CONSTRAINTS
            WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = 'CHECK'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($targets as $table => $definitions) {
            if (in_array($table, $checks, true)) {
                throw new RuntimeException("Review CHECK constraints on $table before migrating.");
            }
            foreach ($columns[$table] as $column) {
                if (preg_match('/(?:VIRTUAL|STORED) GENERATED/', $column['EXTRA'])) {
                    throw new RuntimeException("Review generated columns on $table before migrating.");
                }
            }
            foreach ($beforeIndexes as $index) {
                if ($index['TABLE_NAME'] !== $table) {
                    continue;
                }
                $name = $index['COLUMN_NAME'];
                // The supported starting schema indexes only text.id among the converted columns.
                if (isset($plan[$table]) && ($index['EXPRESSION'] !== null || (isset($plan[$table][$name]) && !(
                    $table === 'text' && $name === 'id' && $index['INDEX_NAME'] === 'PRIMARY'
                    && $index['SEQ_IN_INDEX'] == 1 && $index['SUB_PART'] === null
                )))) {
                    throw new RuntimeException("Review index {$index['INDEX_NAME']} on $table before migrating.");
                }
            }
        }

        $before = textIdentifierData($db, $primary);
        foreach ($plan as $table => $changes) {
            $sql = "ALTER TABLE `$table` " . implode(', ', $changes);
            $db->exec($sql . ($table === 'text' ? ', ALGORITHM=COPY' : ''));
            $changed[] = $table;
        }
        foreach ($targets as $table => $definitions) {
            $statement = $db->prepare('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, CHARACTER_SET_NAME, COLLATION_NAME
                FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
            $statement->execute([$table]);
            $after = array_column($statement->fetchAll(PDO::FETCH_ASSOC), null, 'COLUMN_NAME');
            foreach ($definitions as $name => $target) {
                if (!columnAtTarget($after[$name] ?? [], $target)) {
                    throw new RuntimeException("Verification failed for $table.$name.");
                }
            }
        }
        if ($beforeIndexes !== migrationIndexes($db) || $before !== textIdentifierData($db, $primary)) {
            throw new RuntimeException('Index or data verification failed. Keep writes frozen and compare the backup.');
        }
        return ['changed' => $changed, 'rows' => array_map(static fn(array $result): int => $result['rows'], $before)];
    } catch (\PDOException $error) {
        $tables = $changed === [] ? 'none' : implode(', ', $changed);
        throw new RuntimeException(
            "Database operation failed (SQLSTATE {$error->getCode()}). Completed ALTERs: $tables. "
            . 'Keep writes frozen and inspect the schema before retrying.',
            0,
            $error
        );
    } finally {
        try {
            $db->exec('SET SESSION lock_wait_timeout = ' . (int)$previousTimeout);
        } finally {
            $release = $db->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lock]);
            $release->closeCursor();
        }
    }
}

function columnAtTarget(array $column, array $target): bool
{
    return ($column['COLUMN_TYPE'] ?? null) === $target[0] && $column['IS_NULLABLE'] === $target[1]
        && $column['CHARACTER_SET_NAME'] === 'utf8mb4' && $column['COLLATION_NAME'] === 'utf8mb4_0900_bin';
}

function migrationIndexes(PDO $db): array
{
    return $db->query(<<<SQL
        SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, COLLATION, SUB_PART,
               INDEX_TYPE, IS_VISIBLE, EXPRESSION, INDEX_COMMENT
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('text', 'text_writer', 'slips')
        ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX
        SQL)->fetchAll(PDO::FETCH_ASSOC);
}

function textIdentifierData(PDO $db, array $primary): array
{
    $buffered = class_exists(\Pdo\Mysql::class) ? \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
    $db->setAttribute($buffered, false);
    $results = [];
    try {
        foreach ($primary as $table => $key) {
            $statement = $db->query("SELECT * FROM `$table` ORDER BY BINARY CAST(`$key` AS CHAR)");
            $hash = hash_init('sha256');
            $count = 0;
            try {
                while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
                    $row = array_map(static fn($value) => $value === null ? null : (string)$value, $row);
                    hash_update($hash, serialize($row));
                    ++$count;
                }
            } finally {
                $statement->closeCursor();
            }
            $results[$table] = ['rows' => $count, 'sha256' => hash_final($hash)];
        }
    } finally {
        $db->setAttribute($buffered, true);
    }
    return $results;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        chdir(dirname(__DIR__));
        require_once __DIR__ . '/../includes/applicationBootstrap.php';
        // Use UTF-8 across both sides of the conversion when verifying data.
        $db = (new \models\database())->getDatabaseHandle();
        $db->exec('SET NAMES utf8mb4');
        $result = migrateParentChildTextIdentifiers($db);
        echo 'Parent-child text identifier migration verified. ', json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
    } catch (\Throwable $error) {
        $message = $error instanceof \PDOException
            ? 'Database connection or preflight failed (SQLSTATE ' . $error->getCode() . ').'
            : $error->getMessage();
        fwrite(STDERR, 'Migration failed: ' . $message . PHP_EOL);
        exit(1);
    }
}
