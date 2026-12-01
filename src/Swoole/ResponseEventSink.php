<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Swoole;

use Swoole\Http\Response;

/**
 * @internal
 */
final readonly class ResponseEventSink implements EventSink
{
    public function __construct(private Response $response) {}

    public function write(string $chunk): bool
    {
        // isWritable() first: write() on a connection the client already closed emits a warning,
        // which an application error handler may turn into an exception.
        return $this->response->isWritable() && $this->response->write($chunk);
    }

    public function close(): void
    {
        if ($this->response->isWritable()) {
            $this->response->end();
        }
    }
}
