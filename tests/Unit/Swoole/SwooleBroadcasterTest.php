<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Tests\Unit\Swoole;

use PHPUnit\Framework\TestCase;
use SwooleBundle\Mercure\Hub\Broker;
use SwooleBundle\Mercure\Hub\Message;
use SwooleBundle\Mercure\Hub\Subscriber;
use SwooleBundle\Mercure\Swoole\SwooleBroadcaster;

use function Swoole\Coroutine\run;

final class SwooleBroadcasterTest extends TestCase
{
    public function testWithoutServerDispatchesLocally(): void
    {
        run(static function (): void {
            $broker = new Broker();
            $subscriber = new Subscriber(['/a'], null);
            $broker->subscribe($subscriber);
            $message = new Message('1', ['/a'], '');

            (new SwooleBroadcaster($broker))->broadcast($message);

            self::assertSame($message, $subscriber->queue->pop(0.01));
        });
    }

    public function testReceivesOwnPipeMessages(): void
    {
        run(static function (): void {
            $broker = new Broker();
            $subscriber = new Subscriber(['/a'], null);
            $broker->subscribe($subscriber);
            $broadcaster = new SwooleBroadcaster($broker);
            $message = new Message('7', ['/a'], 'x');

            self::assertTrue($broadcaster->receive(SwooleBroadcaster::PIPE_PREFIX . $message->toJson()));
            self::assertEquals($message, $subscriber->queue->pop(0.01));
        });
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
