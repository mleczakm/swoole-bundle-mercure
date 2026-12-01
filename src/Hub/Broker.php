<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Hub;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Swoole\Coroutine;

use function array_shift;
use function array_slice;
use function count;
use function spl_object_id;

/**
 * Per-worker fan-out: the subscribers connected to this worker, and a bounded history of
 * recent updates for reconnecting clients (Last-Event-ID).
 *
 * Every HTTP worker receives every update (see {@see \SwooleBundle\Mercure\Swoole\SwooleBroadcaster}),
 * so each worker's history is complete on its own and no shared memory is needed.
 */
final class Broker
{
    /** @var array<int, Subscriber> */
    private array $subscribers = [];

    /** @var list<Message> */
    private array $history = [];

    private readonly ?SqliteHistory $disk;

    private readonly LoggerInterface $logger;

    /**
     * @param int<0, max> $historySize
     */
    public function __construct(
        private readonly TopicMatcher $matcher = new TopicMatcher(),
        private readonly int $historySize = 100,
        ?LoggerInterface $logger = null,
        ?string $historyPath = null,
    ) {
        $this->disk = $historyPath !== null && $historySize > 0 ? new SqliteHistory($historyPath, $historySize) : null;
        $this->logger = $logger ?? new NullLogger();
    }

    public function recordPublication(Message $message): void
    {
        $this->disk?->append($message);
    }

    public function dispatch(Message $message): void
    {
        if ($this->disk === null && $this->historySize > 0) {
            $this->history[] = $message;
            if (count($this->history) > $this->historySize) {
                array_shift($this->history);
            }
        }

        if ($this->subscribers === []) {
            return;
        }

        // Channels only work inside a coroutine; pipe messages arrive in one when the server has
        // enable_coroutine, but guard anyway rather than fatal in the callback.
        if (Coroutine::getCid() < 0) {
            Coroutine::create(fn() => $this->deliver($message));

            return;
        }

        $this->deliver($message);
    }

    public function subscribe(Subscriber $subscriber): void
    {
        $this->subscribers[spl_object_id($subscriber)] = $subscriber;
    }

    public function unsubscribe(Subscriber $subscriber): void
    {
        unset($this->subscribers[spl_object_id($subscriber)]);
    }

    /**
     * Updates published after the given event id, oldest first; null when the id is not (or
     * no longer) in the history, in which case nothing can be replayed.
     *
     * @return list<Message>|null
     */
    public function since(string $lastEventId): ?array
    {
        if ($this->disk !== null) {
            return $this->disk->since($lastEventId);
        }

        foreach ($this->history as $index => $message) {
            if ($message->id === $lastEventId) {
                return array_slice($this->history, $index + 1);
            }
        }

        return null;
    }

    public function lastEventId(): ?string
    {
        if ($this->disk !== null) {
            return $this->disk->lastId();
        }

        $last = $this->history[count($this->history) - 1] ?? null;

        return $last?->id;
    }

    public function subscriberCount(): int
    {
        return count($this->subscribers);
    }

    public function matcher(): TopicMatcher
    {
        return $this->matcher;
    }

    /**
     * Ends every open subscription, e.g. when the worker stops: their connections finish and
     * nothing keeps the worker's event loop alive.
     */
    public function closeAll(): void
    {
        $subscribers = $this->subscribers;
        $this->subscribers = [];

        foreach ($subscribers as $subscriber) {
            $subscriber->close();
        }
    }

    private function deliver(Message $message): void
    {
        foreach ($this->subscribers as $id => $subscriber) {
            if (!$subscriber->canReceive($message, $this->matcher)) {
                continue;
            }

            if (!$subscriber->offer($message)) {
                // A client that cannot keep up would otherwise grow memory without bound. It
                // reconnects with Last-Event-ID and catches up from the history.
                $this->logger->notice('Mercure subscriber dropped: its queue is full.', ['subscriber' => $id]);
                unset($this->subscribers[$id]);
                $subscriber->close();
            }
        }
    }
}
