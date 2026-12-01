<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Hub;

/**
 * Delivers a published update to every subscriber of the hub, whichever worker holds them.
 */
interface Broadcaster
{
    public function broadcast(Message $message): void;
}
