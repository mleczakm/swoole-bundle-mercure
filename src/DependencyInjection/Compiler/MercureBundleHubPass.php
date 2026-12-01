<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\DependencyInjection\Compiler;

use LogicException;
use SwooleBundle\Mercure\Hub\Broadcaster;
use SwooleBundle\Mercure\Hub\ProtocolV1;
use SwooleBundle\Mercure\Hub\SwooleHub;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\ProtocolVersion;

use function sprintf;

/**
 * Turns every hub symfony/mercure-bundle (0.7+) registered (tag "mercure.hub") into the embedded
 * hub, keeping its public URL, JWT factory and cookie name. The bundle's Twig mercure() helper,
 * authorization cookie, Discovery and Messenger handler then all work against it unchanged.
 *
 * The embedded endpoint and the Symfony hub must use the same protocol and cookie name.
 */
final class MercureBundleHubPass implements CompilerPassInterface
{
    public const string PARAMETER_VERSION = 'swoole_bundle_mercure.protocol_version';
    public const string PARAMETER_HTTP_PUBLISH = 'swoole_bundle_mercure.publish_endpoint';
    public const string PARAMETER_ENABLED = 'swoole_bundle_mercure.replace_mercure_bundle_hubs';
    public const string PARAMETER_COOKIE_NAME = 'swoole_bundle_mercure.cookie_name';

    /**
     * Argument positions of the hub definitions mercure-bundle registers (mirroring Hub::__construct()).
     */
    private const int URL = 0;
    private const int TOKEN_FACTORY = 2;
    private const int PUBLIC_URL = 3;
    private const int COOKIE_NAME = 5;
    private const int PROTOCOL_VERSION = 6;

    public function process(ContainerBuilder $container): void
    {
        if (
            !$container->hasParameter(self::PARAMETER_ENABLED)
            || $container->getParameter(self::PARAMETER_ENABLED) !== true
        ) {
            return;
        }

        $hubs = $container->findTaggedServiceIds('mercure.hub');

        if ($hubs === []) {
            if (!$container->has(HubInterface::class)) {
                $container->setAlias(HubInterface::class, SwooleHub::class);
            }

            return;
        }

        foreach ($hubs as $id => $tags) {
            $arguments = $container->getDefinition($id)->getArguments();

            $protocol = $arguments[self::PROTOCOL_VERSION] ?? null;
            if (!$protocol instanceof ProtocolVersion) {
                // Not a hub definition from mercure-bundle 0.7+: leave it alone.
                continue;
            }

            $version = $container->getParameter(self::PARAMETER_VERSION);
            if ($protocol !== $version) {
                throw new LogicException(sprintf('The Mercure hub "%s" must use the same protocol_version as swoole_bundle_mercure.', $id));
            }

            $cookieName = $container->getParameter(self::PARAMETER_COOKIE_NAME);
            $hubCookie = $arguments[self::COOKIE_NAME] ?? null;
            if ($hubCookie !== null && $hubCookie !== $cookieName
                && !($protocol === ProtocolVersion::V1 && $hubCookie === 'mercure_access_token')) {
                throw new LogicException(sprintf('The Mercure hub "%s" must use the same cookie_name as swoole_bundle_mercure.', $id));
            }

            $replacement = (new Definition(SwooleHub::class))
                ->setArgument('$broadcaster', new Reference(Broadcaster::class))
                ->setArgument('$publicUrl', $arguments[self::PUBLIC_URL] ?? $arguments[self::URL] ?? '')
                ->setArgument('$tokenFactory', $arguments[self::TOKEN_FACTORY] ?? null)
                ->setArgument('$cookieName', $cookieName)
                ->setArgument('$protocolV1', $version === ProtocolVersion::V1 ? new Reference(ProtocolV1::class) : null);

            if ($container->getParameter(self::PARAMETER_HTTP_PUBLISH)) {
                $remoteId = $id . '.remote_publisher';
                $remote = clone $container->getDefinition($id);
                $remote->clearTags()->setPublic(false);
                $container->setDefinition($remoteId, $remote);
                $replacement->setArgument('$remotePublisher', new Reference($remoteId));
            }

            foreach ($tags as $attributes) {
                $replacement->addTag('mercure.hub', $attributes);
            }

            $container->setDefinition($id, $replacement);
        }
    }
}
