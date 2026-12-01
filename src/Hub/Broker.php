<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Hub;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Swoole\Coroutine;
use Throwable;

use function array_slice;
use function count;
use function spl_object_id;

/** Fans out updates to connections held by this worker. Replay is optional and application-backed. */
final class Broker
{
    /** @var array<int, Subscriber> */
    private array $subscribers = [];

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly TopicMatcher $matcher = new TopicMatcher(),
        ?LoggerInterface $logger = null,
        private readonly ?CacheHistory $history = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    public function recordPublication(Message $message): void
    {
        try {
            $this->history?->append($message);
        } catch (Throwable $exception) {
            $this->logger->warning('Mercure history write failed.', ['exception' => $exception]);
        }
    }

    public function dispatch(Message $message): void
    {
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
        return $this->replay($lastEventId)[0];
    }

    public function lastEventId(): ?string
    {
        return $this->replay(null)[1];
    }

    /**
     * Read the replay and its cursor from one cache snapshot.
     *
     * @return array{list<Message>|null, string|null}
     */
    public function replay(?string $lastEventId, bool $fromEarliest = false): array
    {
        try {
            $history = $this->history?->messages() ?? [];
        } catch (Throwable $exception) {
            $this->logger->warning('Mercure history read failed.', ['exception' => $exception]);
            $history = [];
        }

        $lastKnown = ($history[count($history) - 1] ?? null)?->id;
        if ($fromEarliest) {
            return [$history, $lastKnown];
        }
        if ($lastEventId !== null) {
            foreach ($history as $index => $message) {
                if ($message->id === $lastEventId) {
                    return [array_slice($history, $index + 1), $lastKnown];
                }
            }
        }

        return [null, $lastKnown];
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
