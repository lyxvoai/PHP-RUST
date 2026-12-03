<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Fixtures;

use Lyxvo\Database\Attribute\Column;
use Lyxvo\Database\Attribute\Ignore;
use Lyxvo\Database\Attribute\Table;
use Lyxvo\Database\Model;

#[Table('orders')]
final class Order extends Model
{
    public ?int $id = null;
    public string $item;
    public int $qty = 1;
    public OrderStatus $status = OrderStatus::New;
    public float $total = 0.0;
    public bool $gift = false;
    public ?\DateTimeImmutable $paidAt = null;
    /** @var array<string, mixed> */
    #[Column('meta_json')]
    public array $meta = [];
    #[Ignore]
    public string $note = '';
}
