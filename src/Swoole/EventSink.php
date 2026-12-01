<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Swoole;

/**
 * Where a subscription's event stream is written: a Swoole HTTP response in production.
 */
interface EventSink
{
    /**
     * @return bool false once the client is gone
     *
     * @phpstan-impure
     */
    public function write(string $chunk): bool;

    public function close(): void;
}
