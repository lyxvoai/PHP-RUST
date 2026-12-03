<?php

declare(strict_types=1);

namespace Lyxvo\Queue;

use Lyxvo\Database\Database;

/**
 * Jobs in the `lyxvo_jobs` table, failures in `lyxvo_failed_jobs`
 * (`php lyxvo queue:install`). Works with SQLite, MySQL and PostgreSQL;
 * any number of workers can share it: a job is claimed with a conditional
 * UPDATE, so only one worker gets it.
 */
final class DatabaseQueue implements QueueDriver
{
    public const string JOBS = 'lyxvo_jobs';
    public const string FAILED = 'lyxvo_failed_jobs';

    public function __construct(private readonly Database $db)
    {
    }

    public function push(string $queue, string $payload, int $delay): int|string|null
    {
        $now = time();
        return $this->db->insert(self::JOBS, [
            'queue' => $queue,
            'payload' => $payload,
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => $now + max(0, $delay),
            'created_at' => $now,
        ]);
    }

    public function reserve(string $queue, int $timeout): ?Envelope
    {
        $now = time();
        for ($i = 0; $i < 5; $i++) {
            $row = $this->db->table(self::JOBS)
                ->where('queue', $queue)
                ->where('available_at', '<=', $now)
                ->whereSql('reserved_at IS NULL OR reserved_at < ?', [$now - $timeout])
                ->orderBy('id')
                ->first();
            if ($row === null) {
                return null;
            }
            $attempts = (int) (is_numeric($row['attempts']) ? $row['attempts'] : 0);
            $reservedAt = $row['reserved_at'];
            $claim = $this->db->table(self::JOBS)->where('id', $row['id'])->where('attempts', $attempts);
            $claim = $reservedAt === null ? $claim->whereNull('reserved_at') : $claim->where('reserved_at', $reservedAt);
            if ($claim->update(['reserved_at' => $now, 'attempts' => $attempts + 1]) === 1) {
                [$class, $data] = Payload::decode(is_string($row['payload']) ? $row['payload'] : '');
                $id = $row['id'];
                return new Envelope(is_int($id) || is_string($id) ? $id : 0, $queue, $class, $data, $attempts + 1);
            }
            // Another worker took it; try the next one.
        }
        return null;
    }

    public function delete(Envelope $job): void
    {
        $this->db->table(self::JOBS)->where('id', $job->id)->delete();
    }

    public function release(Envelope $job, int $delay): void
    {
        $this->db->table(self::JOBS)->where('id', $job->id)->update(['reserved_at' => null, 'available_at' => time() + max(0, $delay)]);
    }

    public function fail(Envelope $job, \Throwable $error): void
    {
        $this->db->transaction(function (Database $db) use ($job, $error): void {
            $db->insert(self::FAILED, [
                'queue' => $job->queue,
                'payload' => json_encode(['job' => $job->class, 'data' => $job->data], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'error' => mb_substr($error::class . ': ' . $error->getMessage() . "\n" . $error->getTraceAsString(), 0, 60000),
                'failed_at' => time(),
            ]);
            $db->table(self::JOBS)->where('id', $job->id)->delete();
        });
    }

    public function size(string $queue): int
    {
        return $this->db->table(self::JOBS)->where('queue', $queue)->count();
    }

    /** @return list<array<string, mixed>> */
    public function failed(): array
    {
        return $this->db->table(self::FAILED)->orderBy('id')->get();
    }

    /** Move failed jobs back to their queue. Returns how many. */
    public function retry(?int $id = null): int
    {
        $query = $this->db->table(self::FAILED);
        $rows = ($id === null ? $query : $query->where('id', $id))->get();
        foreach ($rows as $row) {
            $this->db->transaction(function (Database $db) use ($row): void {
                $this->push(is_string($row['queue']) ? $row['queue'] : 'default', is_string($row['payload']) ? $row['payload'] : '', 0);
                $db->table(self::FAILED)->where('id', $row['id'])->delete();
            });
        }
        return count($rows);
    }

    public function forgetFailed(?int $id = null): int
    {
        $query = $this->db->table(self::FAILED);
        return ($id === null ? $query->everything() : $query->where('id', $id))->delete();
    }
}
