<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Swoole;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Swoole\Server;
use SwooleBundle\Mercure\Hub\Broadcaster;
use SwooleBundle\Mercure\Hub\Broker;
use SwooleBundle\Mercure\Hub\Message;

use function is_int;
use function is_string;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Fans an update out to every HTTP (event) worker of the Swoole server.
 *
 * The publishing worker dispatches to its own broker directly and pipes the update to the
 * others with Server::sendMessage(); a task worker (Messenger handlers on swoole://task)
 * holds no subscribers and only pipes. Outside a started server (CLI, tests) the update
 * goes to the local broker only - publish from inside the server, or POST to the hub.
 */
final class SwooleBroadcaster implements Broadcaster
{
    public const string PIPE_PREFIX = "swoole-bundle-mercure\0";

    private ?Server $server = null;

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly Broker $broker,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    public function attach(Server $server): void
    {
        $this->server = $server;
    }

    public function inWorker(): bool
    {
        $workerId = $this->server?->worker_id;

        return is_int($workerId) && $workerId >= 0;
    }

    public function broadcast(Message $message): void
    {
        $this->broker->recordPublication($message);
        $server = $this->server;
        $workerId = $server?->worker_id;

        if ($server === null || !is_int($workerId) || $workerId < 0) {
            $this->broker->dispatch($message);

            return;
        }

        $isTaskWorker = (bool) $server->taskworker;
        $workerCount = (int) ($server->setting['worker_num'] ?? 1);
        $payload = self::PIPE_PREFIX . $message->toJson();

        for ($target = 0; $target < $workerCount; $target++) {
            if (!$isTaskWorker && $target === $workerId) {
                continue;
            }

            if (!$server->sendMessage($payload, $target)) {
                $this->logger->warning('Mercure update could not be piped to a worker.', [
                    'worker' => $target,
                    'update' => $message->id,
                ]);
            }
        }

        if (!$isTaskWorker) {
            $this->broker->dispatch($message);
        }
    }

    /**
     * Handles a pipe message; false when it was not sent by this broadcaster.
     */
    public function receive(mixed $data): bool
    {
        if (!is_string($data) || !str_starts_with($data, self::PIPE_PREFIX)) {
            return false;
        }

        try {
            $message = Message::fromJson(substr($data, strlen(self::PIPE_PREFIX)));
        } catch (InvalidArgumentException $e) {
            $this->logger->error('Malformed Mercure update received over the worker pipe.', ['exception' => $e]);

            return true;
        }

        $this->broker->dispatch($message);

        return true;
    }
}
