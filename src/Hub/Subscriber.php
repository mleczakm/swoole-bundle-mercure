<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Hub;

use Swoole\Coroutine\Channel;

/**
 * One open subscription: what it asked for, what its token allows, and the bounded queue
 * the broker fills and the connection drains.
 */
final class Subscriber
{
    public readonly Channel $queue;

    /**
     * @param non-empty-list<string|Selection> $topicSelectors selectors from the "topic" query parameters
     * @param list<string|Selection>|null $privateSelectors selectors the subscriber's JWT allows; null when anonymous
     * @param positive-int $capacity updates buffered before the subscriber is dropped as too slow
     */
    public function __construct(
        public readonly array $topicSelectors,
        public readonly ?array $privateSelectors,
        int $capacity = 64,
        public readonly ?int $expiresAt = null,
    ) {
        $this->queue = new Channel($capacity);
    }

    public function canReceive(Message $message, TopicMatcher $matcher): bool
    {
        if (!$matcher->matchesAny($message->topics, $this->topicSelectors)) {
            return false;
        }

        if (!$message->private) {
            return true;
        }

        return $this->privateSelectors !== null && $matcher->matchesAny($message->topics, $this->privateSelectors);
    }

    /**
     * Queues without ever blocking the publisher. False when the queue is full or closed.
     */
    public function offer(Message $message): bool
    {
        if ($this->queue->isFull()) {
            return false;
        }

        return $this->queue->push($message, 0.001);
    }

    public function close(): void
    {
        $this->queue->close();
    }
}
