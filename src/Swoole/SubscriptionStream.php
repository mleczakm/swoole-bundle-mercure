<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Swoole;

use Closure;
use SwooleBundle\Mercure\Hub\Broker;
use SwooleBundle\Mercure\Hub\Message;
use SwooleBundle\Mercure\Hub\Subscriber;

use function microtime;
use function min;

use const SWOOLE_CHANNEL_CLOSED;

/**
 * Drives one subscription for the lifetime of its connection: replays missed history, then
 * writes queued updates as they arrive and a comment line as heartbeat while idle.
 *
 * @internal
 */
final readonly class SubscriptionStream
{
    /**
     * @param positive-int|float $heartbeatSeconds
     */
    public function __construct(
        private Broker $broker,
        private int|float $heartbeatSeconds = 15,
    ) {}

    /**
     * Blocks the calling coroutine until the client disconnects or the subscriber is closed.
     *
     * @param Closure(): list<Message> $prepareReplay
     */
    public function run(Subscriber $subscriber, EventSink $sink, Closure $prepareReplay): void
    {
        $this->broker->subscribe($subscriber);

        try {
            $replay = $prepareReplay();
            // A first chunk flushes the headers, so EventSource fires "open" right away.
            if ($this->remaining($subscriber) <= 0 || !$sink->write(":\n\n")) {
                return;
            }

            $matcher = $this->broker->matcher();
            $replayed = [];
            foreach ($replay as $message) {
                if (!$subscriber->canReceive($message, $matcher)) {
                    continue;
                }
                if ($this->remaining($subscriber) <= 0 || !$sink->write($message->toServerSentEvent())) {
                    return;
                }
                $replayed[$message->deliveryId] = true;
            }

            while (($timeout = $this->remaining($subscriber)) > 0) {
                $message = $subscriber->queue->pop($timeout);
                if ($this->remaining($subscriber) <= 0) {
                    return;
                }

                if ($message instanceof Message) {
                    // A publication can reach the live queue while the cache snapshot is read.
                    if (isset($replayed[$message->deliveryId])) {
                        unset($replayed[$message->deliveryId]);

                        continue;
                    }
                    if (!$sink->write($message->toServerSentEvent())) {
                        return;
                    }

                    continue;
                }

                if ($subscriber->queue->errCode === SWOOLE_CHANNEL_CLOSED) {
                    return;
                }

                // Idle: the heartbeat keeps proxies from timing the connection out and is how a
                // silently vanished client gets noticed.
                if (!$sink->write(":\n\n")) {
                    return;
                }
            }
        } finally {
            $this->broker->unsubscribe($subscriber);
            $subscriber->close();
            $sink->close();
        }
    }

    /** @phpstan-impure */
    private function remaining(Subscriber $subscriber): float
    {
        return $subscriber->expiresAt === null
            ? $this->heartbeatSeconds
            : min($this->heartbeatSeconds, $subscriber->expiresAt - microtime(true));
    }
}
