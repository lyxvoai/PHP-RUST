<?php

declare(strict_types=1);

namespace Lyxvo\Database;

use Lyxvo\Database\Attribute\Column;
use Lyxvo\Database\Attribute\Hidden;
use Lyxvo\Database\Attribute\Id;
use Lyxvo\Database\Attribute\Ignore;
use Lyxvo\Database\Attribute\Table;
use Lyxvo\Http\HttpException;

/**
 * Lyxvo DB model: a typed class whose public properties are columns.
 *
 *     #[Table('orders')]
 *     final class Order extends Model
 *     {
 *         public ?int $id = null;
 *         public string $item;
 *         public int $qty = 1;
 *         public OrderStatus $status = OrderStatus::New;
 *         public ?\DateTimeImmutable $paidAt = null;   // column paid_at
 *     }
 *
 *     $order = new Order();
 *     $order->item = 'Coffee';
 *     $order->save();                                   // INSERT, sets $id
 *     Order::find(1);  Order::findOrFail($id);          // 404 when missing
 *     Order::where('status', OrderStatus::Paid)->orderBy('id', 'desc')->get();
 *
 * Property names map to snake_case columns unless #[Column] says otherwise;
 * #[Ignore] skips a property; #[Hidden] keeps a column out of toArray() and JSON. Values are converted both ways: int, float,
 * bool, string, backed enums, DateTimeImmutable and arrays (JSON).
 */
abstract class Model implements \JsonSerializable
{
    private static ?\Closure $resolver = null;

    /** @var array<class-string, array{table: string, id: string, idColumn: string, columns: array<string, string>, types: array<string, ?\ReflectionNamedType>, hidden: array<string, true>}> */
    private static array $meta = [];

    /** @var \WeakMap<Model, true>|null persisted models */
    private static ?\WeakMap $stored = null;

    /** Set by the framework; pass a Database or a function returning one. */
    public static function useDatabase(Database|\Closure|null $db): void
    {
        self::$resolver = $db instanceof Database ? static fn (): Database => $db : $db;
    }

    public static function db(): Database
    {
        $db = self::$resolver !== null ? (self::$resolver)() : null;
        return $db instanceof Database ? $db : throw new DatabaseException('No database configured for models (set config/database.php).');
    }

    /** @return ModelQuery<static> */
    public static function query(): ModelQuery
    {
        return new ModelQuery(static::class, self::db()->table(self::meta(static::class)['table']));
    }

    /** @return ModelQuery<static> */
    public static function where(string $column, mixed $operatorOrValue, mixed $value = null): ModelQuery
    {
        $q = static::query();
        return \func_num_args() === 2 ? $q->where($column, $operatorOrValue) : $q->where($column, $operatorOrValue, $value);
    }

    public static function find(int|string $id): ?static
    {
        return static::query()->where(self::meta(static::class)['idColumn'], $id)->first();
    }

    /** Like find(), but answers 404 when the row does not exist. */
    public static function findOrFail(int|string $id): static
    {
        return static::find($id) ?? throw new HttpException(404);
    }

    /** @return list<static> */
    public static function all(): array
    {
        return static::query()->get();
    }

    /**
     * @internal Build a model from a database row.
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): static
    {
        $meta = self::meta(static::class);
        $model = new \ReflectionClass(static::class)->newInstanceWithoutConstructor();
        $byColumn = array_flip($meta['columns']);
        foreach ($row as $column => $value) {
            $property = $byColumn[$column] ?? null;
            if ($property !== null) {
                $model->{$property} = self::cast($value, $meta['types'][$property], static::class . '::$' . $property);
            }
        }
        self::stored()[$model] = true;
        return $model;
    }

    public function exists(): bool
    {
        return isset(self::stored()[$this]);
    }

    /** INSERT a new model (and set its id) or UPDATE a stored one. */
    public function save(): void
    {
        $meta = self::meta(static::class);
        $values = $this->columnValues();
        $db = self::db();
        if ($this->exists()) {
            unset($values[$meta['idColumn']]);
            $db->table($meta['table'])->where($meta['idColumn'], $this->idValue())->update($values);
            return;
        }
        $hasId = array_key_exists($meta['idColumn'], $values) && $values[$meta['idColumn']] !== null;
        if (!$hasId) {
            unset($values[$meta['idColumn']]);
        }
        $id = $db->insert($meta['table'], $values, $hasId ? null : $meta['idColumn']);
        if (!$hasId && $id !== null) {
            $this->{$meta['id']} = self::cast($id, $meta['types'][$meta['id']], static::class . '::$' . $meta['id']);
        }
        self::stored()[$this] = true;
    }

    public function delete(): void
    {
        if (!$this->exists()) {
            return;
        }
        $meta = self::meta(static::class);
        self::db()->table($meta['table'])->where($meta['idColumn'], $this->idValue())->delete();
        unset(self::stored()[$this]);
    }

    /** Reload the columns from the database. */
    public function refresh(): void
    {
        $meta = self::meta(static::class);
        $row = self::db()->table($meta['table'])->where($meta['idColumn'], $this->idValue())->first()
            ?? throw new DatabaseException(static::class . ' no longer exists.');
        $fresh = static::fromRow($row);
        foreach (array_keys($meta['columns']) as $property) {
            if (new \ReflectionProperty($fresh, $property)->isInitialized($fresh)) {
                $this->{$property} = $fresh->{$property};
            }
        }
    }

    /** @return array<string, mixed> property => value (initialized, not #[Hidden]) */
    public function toArray(): array
    {
        $out = [];
        $meta = self::meta(static::class);
        foreach (array_keys(array_diff_key($meta['columns'], $meta['hidden'])) as $property) {
            $ref = new \ReflectionProperty($this, $property);
            if ($ref->isInitialized($this)) {
                $out[$property] = $this->{$property};
            }
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return array_map(
            static fn (mixed $v): mixed => $v instanceof \DateTimeInterface ? $v->format(\DateTimeInterface::ATOM) : $v,
            $this->toArray(),
        );
    }

    /** @return array<string, mixed> column => database value */
    private function columnValues(): array
    {
        $values = [];
        foreach (self::meta(static::class)['columns'] as $property => $column) {
            $ref = new \ReflectionProperty($this, $property);
            if ($ref->isInitialized($this)) {
                $values[$column] = Database::value($this->{$property});
            }
        }
        return $values;
    }

    private function idValue(): int|string
    {
        $id = $this->{self::meta(static::class)['id']} ?? null;
        return is_int($id) || is_string($id) ? $id : throw new DatabaseException(static::class . ' has no id value.');
    }

    /** @return \WeakMap<Model, true> */
    private static function stored(): \WeakMap
    {
        return self::$stored ??= new \WeakMap();
    }

    /**
     * @param class-string $class
     * @return array{table: string, id: string, idColumn: string, columns: array<string, string>, types: array<string, ?\ReflectionNamedType>, hidden: array<string, true>}
     */
    private static function meta(string $class): array
    {
        if (isset(self::$meta[$class])) {
            return self::$meta[$class];
        }
        $ref = new \ReflectionClass($class);
        $tableAttr = $ref->getAttributes(Table::class)[0] ?? null;
        $table = $tableAttr?->newInstance()->name
            ?? self::snake($ref->getShortName()) . 's';
        $columns = [];
        $types = [];
        $hidden = [];
        $id = null;
        foreach ($ref->getProperties(\ReflectionProperty::IS_PUBLIC) as $p) {
            if ($p->isStatic() || $p->getAttributes(Ignore::class) !== []) {
                continue;
            }
            $name = $p->getName();
            $columns[$name] = ($p->getAttributes(Column::class)[0] ?? null)?->newInstance()->name ?? self::snake($name);
            $type = $p->getType();
            $types[$name] = $type instanceof \ReflectionNamedType ? $type : null;
            if ($p->getAttributes(Hidden::class) !== []) {
                $hidden[$name] = true;
            }
            if ($p->getAttributes(Id::class) !== []) {
                $id = $name;
            }
        }
        $id ??= isset($columns['id']) ? 'id' : throw new DatabaseException("{$class} needs an \$id property or an #[Id] attribute.");
        return self::$meta[$class] = ['table' => $table, 'id' => $id, 'idColumn' => $columns[$id], 'columns' => $columns, 'types' => $types, 'hidden' => $hidden];
    }

    private static function cast(mixed $value, ?\ReflectionNamedType $type, string $where): mixed
    {
        if ($value === null || $type === null) {
            return $value;
        }
        $name = $type->getName();
        try {
            return match (true) {
                $name === 'int' => is_int($value) ? $value : (filter_var($value, FILTER_VALIDATE_INT) !== false ? (int) $value : throw new \UnexpectedValueException()),
                $name === 'float' => is_numeric($value) ? (float) $value : throw new \UnexpectedValueException(),
                $name === 'bool' => is_bool($value) ? $value : (bool) filter_var($value, FILTER_VALIDATE_BOOL),
                $name === 'string' => is_scalar($value) ? (string) $value : throw new \UnexpectedValueException(),
                $name === 'array' => is_array($value) ? $value : json_decode((string) (is_scalar($value) ? $value : ''), true, flags: JSON_THROW_ON_ERROR),
                is_subclass_of($name, \BackedEnum::class) => $name::from(is_int($value) || is_string($value) ? (is_string($value) && (string) new \ReflectionEnum($name)->getBackingType() === 'int' ? (int) $value : $value) : throw new \UnexpectedValueException()),
                $name === \DateTimeImmutable::class, $name === \DateTimeInterface::class => $value instanceof \DateTimeImmutable ? $value : new \DateTimeImmutable(is_scalar($value) ? (string) $value : throw new \UnexpectedValueException()),
                default => $value,
            };
        } catch (\Throwable $e) {
            throw new DatabaseException("Cannot load {$where}: the database value does not fit type {$name}.", 0, $e);
        }
    }

    private static function snake(string $name): string
    {
        return strtolower((string) preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $name));
    }
}
