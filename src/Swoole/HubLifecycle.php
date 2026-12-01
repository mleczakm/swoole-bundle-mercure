<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Swoole;

use Swoole\Server;
use SwooleBundle\Mercure\Hub\Broker;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerExitedEvent;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerStoppedEvent;
use SwooleBundle\SwooleBundle\Server\Configurator\Configurator;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Wires the hub into the server before it forks (pipe messages between workers) and closes
 * every subscription when a worker stops, so open streams never hold up a reload.
 */
final readonly class HubLifecycle implements Configurator, EventSubscriberInterface
{
    public function __construct(
        private Broker $broker,
        private SwooleBroadcaster $broadcaster,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            // onWorkerExit repeats while a reloading worker waits for its event loop to drain -
            // open SSE connections are exactly what would keep it busy until max_wait_time.
            WorkerExitedEvent::NAME => 'stop',
            WorkerStoppedEvent::NAME => 'stop',
        ];
    }

    public function configure(Server $server): void
    {
        $this->broadcaster->attach($server);

        $server->on('pipeMessage', function (Server $server, int $srcWorkerId, mixed $data): void {
            $this->broadcaster->receive($data);
        });
    }

    public function stop(): void
    {
        $this->broker->closeAll();
    }
}
