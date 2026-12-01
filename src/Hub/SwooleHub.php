<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Hub;

use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;
use Symfony\Component\Mercure\ProtocolVersion;
use Symfony\Component\Mercure\Update;

/**
 * symfony/mercure hub backed by the embedded broker: publish() is an in-process call, no
 * HTTP round-trip and no publisher JWT. Speaks the legacy (0.x) protocol - "topic" query
 * parameters, the "mercure" JWT claim and the "mercureAuthorization" cookie.
 */
final readonly class SwooleHub implements HubInterface
{
    public function __construct(
        private Broadcaster $broadcaster,
        private string $publicUrl,
        private ?TokenFactoryInterface $tokenFactory = null,
        private string $cookieName = 'mercureAuthorization',
    ) {}

    public function getPublicUrl(): string
    {
        return $this->publicUrl;
    }

    public function getFactory(): ?TokenFactoryInterface
    {
        return $this->tokenFactory;
    }

    public function publish(Update $update): string
    {
        $message = Message::fromUpdate($update);
        $this->broadcaster->broadcast($message);

        return $message->id;
    }

    public function getProtocolVersion(): ProtocolVersion
    {
        return ProtocolVersion::Legacy;
    }

    public function getCookieName(): string
    {
        return $this->cookieName;
    }
}
