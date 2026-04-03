<?php

class Database {
    private static $instance = null;
    private $connection;
    private $isMysql = false;

    private function __construct() {
        $config = getDbConfig();
        
        if (empty($config)) {
            throw new Exception('Database not configured');
        }

        $this->isMysql = true;
        $this->connection = new mysqli(
            $config['host'],
            $config['username'],
            $config['password'],
            $config['database'],
            $config['port'] ?? 3306
        );

        if ($this->connection->connect_error) {
            throw new Exception('Database connection failed: ' . $this->connection->connect_error);
        }

        $this->connection->set_charset('utf8mb4');
    }

    public static function getInstance(): Database {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function prepare(string $sql): mysqli_stmt {
        $stmt = $this->connection->prepare($sql);
        if (!$stmt) {
            throw new Exception('Prepare failed: ' . $this->connection->error);
        }
        return $stmt;
    }

    public function query(string $sql) {
        $result = $this->connection->query($sql);
        if (!$result) {
            throw new Exception('Query failed: ' . $this->connection->error);
        }
        return $result;
    }

    public function lastInsertId(): int {
        return $this->connection->insert_id;
    }

    public function escape(string $value): string {
        return $this->connection->real_escape_string($value);
    }

    public function close() {
        if ($this->connection) {
            $this->connection->close();
        }
    }

    public function fetchAll(mysqli_stmt $stmt): array {
        $result = $stmt->get_result();
        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        return $rows;
    }

    public function fetchOne(mysqli_stmt $stmt): ?array {
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        return $row ?: null;
    }
}

function getDb(): Database {
    return Database::getInstance();
}