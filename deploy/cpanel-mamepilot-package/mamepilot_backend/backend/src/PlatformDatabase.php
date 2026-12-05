<?php

declare(strict_types=1);

namespace App;

use PDO;

final class PlatformDatabase
{
    private ?PDO $pdo = null;

    public function __construct(private Config $config)
    {
    }

    public function connect(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $this->config->get('CENTRAL_DB_HOST', $this->config->get('DB_HOST', '127.0.0.1')),
            $this->config->get('CENTRAL_DB_PORT', $this->config->get('DB_PORT', '3306')),
            $this->config->get('CENTRAL_DB_NAME', 'mamepilot_platform')
        );

        $this->pdo = new PDO(
            $dsn,
            $this->config->get('CENTRAL_DB_USER', $this->config->get('DB_USER', 'root')) ?? 'root',
            $this->config->get('CENTRAL_DB_PASS', $this->config->get('DB_PASS', '')) ?? '',
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 5,
                PDO::ATTR_PERSISTENT => false,
            ]
        );
        $this->pdo->exec("SET time_zone = '+00:00'");
        $this->pdo->exec("SET NAMES utf8mb4");
        return $this->pdo;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $statement = $this->connect()->prepare($sql);
        $statement->execute($params);
        return $statement->fetchAll();
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        $statement = $this->connect()->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetch();
        return $row === false ? null : $row;
    }

    public function execute(string $sql, array $params = []): int
    {
        $statement = $this->connect()->prepare($sql);
        $statement->execute($params);
        return $statement->rowCount();
    }

    public function lastInsertId(): string
    {
        return $this->connect()->lastInsertId();
    }

    public function transaction(callable $callback): mixed
    {
        $pdo = $this->connect();
        $started = false;
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $started = true;
        }
        try {
            $result = $callback($pdo);
            if ($started && $pdo->inTransaction()) {
                $pdo->commit();
            }
            return $result;
        } catch (\Throwable $exception) {
            if ($started && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }
}
