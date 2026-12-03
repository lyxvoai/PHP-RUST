<?php

declare(strict_types=1);

namespace Lyxvo\Foundation;

use Lyxvo\Http\HttpException;
use Lyxvo\Http\Request;
use Lyxvo\Http\Response;

/**
 * Turns exceptions into responses. Details (class, file, trace) are shown
 * only when `app.debug` is true; otherwise clients see a generic message and
 * the details go to the error log.
 */
class ExceptionHandler
{
    public function __construct(private readonly bool $debug = false)
    {
    }

    public function render(\Throwable $e, Request $request): Response
    {
        $status = $e instanceof HttpException ? $e->status : 500;
        if ($status >= 500) {
            $this->report($e, $request);
        }
        $message = $e instanceof HttpException && $status < 500 ? $e->getMessage() : Response::reason($status);
        if ($this->debug && $status >= 500) {
            $message = $e->getMessage() !== '' ? $e->getMessage() : $message;
        }

        if ($request->wantsJson()) {
            $body = ['error' => ['status' => $status, 'message' => $message]];
            if ($e instanceof HttpException && $status < 500) {
                $body['error'] = [...$body['error'], ...$e->details];
            }
            if ($this->debug) {
                $body['error']['exception'] = $e::class;
                $body['error']['at'] = $e->getFile() . ':' . $e->getLine();
                $body['error']['trace'] = array_slice(explode("\n", $e->getTraceAsString()), 0, 30);
            }
            $response = Response::json($body, $status);
        } else {
            $response = Response::html($this->page($status, $message, $e, $e instanceof HttpException && $status < 500 ? $e->details : []), $status);
        }
        if ($e instanceof HttpException) {
            foreach ($e->headers as $name => $value) {
                $response = $response->withHeader($name, $value);
            }
        }
        return $response;
    }

    public function report(\Throwable $e, ?Request $request = null): void
    {
        $where = $request !== null ? " [{$request->method} {$request->path}]" : '';
        error_log(sprintf('lyxvo: %s%s: %s at %s:%d', $e::class, $where, $e->getMessage(), $e->getFile(), $e->getLine()));
    }

    /** @param array<string, mixed> $info */
    private function page(int $status, string $message, \Throwable $e, array $info = []): string
    {
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $details = '';
        if (is_array($info['fields'] ?? null)) {
            $details .= '<ul>';
            foreach ($info['fields'] as $field => $messages) {
                foreach ((array) $messages as $m) {
                    $details .= '<li><strong>' . $h((string) $field) . '</strong>: ' . $h(is_string($m) ? $m : '') . '</li>';
                }
            }
            $details .= '</ul>';
        }
        if ($this->debug) {
            $details .= '<pre style="white-space:pre-wrap;font-size:13px;background:#f4f4f5;padding:16px;border-radius:8px;overflow:auto">'
                . $h($e::class . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n\n" . $e->getTraceAsString())
                . '</pre>';
        }
        return '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . $status . ' ' . $h(Response::reason($status)) . '</title>'
            . '<body style="font-family:system-ui,sans-serif;max-width:720px;margin:10vh auto;padding:0 16px;color:#18181b">'
            . '<h1 style="font-size:56px;margin:0">' . $status . '</h1><p style="font-size:18px">' . $h($message) . '</p>'
            . $details . '</body></html>';
    }
}
