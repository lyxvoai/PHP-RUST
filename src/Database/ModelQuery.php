<?php

declare(strict_types=1);

namespace Lyxvo\Database;

/**
 * A Query that returns models.
 *
 * @template T of Model
 */
final readonly class ModelQuery
{
    /** @param class-string<T> $model */
    public function __construct(private string $model, public Query $query)
    {
    }

    /** @return self<T> */
    public function where(string $column, mixed $operatorOrValue, mixed $value = null): self
    {
        return new self($this->model, \func_num_args() === 2
            ? $this->query->where($column, $operatorOrValue)
            : $this->query->where($column, $operatorOrValue, $value));
    }

    /** @return self<T> */
    public function orWhere(string $column, mixed $operatorOrValue, mixed $value = null): self
    {
        return new self($this->model, \func_num_args() === 2
            ? $this->query->orWhere($column, $operatorOrValue)
            : $this->query->orWhere($column, $operatorOrValue, $value));
    }

    /**
     * @param iterable<mixed> $values
     * @return self<T>
     */
    public function whereIn(string $column, iterable $values): self
    {
        return new self($this->model, $this->query->whereIn($column, $values));
    }

    /** @return self<T> */
    public function whereNull(string $column): self
    {
        return new self($this->model, $this->query->whereNull($column));
    }

    /** @return self<T> */
    public function whereNotNull(string $column): self
    {
        return new self($this->model, $this->query->whereNotNull($column));
    }

    /**
     * @param list<mixed> $params
     * @return self<T>
     */
    public function whereSql(string $sql, array $params = []): self
    {
        return new self($this->model, $this->query->whereSql($sql, $params));
    }

    /** @return self<T> */
    public function orderBy(string $column, string $direction = 'asc'): self
    {
        return new self($this->model, $this->query->orderBy($column, $direction));
    }

    /** @return self<T> */
    public function limit(int $limit): self
    {
        return new self($this->model, $this->query->limit($limit));
    }

    /** @return self<T> */
    public function offset(int $offset): self
    {
        return new self($this->model, $this->query->offset($offset));
    }

    /** @return list<T> */
    public function get(): array
    {
        $model = $this->model;
        return array_map(static fn (array $row): Model => $model::fromRow($row), $this->query->get());
    }

    /** @return T|null */
    public function first(): ?Model
    {
        $row = $this->query->first();
        return $row === null ? null : ($this->model)::fromRow($row);
    }

    public function count(): int
    {
        return $this->query->count();
    }

    public function exists(): bool
    {
        return $this->query->exists();
    }

    /** Delete matching rows without loading them. */
    public function delete(): int
    {
        return $this->query->delete();
    }
}
