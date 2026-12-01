<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Tests\Unit\Hub;

use PHPUnit\Framework\TestCase;
use SwooleBundle\Mercure\Hub\Broker;
use SwooleBundle\Mercure\Hub\CacheHistory;
use SwooleBundle\Mercure\Hub\Message;
use SwooleBundle\Mercure\Hub\Subscriber;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

use function array_map;
use function Swoole\Coroutine\run;

use const SWOOLE_CHANNEL_CLOSED;

final class BrokerTest extends TestCase
{
    public function testDeliversPublicUpdatesByTopic(): void
    {
        $received = [];

        run(static function () use (&$received): void {
            $broker = new Broker();
            $books = new Subscriber(['/books/{id}'], null);
            $authors = new Subscriber(['/authors/{id}'], null);
            $broker->subscribe($books);
            $broker->subscribe($authors);

            $broker->dispatch(new Message('1', ['/books/1'], 'book'));

            $received['books'] = $books->queue->length();
            $received['authors'] = $authors->queue->length();
        });

        self::assertSame(['books' => 1, 'authors' => 0], $received);
    }

    public function testPrivateUpdatesNeedMatchingClaims(): void
    {
        $received = [];

        run(static function () use (&$received): void {
            $broker = new Broker();
            $anonymous = new Subscriber(['/payments/{id}'], null);
            $other = new Subscriber(['/payments/{id}'], ['/payments/2']);
            $owner = new Subscriber(['/payments/{id}'], ['/payments/1']);
            foreach ([$anonymous, $other, $owner] as $subscriber) {
                $broker->subscribe($subscriber);
            }

            $broker->dispatch(new Message('1', ['/payments/1'], 'paid', true));

            $received = [$anonymous->queue->length(), $other->queue->length(), $owner->queue->length()];
        });

        self::assertSame([0, 0, 1], $received);
    }

    public function testDropsSubscriberWhoseQueueIsFull(): void
    {
        $state = [];

        run(static function () use (&$state): void {
            $broker = new Broker();
            $slow = new Subscriber(['*'], null, 1);
            $broker->subscribe($slow);

            $broker->dispatch(new Message('1', ['/a'], ''));
            $broker->dispatch(new Message('2', ['/a'], ''));

            $state = [$broker->subscriberCount(), $slow->offer(new Message('3', ['/a'], ''))];
        });

        self::assertSame([0, false], $state, 'dropped and closed');
    }

    public function testHistoryReplaysAfterKnownId(): void
    {
        $pool = new ArrayAdapter();
        $locks = new LockFactory(new InMemoryStore());
        $writer = new Broker(history: new CacheHistory($pool, $locks, 2));
        foreach (['1', '2', '3'] as $id) {
            $writer->recordPublication(new Message($id, ['/a'], ''));
        }
        $broker = new Broker(history: new CacheHistory($pool, $locks, 2));

        self::assertSame('3', $broker->lastEventId());
        self::assertSame(['3'], array_map(static fn(Message $m): string => $m->id, $broker->since('2') ?? []));
        self::assertNull($broker->since('1'), 'evicted from the bounded history');
        self::assertSame([], $broker->since('3'));
        $pool->clear();
        self::assertNull($broker->lastEventId());
    }

    public function testDefaultBrokerKeepsNoHistory(): void
    {
        $broker = new Broker();
        $message = new Message('id', ['/a'], 'private', true);
        $broker->recordPublication($message);
        $broker->dispatch($message);

        self::assertNull($broker->lastEventId());
        self::assertNull($broker->since('id'));
    }

    public function testCloseAllEndsSubscriptions(): void
    {
        $closed = false;

        run(static function () use (&$closed): void {
            $broker = new Broker();
            $subscriber = new Subscriber(['*'], null);
            $broker->subscribe($subscriber);

            $broker->closeAll();

            $popped = $subscriber->queue->pop(0.01);
            $closed = $popped === false
                && $subscriber->queue->errCode === SWOOLE_CHANNEL_CLOSED
                && $broker->subscriberCount() === 0;
        });

        self::assertTrue($closed);
    }
}
