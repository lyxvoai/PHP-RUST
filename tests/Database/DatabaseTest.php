<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Database;

use Lyxvo\Database\Database;
use Lyxvo\Database\DatabaseException;
use Lyxvo\Database\Migrator;
use Lyxvo\Database\Model;
use Lyxvo\Http\HttpException;
use Lyxvo\Tests\Fixtures\Order;
use Lyxvo\Tests\Fixtures\OrderStatus;
use Lyxvo\Tests\TestCase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

#[RequiresPhpExtension('pdo_sqlite')]
final class DatabaseTest extends TestCase
{
    private Database $db;

    protected function setUp(): void
    {
        $this->db = new Database('sqlite', 'sqlite::memory:');
        $this->db->unprepared(<<<'SQL'
            CREATE TABLE orders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                item TEXT NOT NULL,
                qty INTEGER NOT NULL DEFAULT 1,
                status TEXT NOT NULL,
                total REAL NOT NULL DEFAULT 0,
                gift INTEGER NOT NULL DEFAULT 0,
                paid_at TEXT NULL,
                meta_json TEXT NOT NULL DEFAULT '[]'
            );
            SQL);
        Model::useDatabase($this->db);
    }

    protected function tearDown(): void
    {
        Model::useDatabase(null);
    }

    public function testQueryBuilder(): void
    {
        $t = $this->db->table('orders');
        $id = $t->insert(['item' => 'Tea', 'qty' => 2, 'status' => OrderStatus::New]);
        $t->insert(['item' => 'Coffee', 'qty' => 5, 'status' => 'paid', 'paid_at' => null]);
        $t->insert(['item' => "Robert'); DROP TABLE orders;--", 'status' => 'new']);
        self::assertSame(1, $id);
        self::assertSame(3, $t->count());
        self::assertSame(['Coffee'], $t->where('qty', '>', 2)->pluck('item'));
        self::assertSame(['Tea', 'Coffee'], $t->whereIn('id', [1, 2])->orderBy('id')->pluck('item'));
        self::assertSame([], $t->whereIn('id', [])->get());
        self::assertSame(3, $t->whereNull('paid_at')->count());
        self::assertSame(3, $t->where('paid_at', null)->count());
        self::assertSame('Coffee', $t->orderBy('qty', 'desc')->value('item'));
        self::assertSame(['Coffee'], $t->orderBy('id')->limit(1)->offset(1)->pluck('item'));
        self::assertSame(2, $t->where('status', 'new')->count());
        self::assertSame(2, $t->where('item', 'Tea')->orWhere('item', 'Coffee')->count());
        self::assertTrue($t->where('item', 'like', 'Rob%')->exists());
        self::assertSame(1, $t->where('id', 1)->update(['qty' => 9]));
        self::assertSame(9, $t->where('id', 1)->value('qty'));
        self::assertSame(1, $t->whereSql('qty > ? AND item <> ?', [4, 'Tea'])->count());
        self::assertSame(1, $t->where('id', 3)->delete());
        self::assertSame(2, $t->everything()->delete());
    }

    public function testRefusesUnsafeQueries(): void
    {
        $t = $this->db->table('orders');
        foreach ([
            fn () => $t->delete(),
            fn () => $t->update(['qty' => 1]),
            fn () => $t->where('qty; DROP TABLE orders', 1),
            fn () => $t->where('qty', 'OR 1=1 --', 1),
            fn () => $t->orderBy('id', 'desc; DROP'),
            fn () => $t->orderBy('id)'),
            fn () => $this->db->table('orders o'),
            fn () => $t->select('*'),
            fn () => $t->limit(-1),
        ] as $i => $fn) {
            try {
                $fn();
                self::fail("case {$i} was accepted");
            } catch (DatabaseException) {
            }
        }
        self::assertSame(0, $t->count());
    }

    public function testTransactionsAndSavepoints(): void
    {
        $t = $this->db->table('orders');
        try {
            $this->db->transaction(function (Database $db) use ($t): void {
                $t->insert(['item' => 'A', 'status' => 'new']);
                throw new \RuntimeException('nope');
            });
        } catch (\RuntimeException) {
        }
        self::assertSame(0, $t->count());

        $this->db->transaction(function (Database $db) use ($t): void {
            $t->insert(['item' => 'B', 'status' => 'new']);
            try {
                $db->transaction(function () use ($t): void {
                    $t->insert(['item' => 'C', 'status' => 'new']);
                    throw new \RuntimeException('inner');
                });
            } catch (\RuntimeException) {
            }
        });
        self::assertSame(['B'], $t->pluck('item'));
        self::assertFalse($this->db->inTransaction());
    }

    public function testModels(): void
    {
        $order = new Order();
        $order->item = 'Coffee';
        $order->qty = 3;
        $order->total = 4.5;
        $order->gift = true;
        $order->meta = ['size' => 'L'];
        $order->paidAt = new \DateTimeImmutable('2026-12-01 10:00:00');
        self::assertFalse($order->exists());
        $order->save();
        self::assertSame(1, $order->id);
        self::assertTrue($order->exists());

        $loaded = Order::findOrFail(1);
        self::assertSame('Coffee', $loaded->item);
        self::assertSame(3, $loaded->qty);
        self::assertSame(4.5, $loaded->total);
        self::assertTrue($loaded->gift);
        self::assertSame(OrderStatus::New, $loaded->status);
        self::assertSame(['size' => 'L'], $loaded->meta);
        self::assertSame('2026-12-01 10:00:00', $loaded->paidAt?->format('Y-m-d H:i:s'));

        $loaded->status = OrderStatus::Paid;
        $loaded->save();
        self::assertSame('paid', $this->db->table('orders')->where('id', 1)->value('status'));
        self::assertCount(1, Order::where('status', OrderStatus::Paid)->get());
        self::assertSame(0, Order::where('qty', '>', 3)->count());

        $order->refresh();
        self::assertSame(OrderStatus::Paid, $order->status);

        $json = json_encode($order, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"status":"paid"', $json);
        self::assertStringContainsString('"paidAt":"2026-12-01T10:00:00', $json);
        self::assertStringNotContainsString('note', $json);

        $order->delete();
        self::assertNull(Order::find(1));
        self::assertSame([], Order::all());
        $this->expectException(HttpException::class);
        Order::findOrFail(1);
    }

    public function testBadDatabaseValueIsReported(): void
    {
        $this->db->table('orders')->insert(['item' => 'X', 'status' => 'nonsense']);
        $this->expectException(DatabaseException::class);
        Order::find(1);
    }

    public function testMigrator(): void
    {
        $dir = sys_get_temp_dir() . '/lyxvo-mig-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $m = new Migrator($this->db, $dir);
            $file = $m->create('Create Users!', new \DateTimeImmutable('2026-12-03 12:00:00'));
            self::assertSame('2026_12_03_120000_create_users.sql', basename($file));
            file_put_contents($file, "CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT);\nINSERT INTO users (name) VALUES ('a');");
            file_put_contents($dir . '/2026_12_03_130000_broken.sql', 'CREATE TABLE posts (id INTEGER); THIS IS NOT SQL;');
            self::assertSame(['2026_12_03_120000_create_users' => null, '2026_12_03_130000_broken' => null], $m->status());
            try {
                $m->migrate();
                self::fail('broken migration ran');
            } catch (\PDOException) {
            }
            // The first one is recorded; the broken one rolled back completely.
            self::assertSame(['2026_12_03_120000_create_users' => 1, '2026_12_03_130000_broken' => null], $m->status());
            self::assertSame(0, (int) $this->db->scalar("SELECT COUNT(*) FROM sqlite_master WHERE name = 'posts'"));
            file_put_contents($dir . '/2026_12_03_130000_broken.sql', 'CREATE TABLE posts (id INTEGER);');
            self::assertSame(['2026_12_03_130000_broken'], $m->migrate());
            self::assertSame([], $m->migrate());
            self::assertSame(1, $this->db->table('users')->count());
        } finally {
            array_map(unlink(...), glob($dir . '/*') ?: []);
            rmdir($dir);
        }
    }

    public function testFromConfig(): void
    {
        $db = Database::fromConfig(['driver' => 'sqlite', 'database' => ':memory:']);
        self::assertSame(1, $db->scalar('SELECT 1'));
        self::assertSame('`a`.`b`', new Database('mysql', 'mysql:host=x')->quote('a.b'));
        self::assertSame('"a"', new Database('pgsql', 'pgsql:host=x')->quote('a'));
        $this->expectException(DatabaseException::class);
        Database::fromConfig(['driver' => 'oracle', 'database' => 'x']);
    }

    public function testConnectionErrorHidesPassword(): void
    {
        $db = new Database('pgsql', 'pgsql:host=127.0.0.1;port=1;dbname=x', 'u', 'hunter2-secret');
        try {
            $db->pdo();
            self::fail('connected');
        } catch (DatabaseException $e) {
            self::assertStringNotContainsString('hunter2', $e->getMessage());
        } catch (\Error) {
            self::markTestSkipped('pdo_pgsql not installed');
        }
    }
}
