<?php

declare(strict_types=1);

namespace Lyxvo\Http;

/**
 * Purge Lyxvo Edge Cache entries by tag.
 *
 *     $edge->purge('products');          // after saving a product
 *     $edge->purge('*');                 // everything
 *
 * During a request the purge travels back to Lyxvo Server with the
 * response. From the CLI or a queue worker it is sent to the running
 * server through `storage/framework/lyxvo-server.json` (written by the
 * server, readable only by its user). Without Lyxvo Server it does nothing.
 */
final class EdgeCache
{
    /** @var array<string, true> */
    private array $pending = [];

    private int $depth = 0;

    public function __construct(private readonly string $controlFile)
    {
    }

    /** @return int|null entries removed when sent directly; null when queued with the response or no server runs */
    public function purge(string ...$tags): ?int
    {
        foreach ($tags as $tag) {
            if ($tag !== '*' && preg_match('/^[A-Za-z0-9_.:-]+$/D', $tag) !== 1) {
                throw new \InvalidArgumentException("Invalid edge cache tag \"{$tag}\".");
            }
        }
        if ($this->depth > 0) {
            foreach ($tags as $tag) {
                $this->pending[strtolower($tag)] = true;
            }
            return null;
        }
        return $this->send(array_values($tags));
    }

    /** @internal Application::handle() brackets each request. */
    public function begin(): void
    {
        $this->depth++;
    }

    /** @internal Returns the tags purged during the request. */
    public function end(): ?string
    {
        $this->depth = max(0, $this->depth - 1);
        if ($this->depth > 0 || $this->pending === []) {
            return null;
        }
        $tags = implode(',', array_keys($this->pending));
        $this->pending = [];
        return $tags;
    }

    /** @param list<string> $tags */
    private function send(array $tags): ?int
    {
        $raw = @file_get_contents($this->controlFile);
        $control = $raw === false ? null : json_decode($raw, true);
        if (!is_array($control) || !is_string($control['purge_url'] ?? null) || !is_string($control['secret'] ?? null)) {
            return null;
        }
        if (preg_match('#^http://(127\.0\.0\.1|\[::1\]):\d+/_lyxvo/purge$#D', $control['purge_url']) !== 1) {
            return null; // only ever talk to this machine
        }
        $body = @file_get_contents($control['purge_url'], false, stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "x-lyxvo-secret: {$control['secret']}\r\ncontent-type: text/plain\r\n",
            'content' => implode(',', $tags),
            'timeout' => 2,
            'ignore_errors' => true,
        ]]));
        $result = is_string($body) ? json_decode($body, true) : null;
        return is_array($result) && is_int($result['purged'] ?? null) ? $result['purged'] : null;
    }
}
