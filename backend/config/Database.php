<?php
/**
 * Database — PDO wrapper for basketZA
 * Singleton pattern with prepared statement caching.
 */

declare(strict_types=1);

namespace BasketZA\Config;

use PDO;
use PDOException;

class Database
{
    private static ?Database $instance = null;
    private PDO $pdo;
    private array $stmtCache = [];

    private function __construct()
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            getenv('DB_HOST')   ?: 'localhost',
            getenv('DB_PORT')   ?: '5432',
            getenv('DB_NAME')   ?: 'basketza'
        );

        $this->pdo = new PDO(
            $dsn,
            getenv('DB_USER') ?: 'basketza',
            getenv('DB_PASS') ?: '',
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
    }

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** Execute a query and return all rows */
    public function fetchAll(string $sql, array $params = []): array
    {
        $stmt = $this->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /** Execute a query and return a single row */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $stmt = $this->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Execute a query and return the first column of the first row */
    public function fetchScalar(string $sql, array $params = []): mixed
    {
        $stmt = $this->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    /** Execute a write query, return affected rows */
    public function execute(string $sql, array $params = []): int
    {
        $stmt = $this->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    /** Execute an INSERT and return the last insert UUID */
    public function insert(string $sql, array $params = []): string
    {
        $stmt = $this->prepare($sql);
        $stmt->execute($params);
        return $this->pdo->lastInsertId();
    }

    /** Begin a transaction */
    public function beginTransaction(): void
    {
        $this->pdo->beginTransaction();
    }

    public function commit(): void
    {
        $this->pdo->commit();
    }

    public function rollback(): void
    {
        $this->pdo->rollBack();
    }

    private function prepare(string $sql): \PDOStatement
    {
        $key = md5($sql);
        if (!isset($this->stmtCache[$key])) {
            $this->stmtCache[$key] = $this->pdo->prepare($sql);
        }
        return $this->stmtCache[$key];
    }
}
