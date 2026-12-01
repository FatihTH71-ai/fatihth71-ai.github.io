<?php

declare(strict_types=1);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

final class MysqliResult {
    public function __construct(private mysqli_result $result) {}

    public function fetch(): array|false {
        return $this->result->fetch_assoc();
    }

    public function fetchAll(): array {
        return $this->result->fetch_all(MYSQLI_ASSOC);
    }
}

final class MysqliStatement {
    private array $boundValues = [];
    private ?mysqli_result $result = null;

    public function __construct(private mysqli_stmt $statement) {}

    public function bindValue(int $position, mixed $value, ?int $type = null): bool {
        $this->boundValues[$position - 1] = $value;
        return true;
    }

    public function execute(array $params = []): bool {
        if ($params === []) {
            $params = $this->boundValues;
            ksort($params);
            $params = array_values($params);
        }

        if ($params !== []) {
            $types = '';
            $values = [];
            foreach ($params as $index => $value) {
                if (is_int($value) || is_bool($value)) {
                    $types .= 'i';
                    $values[$index] = (int) $value;
                } elseif (is_float($value)) {
                    $types .= 'd';
                    $values[$index] = $value;
                } else {
                    $types .= 's';
                    $values[$index] = $value === null ? null : (string) $value;
                }
            }
            $references = [];
            foreach ($values as $index => &$value) $references[$index] = &$value;
            unset($value);
            $this->statement->bind_param($types, ...$references);
        }

        $executed = $this->statement->execute();
        $this->result = $this->statement->field_count > 0
            ? $this->statement->get_result()
            : null;
        return $executed;
    }

    public function fetch(): array|false {
        return $this->result?->fetch_assoc() ?? false;
    }

    public function fetchAll(): array {
        return $this->result?->fetch_all(MYSQLI_ASSOC) ?? [];
    }

    public function rowCount(): int {
        return $this->statement->affected_rows;
    }
}

final class MysqliConnection {
    public function __construct(private mysqli $connection) {}

    public function prepare(string $sql): MysqliStatement {
        return new MysqliStatement($this->connection->prepare($sql));
    }

    public function query(string $sql): MysqliResult|bool {
        $result = $this->connection->query($sql);
        return $result instanceof mysqli_result ? new MysqliResult($result) : $result;
    }

    public function exec(string $sql): int|bool {
        $this->connection->query($sql);
        return $this->connection->affected_rows;
    }

    public function beginTransaction(): bool {
        return $this->connection->begin_transaction();
    }

    public function commit(): bool {
        return $this->connection->commit();
    }

    public function rollBack(): bool {
        return $this->connection->rollback();
    }
}

function db(): MysqliConnection {
    static $connection;
    if (!$connection) {
        $config = require __DIR__ . DIRECTORY_SEPARATOR . 'config.php';
        $conn = mysqli_connect(
            $config['MYSQL_HOST'],
            $config['MYSQL_USER'],
            $config['MYSQL_PASSWORD'],
            $config['MYSQL_DATABASE'],
            $config['MYSQL_PORT']
        );
        mysqli_set_charset($conn, 'utf8mb4');
        $connection = new MysqliConnection($conn);
    }
    return $connection;
}
