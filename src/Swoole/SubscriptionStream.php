<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Swoole;

use SwooleBundle\Mercure\Hub\Broker;
use SwooleBundle\Mercure\Hub\Message;
use SwooleBundle\Mercure\Hub\Subscriber;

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
     * @param list<Message> $replay
     */
    public function run(Subscriber $subscriber, EventSink $sink, array $replay = []): void
    {
        $this->broker->subscribe($subscriber);

        try {
            // A first chunk flushes the headers, so EventSource fires "open" right away.
            if (!$sink->write(":\n\n")) {
                return;
            }

            $matcher = $this->broker->matcher();
            foreach ($replay as $message) {
                if ($subscriber->canReceive($message, $matcher) && !$sink->write($message->toServerSentEvent())) {
                    return;
                }
            }

            while (true) {
                $message = $subscriber->queue->pop($this->heartbeatSeconds);

                if ($message instanceof Message) {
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
}
