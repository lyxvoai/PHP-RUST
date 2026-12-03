<?php

declare(strict_types=1);

namespace Lyxvo\Database;

use PDO;
use PDOException;
use PDOStatement;

/**
 * Lyxvo DB connection for SQLite, MySQL/MariaDB and PostgreSQL.
 *
 *     $db->select('SELECT * FROM orders WHERE user_id = ?', [$userId]);
 *     $db->table('orders')->where('status', 'paid')->orderBy('id', 'desc')->get();
 *     $db->transaction(fn (Database $db) => ...);
 *
 * Values are always bound as parameters (native prepared statements), never
 * put into SQL. Connects on first use; in long-running workers a lost
 * connection is reopened once and the statement retried (outside
 * transactions).
 */
final class Database
{
    public const array DRIVERS = ['sqlite', 'mysql', 'pgsql'];

    private ?PDO $pdo = null;

    private int $depth = 0;

    /** @var array<int, mixed> */
    private readonly array $options;

    /**
     * @param array<int, mixed> $options extra PDO attributes
     */
    public function __construct(
        public readonly string $driver,
        private readonly string $dsn,
        private readonly ?string $username = null,
        #[\SensitiveParameter] private readonly ?string $password = null,
        array $options = [],
    ) {
        if (!in_array($driver, self::DRIVERS, true)) {
            throw new DatabaseException("Unsupported database driver \"{$driver}\" (use " . implode(', ', self::DRIVERS) . ').');
        }
        $this->options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ] + $options;
    }

    /**
     * Build from config: driver, database, host, port, username, password,
     * charset, options.
     *
     * @param array<string, mixed> $config
     */
    public static function fromConfig(array $config, string $basePath = ''): self
    {
        $driver = self::str($config, 'driver', 'sqlite');
        $database = self::str($config, 'database', '');
        if ($database === '') {
            throw new DatabaseException('Set database.database (DB_DATABASE).');
        }
        $options = $config['options'] ?? [];
        if (!is_array($options)) {
            throw new DatabaseException('database.options must be an array of PDO attributes.');
        }
        /** @var array<int, mixed> $options */
        if ($driver === 'sqlite') {
            if ($database !== ':memory:' && !str_starts_with($database, '/') && $basePath !== '') {
                $database = rtrim($basePath, '/') . '/' . $database;
            }
            return new self('sqlite', 'sqlite:' . $database, options: $options);
        }
        $host = self::str($config, 'host', '127.0.0.1');
        $port = self::str($config, 'port', $driver === 'pgsql' ? '5432' : '3306');
        $dsn = $driver === 'mysql'
            ? "mysql:host={$host};port={$port};dbname={$database};charset=" . self::str($config, 'charset', 'utf8mb4')
            : "pgsql:host={$host};port={$port};dbname={$database}";
        return new self($driver, $dsn, self::str($config, 'username', ''), self::str($config, 'password', ''), $options);
    }

    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            try {
                $this->pdo = new PDO($this->dsn, $this->username, $this->password, $this->options);
            } catch (PDOException $e) {
                // The DSN and credentials stay out of the message.
                throw new DatabaseException("Cannot connect to the {$this->driver} database: " . $e->getMessage(), 0, $e);
            }
            if ($this->driver === 'sqlite') {
                $this->pdo->exec('PRAGMA foreign_keys = ON');
            }
        }
        return $this->pdo;
    }

    public function disconnect(): void
    {
        if ($this->depth === 0) {
            $this->pdo = null;
        }
    }

    /**
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function select(string $sql, array $params = []): array
    {
        /** @var list<array<string, mixed>> */
        return $this->run($sql, $params)->fetchAll();
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|null
     */
    public function first(string $sql, array $params = []): ?array
    {
        /** @var array<string, mixed>|false $row */
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** @param array<int|string, mixed> $params */
    public function scalar(string $sql, array $params = []): mixed
    {
        $value = $this->run($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    /**
     * INSERT/UPDATE/DELETE/DDL. Returns the number of affected rows.
     *
     * @param array<int|string, mixed> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    /** Run SQL without parameters, possibly several statements (migrations). */
    public function unprepared(string $sql): void
    {
        $this->retry(fn () => $this->pdo()->exec($sql));
    }

    /**
     * Insert a row and return its generated id (or null when there is none).
     *
     * @param array<string, mixed> $values
     */
    public function insert(string $table, array $values, ?string $idColumn = 'id'): int|string|null
    {
        if ($values === []) {
            throw new DatabaseException('Nothing to insert.');
        }
        $columns = implode(', ', array_map($this->quote(...), array_keys($values)));
        $marks = implode(', ', array_fill(0, count($values), '?'));
        $sql = 'INSERT INTO ' . $this->quote($table) . " ({$columns}) VALUES ({$marks})";
        $params = array_map(self::value(...), array_values($values));
        if ($idColumn === null) {
            $this->execute($sql, $params);
            return null;
        }
        if ($this->driver === 'pgsql') {
            $id = $this->scalar($sql . ' RETURNING ' . $this->quote($idColumn), $params);
        } else {
            $this->execute($sql, $params);
            $id = $this->pdo()->lastInsertId();
        }
        return match (true) {
            $id === null, $id === false, $id === '', $id === '0' => null,
            is_int($id) => $id,
            is_string($id) && ctype_digit($id) && strlen($id) < 19 => (int) $id,
            default => is_scalar($id) ? (string) $id : null,
        };
    }

    public function table(string $table): Query
    {
        return new Query($this, $table);
    }

    /**
     * Run $callback in a transaction: committed when it returns, rolled back
     * when it throws. Nested calls use savepoints.
     *
     * @template T
     * @param callable(Database): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $pdo = $this->pdo();
        $savepoint = 'lyxvo_sp' . $this->depth;
        $this->depth === 0 ? $pdo->beginTransaction() : $pdo->exec("SAVEPOINT {$savepoint}");
        $this->depth++;
        try {
            $result = $callback($this);
        } catch (\Throwable $e) {
            $this->depth--;
            if ($this->depth === 0) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } else {
                $pdo->exec("ROLLBACK TO SAVEPOINT {$savepoint}");
            }
            throw $e;
        }
        $this->depth--;
        $this->depth === 0 ? $pdo->commit() : $pdo->exec("RELEASE SAVEPOINT {$savepoint}");
        return $result;
    }

    public function inTransaction(): bool
    {
        return $this->depth > 0;
    }

    /** Quote an identifier (`table`, `table.column`). Only plain names are accepted. */
    public function quote(string $identifier): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/D', $identifier) !== 1) {
            throw new DatabaseException("Invalid identifier \"{$identifier}\": use letters, digits and _ (optionally table.column).");
        }
        $q = $this->driver === 'mysql' ? '`' : '"';
        return implode('.', array_map(static fn (string $p): string => $q . $p . $q, explode('.', $identifier)));
    }

    /** Convert a PHP value to what PDO binds. */
    public static function value(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \UnitEnum => $value->name,
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i:s'),
            is_bool($value) => (int) $value,
            is_array($value) => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $value instanceof \JsonSerializable => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $value instanceof \Stringable => (string) $value,
            default => $value,
        };
    }

    /** @param array<int|string, mixed> $params list for `?`, or names for `:name` */
    private function run(string $sql, array $params): PDOStatement
    {
        return $this->retry(function () use ($sql, $params): PDOStatement {
            $stmt = $this->pdo()->prepare($sql);
            foreach ($params as $key => $value) {
                $this->bind($stmt, is_int($key) ? $key + 1 : ':' . ltrim($key, ':'), $value);
            }
            $stmt->execute();
            return $stmt;
        });
    }

    private function bind(PDOStatement $stmt, int|string $key, mixed $value): void
    {
        $value = self::value($value);
        $type = match (true) {
            $value === null => PDO::PARAM_NULL,
            is_int($value) => PDO::PARAM_INT,
            default => PDO::PARAM_STR,
        };
        if ($value !== null && !is_scalar($value)) {
            throw new DatabaseException('Cannot bind a value of type ' . get_debug_type($value) . '.');
        }
        $stmt->bindValue($key, is_float($value) ? (string) $value : $value, $type);
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function retry(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (PDOException $e) {
            if ($this->depth > 0 || !self::lostConnection($e)) {
                throw $e;
            }
            $this->pdo = null;
            return $fn();
        }
    }

    private static function lostConnection(PDOException $e): bool
    {
        $message = strtolower($e->getMessage());
        foreach (['server has gone away', 'lost connection', 'no connection to the server', 'server closed the connection', 'connection refused', 'broken pipe', 'connection reset', 'ssl connection has been closed', 'terminating connection'] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, mixed> $config */
    private static function str(array $config, string $key, string $default): string
    {
        $v = $config[$key] ?? $default;
        if (!is_scalar($v)) {
            throw new DatabaseException("database.{$key} must be a string.");
        }
        return (string) $v;
    }
}
