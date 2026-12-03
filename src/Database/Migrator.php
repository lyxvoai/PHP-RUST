<?php

declare(strict_types=1);

namespace Lyxvo\Database;

/**
 * Runs plain SQL migrations from `database/migrations/*.sql` in file name
 * order and records them in the `lyxvo_migrations` table. Files are named
 * `2026_12_03_120000_create_orders.sql` (made by `php lyxvo make:migration`).
 *
 * Migrations only go forward: to undo one, write a new migration. Each file
 * runs in a transaction (SQLite and PostgreSQL also roll back DDL; MySQL
 * commits DDL immediately).
 */
final class Migrator
{
    public const string TABLE = 'lyxvo_migrations';

    public function __construct(private readonly Database $db, private readonly string $path)
    {
    }

    /** @return list<string> names of migrations that ran */
    public function migrate(): array
    {
        $this->ensureTable();
        $done = $this->ran();
        $batch = (int) $this->db->scalar('SELECT COALESCE(MAX(batch), 0) FROM ' . self::TABLE) + 1;
        $ran = [];
        foreach ($this->files() as $name => $file) {
            if (isset($done[$name])) {
                continue;
            }
            $sql = trim((string) file_get_contents($file));
            $this->db->transaction(function (Database $db) use ($sql, $name, $batch): void {
                if ($sql !== '') {
                    $db->unprepared($sql);
                }
                $db->insert(self::TABLE, ['name' => $name, 'batch' => $batch, 'ran_at' => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))], null);
            });
            $ran[] = $name;
        }
        return $ran;
    }

    /** @return array<string, ?int> migration => batch (null when pending) */
    public function status(): array
    {
        $this->ensureTable();
        $done = $this->ran();
        $out = [];
        foreach (array_keys($this->files()) as $name) {
            $out[$name] = $done[$name] ?? null;
        }
        foreach ($done as $name => $batch) {
            $out[$name] ??= $batch; // ran, but the file is gone
        }
        ksort($out);
        return $out;
    }

    /** @return string path of the new file */
    public function create(string $name, ?\DateTimeImmutable $now = null): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($name)), '_');
        if ($slug === '') {
            throw new DatabaseException('Give the migration a name, e.g. create_orders.');
        }
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        if (!is_dir($this->path) && !mkdir($this->path, 0o755, true) && !is_dir($this->path)) {
            throw new DatabaseException("Cannot create {$this->path}.");
        }
        $file = $this->path . '/' . $now->format('Y_m_d_His') . '_' . $slug . '.sql';
        if (file_exists($file)) {
            throw new DatabaseException("{$file} already exists.");
        }
        file_put_contents($file, "-- {$slug}\n-- Plain SQL for {$this->db->driver}. Runs once, in a transaction.\n\n");
        return $file;
    }

    /** @return array<string, string> name => path, sorted */
    private function files(): array
    {
        $files = [];
        foreach (glob(rtrim($this->path, '/') . '/*.sql') ?: [] as $file) {
            $files[basename($file, '.sql')] = $file;
        }
        ksort($files, SORT_STRING);
        return $files;
    }

    /** @return array<string, int> */
    private function ran(): array
    {
        $out = [];
        foreach ($this->db->select('SELECT name, batch FROM ' . self::TABLE) as $row) {
            $out[(string) (is_scalar($row['name']) ? $row['name'] : '')] = (int) (is_numeric($row['batch']) ? $row['batch'] : 0);
        }
        return $out;
    }

    private function ensureTable(): void
    {
        $this->db->unprepared('CREATE TABLE IF NOT EXISTS ' . self::TABLE
            . ' (name VARCHAR(255) NOT NULL PRIMARY KEY, batch INTEGER NOT NULL, ran_at VARCHAR(32) NOT NULL)');
    }
}
