<?php

declare(strict_types=1);

namespace Lyxvo\Database;

/**
 * Query builder. Every method returns a new Query, so a base query can be
 * reused safely. Column names are checked and quoted; values are bound.
 *
 *     $db->table('orders')
 *         ->where('status', 'paid')
 *         ->where('total', '>=', 100)
 *         ->whereIn('user_id', [1, 2])
 *         ->orderBy('created_at', 'desc')
 *         ->limit(20)
 *         ->get();
 *
 * update() and delete() refuse to run without a where clause; use
 * everything() to really change every row.
 */
final class Query
{
    private const array OPERATORS = ['=', '!=', '<>', '<', '<=', '>', '>=', 'like', 'not like'];

    /** @var list<string> */
    private array $columns = [];

    /** @var list<array{string, string, list<mixed>}> [boolean, sql, params] */
    private array $wheres = [];

    /** @var list<string> */
    private array $orders = [];

    private ?int $limit = null;

    private ?int $offset = null;

    private bool $everything = false;

    public function __construct(public readonly Database $db, public readonly string $table)
    {
        $db->quote($table);
    }

    public function select(string ...$columns): self
    {
        foreach ($columns as $c) {
            $this->db->quote($c);
        }
        return clone($this, ['columns' => array_values($columns)]);
    }

    /**
     * where('status', 'paid') or where('total', '>=', 100).
     * A null value with = / != becomes IS NULL / IS NOT NULL.
     */
    public function where(string $column, mixed $operatorOrValue, mixed $value = null): self
    {
        return $this->addWhere('AND', $column, ...\func_num_args() === 2 ? ['=', $operatorOrValue] : [$operatorOrValue, $value]);
    }

    public function orWhere(string $column, mixed $operatorOrValue, mixed $value = null): self
    {
        return $this->addWhere('OR', $column, ...\func_num_args() === 2 ? ['=', $operatorOrValue] : [$operatorOrValue, $value]);
    }

    /** @param iterable<mixed> $values an empty list matches nothing */
    public function whereIn(string $column, iterable $values): self
    {
        $values = array_values([...$values]);
        if ($values === []) {
            return $this->raw('AND', '1 = 0', []);
        }
        $marks = implode(', ', array_fill(0, count($values), '?'));
        return $this->raw('AND', $this->db->quote($column) . " IN ({$marks})", $values);
    }

    /** @param iterable<mixed> $values */
    public function whereNotIn(string $column, iterable $values): self
    {
        $values = array_values([...$values]);
        if ($values === []) {
            return $this;
        }
        $marks = implode(', ', array_fill(0, count($values), '?'));
        return $this->raw('AND', $this->db->quote($column) . " NOT IN ({$marks})", $values);
    }

    public function whereNull(string $column): self
    {
        return $this->raw('AND', $this->db->quote($column) . ' IS NULL', []);
    }

    public function whereNotNull(string $column): self
    {
        return $this->raw('AND', $this->db->quote($column) . ' IS NOT NULL', []);
    }

    /**
     * A hand-written condition with `?` placeholders. Never put user input
     * into $sql; pass it in $params.
     *
     * @param list<mixed> $params
     */
    public function whereSql(string $sql, array $params = []): self
    {
        return $this->raw('AND', '(' . $sql . ')', $params);
    }

    public function orderBy(string $column, string $direction = 'asc'): self
    {
        $direction = strtolower($direction);
        if ($direction !== 'asc' && $direction !== 'desc') {
            throw new DatabaseException('Order direction must be asc or desc.');
        }
        return clone($this, ['orders' => [...$this->orders, $this->db->quote($column) . ' ' . strtoupper($direction)]]);
    }

    public function limit(int $limit): self
    {
        if ($limit < 0) {
            throw new DatabaseException('Limit must not be negative.');
        }
        return clone($this, ['limit' => $limit]);
    }

    public function offset(int $offset): self
    {
        if ($offset < 0) {
            throw new DatabaseException('Offset must not be negative.');
        }
        return clone($this, ['offset' => $offset]);
    }

    /** Allow update()/delete() without a where clause. */
    public function everything(): self
    {
        return clone($this, ['everything' => true]);
    }

    /** @return list<array<string, mixed>> */
    public function get(): array
    {
        [$where, $params] = $this->compileWhere();
        $columns = $this->columns === [] ? '*' : implode(', ', array_map($this->db->quote(...), $this->columns));
        $sql = "SELECT {$columns} FROM " . $this->db->quote($this->table) . $where;
        if ($this->orders !== []) {
            $sql .= ' ORDER BY ' . implode(', ', $this->orders);
        }
        if ($this->limit !== null || $this->offset !== null) {
            $sql .= ' LIMIT ' . ($this->limit ?? ($this->db->driver === 'pgsql' ? 'ALL' : PHP_INT_MAX));
            if ($this->offset !== null) {
                $sql .= ' OFFSET ' . $this->offset;
            }
        }
        return $this->db->select($sql, $params);
    }

    /** @return array<string, mixed>|null */
    public function first(): ?array
    {
        return $this->limit(1)->get()[0] ?? null;
    }

    public function value(string $column): mixed
    {
        return $this->select($column)->first()[$column] ?? null;
    }

    /** @return list<mixed> */
    public function pluck(string $column): array
    {
        return array_column($this->select($column)->get(), $column);
    }

    public function count(): int
    {
        [$where, $params] = $this->compileWhere();
        return (int) $this->db->scalar('SELECT COUNT(*) FROM ' . $this->db->quote($this->table) . $where, $params);
    }

    public function exists(): bool
    {
        [$where, $params] = $this->compileWhere();
        return $this->db->scalar('SELECT 1 FROM ' . $this->db->quote($this->table) . $where . ' LIMIT 1', $params) !== null;
    }

    /** @param array<string, mixed> $values */
    public function insert(array $values, ?string $idColumn = 'id'): int|string|null
    {
        return $this->db->insert($this->table, $values, $idColumn);
    }

    /**
     * @param array<string, mixed> $values
     * @return int affected rows
     */
    public function update(array $values): int
    {
        if ($values === []) {
            return 0;
        }
        $this->guard('update');
        [$where, $params] = $this->compileWhere();
        $set = [];
        foreach (array_keys($values) as $column) {
            $set[] = $this->db->quote($column) . ' = ?';
        }
        return $this->db->execute(
            'UPDATE ' . $this->db->quote($this->table) . ' SET ' . implode(', ', $set) . $where,
            [...array_values($values), ...$params],
        );
    }

    /** @return int affected rows */
    public function delete(): int
    {
        $this->guard('delete');
        [$where, $params] = $this->compileWhere();
        return $this->db->execute('DELETE FROM ' . $this->db->quote($this->table) . $where, $params);
    }

    /** @return array{string, list<mixed>} SQL and params, for debugging */
    public function toSql(): array
    {
        [$where, $params] = $this->compileWhere();
        return ['SELECT * FROM ' . $this->db->quote($this->table) . $where, $params];
    }

    private function addWhere(string $boolean, string $column, mixed $operator, mixed $value): self
    {
        if (!is_string($operator) || !in_array(strtolower($operator), self::OPERATORS, true)) {
            throw new DatabaseException('Invalid operator ' . (is_string($operator) ? "\"{$operator}\"" : get_debug_type($operator)) . ' (use ' . implode(' ', self::OPERATORS) . ').');
        }
        $operator = strtoupper($operator);
        $quoted = $this->db->quote($column);
        if ($value === null) {
            return match ($operator) {
                '=' => $this->raw($boolean, "{$quoted} IS NULL", []),
                '!=', '<>' => $this->raw($boolean, "{$quoted} IS NOT NULL", []),
                default => throw new DatabaseException("Cannot compare {$column} {$operator} NULL."),
            };
        }
        return $this->raw($boolean, "{$quoted} {$operator} ?", [$value]);
    }

    /** @param list<mixed> $params */
    private function raw(string $boolean, string $sql, array $params): self
    {
        return clone($this, ['wheres' => [...$this->wheres, [$boolean, $sql, $params]]]);
    }

    /** @return array{string, list<mixed>} */
    private function compileWhere(): array
    {
        if ($this->wheres === []) {
            return ['', []];
        }
        $sql = '';
        $params = [];
        foreach ($this->wheres as $i => [$boolean, $condition, $values]) {
            $sql .= ($i === 0 ? '' : " {$boolean} ") . $condition;
            array_push($params, ...$values);
        }
        return [' WHERE ' . $sql, $params];
    }

    private function guard(string $action): void
    {
        if ($this->wheres === [] && !$this->everything) {
            throw new DatabaseException("Refusing to {$action} every row of {$this->table}: add a where clause, or call everything() first.");
        }
    }
}
