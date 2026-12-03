<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Queue;

use Lyxvo\Container\Container;
use Lyxvo\Database\Database;
use Lyxvo\Queue\DatabaseQueue;
use Lyxvo\Queue\Payload;
use Lyxvo\Queue\Queue;
use Lyxvo\Queue\QueueException;
use Lyxvo\Queue\Worker;
use Lyxvo\Tests\Fixtures\Counter;
use Lyxvo\Tests\Fixtures\Jobs\FlakyJob;
use Lyxvo\Tests\Fixtures\Jobs\ObjectJob;
use Lyxvo\Tests\Fixtures\Jobs\RecordJob;
use Lyxvo\Tests\Fixtures\OrderStatus;
use Lyxvo\Tests\TestCase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

#[RequiresPhpExtension('pdo_sqlite')]
final class QueueTest extends TestCase
{
    private Database $db;
    private DatabaseQueue $driver;
    private Queue $queue;
    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        RecordJob::$log = [];
        FlakyJob::$calls = 0;
        $this->db = new Database('sqlite', 'sqlite::memory:');
        $this->db->unprepared(<<<'SQL'
            CREATE TABLE lyxvo_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, queue VARCHAR(100) NOT NULL, payload TEXT NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0, reserved_at BIGINT NULL, available_at BIGINT NOT NULL, created_at BIGINT NOT NULL);
            CREATE TABLE lyxvo_failed_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, queue VARCHAR(100) NOT NULL, payload TEXT NOT NULL,
                error TEXT NOT NULL, failed_at BIGINT NOT NULL);
            SQL);
        $this->driver = new DatabaseQueue($this->db);
        $this->queue = new Queue($this->driver, new Container());
    }

    private function worker(): Worker
    {
        return new Worker($this->queue, function (string $line): void {
            $this->log[] = $line;
        });
    }

    public function testPushAndWork(): void
    {
        $this->queue->push(new RecordJob('a', OrderStatus::Paid, [1, 2], 2.0));
        $this->queue->push(new RecordJob('b'), queue: 'default');
        self::assertSame(1, $this->driver->size('mail'));
        self::assertSame(1, $this->driver->size('default'));

        self::assertSame(2, $this->worker()->work(['mail', 'default'], maxJobs: 2, sleep: 0));
        self::assertSame(['a:paid:1,2:2.0:1', 'b:new::NULL:2'], RecordJob::$log);
        self::assertSame(0, $this->driver->size('mail') + $this->driver->size('default'));
    }

    public function testDelayedJobWaits(): void
    {
        $this->queue->push(new RecordJob('later'), delay: 60);
        self::assertNull($this->driver->reserve('mail', 300));
    }

    public function testOnlyOneWorkerGetsAJob(): void
    {
        $this->queue->push(new RecordJob('x'));
        $first = $this->driver->reserve('mail', 300);
        self::assertNotNull($first);
        self::assertSame(1, $first->attempts);
        self::assertNull($this->driver->reserve('mail', 300), 'reserved job is not handed out twice');
        // A reservation older than the timeout is taken over (crashed worker).
        $this->db->table('lyxvo_jobs')->where('id', $first->id)->update(['reserved_at' => time() - 1000]);
        $again = $this->driver->reserve('mail', 300);
        self::assertNotNull($again);
        self::assertSame(2, $again->attempts);
    }

    public function testRetriesThenSucceeds(): void
    {
        $this->queue->push(new FlakyJob(2));
        $this->worker()->work(['default'], maxJobs: 3, sleep: 0);
        self::assertSame(3, FlakyJob::$calls);
        self::assertSame(0, $this->driver->size('default'));
        self::assertSame([], $this->driver->failed());
        self::assertStringStartsWith('retry  ', $this->log[0]);
        self::assertStringStartsWith('done   ', $this->log[2]);
    }

    public function testFailsAfterLastTryAndCanBeRetried(): void
    {
        $this->queue->push(new FlakyJob(99));
        $this->worker()->work(['default'], maxJobs: 3, sleep: 0);
        $failed = $this->driver->failed();
        self::assertCount(1, $failed);
        self::assertStringContainsString('flaky 3', (string) $failed[0]['error']);
        self::assertSame(0, $this->driver->size('default'));

        self::assertSame(1, $this->driver->retry());
        self::assertSame(1, $this->driver->size('default'));
        self::assertSame([], $this->driver->failed());
        $this->queue->push(new FlakyJob(99));
        $this->worker()->work(['default'], maxJobs: 6, sleep: 0);
        self::assertSame(2, $this->driver->forgetFailed());
    }

    public function testPayloadIsPlainJsonOnly(): void
    {
        $json = Payload::encode(new RecordJob('a', OrderStatus::Paid));
        self::assertSame('{"job":"Lyxvo\\\\Tests\\\\Fixtures\\\\Jobs\\\\RecordJob","data":{"label":"a","status":"paid","ids":[],"amount":null}}', $json);

        try {
            Payload::encode(new ObjectJob(new \stdClass()));
            self::fail('object payload accepted');
        } catch (QueueException $e) {
            self::assertStringContainsString('plain data', $e->getMessage());
        }

        // Stored data can never build a class that is not a Job.
        foreach ([\SplFileObject::class, 'Nope\\Missing', Counter::class] as $class) {
            try {
                Payload::make($class, ['filename' => '/etc/passwd']);
                self::fail("built {$class}");
            } catch (QueueException) {
            }
        }
    }

    public function testTamperedJobGoesStraightToFailed(): void
    {
        $this->db->table('lyxvo_jobs')->insert(['queue' => 'default', 'payload' => '{"job":"SplFileObject","data":{"filename":"/etc/passwd"}}', 'attempts' => 0, 'available_at' => 0, 'created_at' => 0]);
        $this->worker()->work(['default'], once: true);
        self::assertCount(1, $this->driver->failed());
    }

    public function testSyncDriverRunsImmediately(): void
    {
        $sync = new Queue(null, new Container());
        self::assertNull($sync->push(new RecordJob('now')));
        self::assertSame(['now:new::NULL:1'], RecordJob::$log);
    }
}
