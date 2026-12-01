<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Tests\Unit\Swoole;

use PHPUnit\Framework\TestCase;
use SwooleBundle\Mercure\Swoole\QueryString;

final class QueryStringTest extends TestCase
{
    public function testKeepsRepeatedKeys(): void
    {
        self::assertSame(
            ['topic' => ['/a', 'https://x/{id}'], 'flag' => [''], 'data' => ['a b']],
            QueryString::parse('topic=%2Fa&topic=https%3A%2F%2Fx%2F%7Bid%7D&&flag&data=a+b'),
        );
    }

    public function testEmpty(): void
    {
        self::assertSame([], QueryString::parse(''));
    }
}
