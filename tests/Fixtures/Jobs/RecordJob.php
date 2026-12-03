<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Fixtures\Jobs;

use Lyxvo\Queue\Attribute\OnQueue;
use Lyxvo\Queue\Job;
use Lyxvo\Tests\Fixtures\Counter;
use Lyxvo\Tests\Fixtures\OrderStatus;

#[OnQueue('mail')]
final class RecordJob implements Job
{
    /** @var list<string> */
    public static array $log = [];

    /** @param list<int> $ids */
    public function __construct(
        public string $label,
        public OrderStatus $status = OrderStatus::New,
        public array $ids = [],
        public ?float $amount = null,
    ) {
    }

    public function handle(Counter $counter): void
    {
        self::$log[] = sprintf('%s:%s:%s:%s:%d', $this->label, $this->status->value, implode(',', $this->ids), var_export($this->amount, true), $counter->next());
    }
}
