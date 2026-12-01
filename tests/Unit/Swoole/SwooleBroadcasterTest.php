<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Tests\Unit\Swoole;

use PHPUnit\Framework\TestCase;
use SwooleBundle\Mercure\Hub\Broker;
use SwooleBundle\Mercure\Hub\Message;
use SwooleBundle\Mercure\Swoole\SwooleBroadcaster;

final class SwooleBroadcasterTest extends TestCase
{
    public function testWithoutServerDispatchesLocally(): void
    {
        $broker = new Broker();

        (new SwooleBroadcaster($broker))->broadcast(new Message('1', ['/a'], ''));

        self::assertSame('1', $broker->lastEventId());
    }

    public function testReceivesOwnPipeMessages(): void
    {
        $broker = new Broker();
        $broadcaster = new SwooleBroadcaster($broker);

        self::assertTrue($broadcaster->receive(SwooleBroadcaster::PIPE_PREFIX . (new Message('7', ['/a'], 'x'))->toJson()));
        self::assertSame('7', $broker->lastEventId());
    }

    public function testIgnoresForeignPipeMessages(): void
    {
        $broker = new Broker();
        $broadcaster = new SwooleBroadcaster($broker);

        self::assertFalse($broadcaster->receive('something else'));
        self::assertFalse($broadcaster->receive(['array']));
        self::assertNull($broker->lastEventId());
    }

    public function testSwallowsMalformedOwnMessages(): void
    {
        $broker = new Broker();

        self::assertTrue((new SwooleBroadcaster($broker))->receive(SwooleBroadcaster::PIPE_PREFIX . '{'));
        self::assertNull($broker->lastEventId());
    }
}
