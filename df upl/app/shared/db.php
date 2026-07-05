<?php
/**
 * shared/db.php — single PDO connection + query helper.
 *
 * Rule for the whole codebase: EVERY query goes through q() (or a prepared
 * statement) with ? / :named placeholders. Never concatenate input into SQL.
 */

declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_NAME);

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,   // true prepared statements
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);
        // Consistent timezone for all date math (IST).
        $pdo->exec("SET time_zone = '+05:30'");
    } catch (PDOException $e) {
        // Never leak credentials/DSN to the client.
        error_log('[DB] connection failed: ' . $e->getMessage());
        http_response_code(500);
        exit(defined('APP_DEBUG') && APP_DEBUG ? 'DB error: ' . $e->getMessage() : 'Service temporarily unavailable.');
    }

    return $pdo;
}

/**
 * Prepared-statement helper.
 *   q('SELECT * FROM dealers WHERE id = ?', [$id])->fetch();
 */
function q(string $sql, array $params = []): PDOStatement
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

/** Fetch a single row (or null). */
function q_one(string $sql, array $params = []): ?array
{
    $row = q($sql, $params)->fetch();
    return $row === false ? null : $row;
}

/** Fetch a single scalar value (or null). */
function q_val(string $sql, array $params = [])
{
    $val = q($sql, $params)->fetchColumn();
    return $val === false ? null : $val;
}

/** Run a closure inside a transaction; commits on success, rolls back on throw. */
function tx(callable $fn)
{
    $pdo = db();
    // Guard against nested transactions.
    if ($pdo->inTransaction()) {
        return $fn($pdo);
    }
    $pdo->beginTransaction();
    try {
        $result = $fn($pdo);
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
