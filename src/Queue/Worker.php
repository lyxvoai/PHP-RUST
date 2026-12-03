<?php

declare(strict_types=1);

namespace Lyxvo\Queue;

/**
 * The loop behind `php lyxvo queue:work`. Stops cleanly on SIGTERM/SIGINT
 * after the current job, and after --max-jobs or --max-time so a process
 * manager can start a fresh one.
 */
final class Worker
{
    private bool $stop = false;

    /** @param \Closure(string): void $log */
    public function __construct(
        private readonly Queue $queue,
        private readonly \Closure $log,
    ) {
    }

    /**
     * @param list<string> $queues checked in order
     * @return int jobs processed
     */
    public function work(array $queues, bool $once = false, int $sleep = 1, int $maxJobs = 0, int $maxTime = 0, int $timeout = 300): int
    {
        $this->listenForSignals();
        $started = time();
        $done = 0;
        while (!$this->stop) {
            $job = null;
            foreach ($queues as $name) {
                $job = $this->queue->driver()->reserve($name, $timeout);
                if ($job !== null) {
                    break;
                }
            }
            if ($job !== null) {
                $this->process($job, $timeout);
                $done++;
            }
            if ($once || ($maxJobs > 0 && $done >= $maxJobs) || ($maxTime > 0 && time() - $started >= $maxTime)) {
                break;
            }
            if ($job === null) {
                sleep(max(0, $sleep));
            }
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }
        }
        return $done;
    }

    public function stop(): void
    {
        $this->stop = true;
    }

    public function process(Envelope $job, int $timeout = 300): bool
    {
        $short = $job->class . ' #' . $job->id;
        $t = hrtime(true);
        try {
            if (function_exists('pcntl_alarm')) {
                // A stuck job ends the process; the job is retried once its reservation expires.
                pcntl_alarm(max(1, $timeout));
            }
            $this->queue->run(Payload::make($job->class, $job->data));
            $this->queue->driver()->delete($job);
            ($this->log)(sprintf('done   %s (%.1f ms)', $short, (hrtime(true) - $t) / 1e6));
            return true;
        } catch (\Throwable $e) {
            $tries = Payload::tries($job->class);
            if ($job->attempts >= $tries || $e instanceof QueueException) {
                $this->queue->driver()->fail($job, $e);
                ($this->log)("failed {$short}: " . $e->getMessage());
            } else {
                $delay = Payload::backoff($job->class, $job->attempts);
                $this->queue->driver()->release($job, $delay);
                ($this->log)("retry  {$short} in {$delay}s (attempt {$job->attempts}/{$tries}): " . $e->getMessage());
            }
            return false;
        } finally {
            if (function_exists('pcntl_alarm')) {
                pcntl_alarm(0);
            }
            gc_collect_cycles();
        }
    }

    private function listenForSignals(): void
    {
        if (!function_exists('pcntl_signal')) {
            return;
        }
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, fn () => $this->stop());
        pcntl_signal(SIGINT, fn () => $this->stop());
        pcntl_signal(SIGALRM, static function (): void {
            fwrite(STDERR, "lyxvo queue: job timed out, worker exits\n");
            exit(1);
        });
    }
}
