<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\DependencyInjection;

use SwooleBundle\Mercure\DependencyInjection\Compiler\MercureBundleHubPass;
use SwooleBundle\Mercure\Hub\Broadcaster;
use SwooleBundle\Mercure\Hub\Broker;
use SwooleBundle\Mercure\Hub\CacheHistory;
use SwooleBundle\Mercure\Hub\ProtocolV1;
use SwooleBundle\Mercure\Hub\SwooleHub;
use SwooleBundle\Mercure\Hub\TopicMatcher;
use SwooleBundle\Mercure\Security\Authorizer;
use SwooleBundle\Mercure\Swoole\HubLifecycle;
use SwooleBundle\Mercure\Swoole\HubRequestHandler;
use SwooleBundle\Mercure\Swoole\SwooleBroadcaster;
use SwooleBundle\SwooleBundle\Server\RequestHandler\RequestHandler;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Mercure\ProtocolVersion;

/**
 * @phpstan-type MercureConfig array{
 *   enabled: bool,
 *   path: string,
 *   protocol_version: string,
 *   resource: string|null,
 *   jwt: array{secret: string|null, algorithm: string, issuer: string|null},
 *   anonymous: bool,
 *   allowed_origins: list<string>,
 *   cookie_name: string|null,
 *   publish_endpoint: bool,
 *   heartbeat: int,
 *   history_size: int,
 *   history_pool: string|null,
 *   history_lock_factory: string|null,
 *   subscriber_buffer: int,
 *   replace_mercure_bundle_hubs: bool,
 * }
 */
final class SwooleBundleMercureExtension extends Extension
{
    /**
     * Outside swoole-bundle's ContextReleasingHttpKernelRequestHandler (-1000), so a subscription
     * never acquires a coroutine context of pooled services; inside the Xdebug handler (-1100).
     */
    public const int REQUEST_HANDLER_PRIORITY = -1050;

    public function getAlias(): string
    {
        return 'swoole_bundle_mercure';
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        /** @var MercureConfig $config */
        $config = $this->processConfiguration(new Configuration(), $configs);

        if (!$config['enabled']) {
            return;
        }

        $version = ProtocolVersion::from($config['protocol_version']);
        $cookieName = $config['cookie_name'] ?? $version->getDefaultCookieName();
        $protocolV1 = null;
        if ($version === ProtocolVersion::V1) {
            if ($config['resource'] === null || $config['jwt']['issuer'] === null) {
                throw new InvalidConfigurationException('Mercure 1.0 requires resource and jwt.issuer.');
            }
            $container->register(ProtocolV1::class)
                ->setArguments([$config['resource'], $config['jwt']['issuer']]);
            $protocolV1 = new Reference(ProtocolV1::class);
        }

        $history = null;
        if ($config['history_pool'] !== null && $config['history_size'] > 0) {
            if ($config['history_lock_factory'] === null) {
                throw new InvalidConfigurationException('Mercure history_pool requires a shared history_lock_factory.');
            }
            $container->register(CacheHistory::class)->setArguments([
                new Reference($config['history_pool']),
                new Reference($config['history_lock_factory']),
                $config['history_size'],
            ]);
            $history = new Reference(CacheHistory::class);
        }

        $logger = new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE);

        $container->register(TopicMatcher::class, TopicMatcher::class)->setPublic(false);

        $container->register(Broker::class, Broker::class)
            ->setPublic(false)
            ->setArgument('$matcher', new Reference(TopicMatcher::class))
            ->setArgument('$history', $history)
            ->setArgument('$logger', $logger);

        $container->register(SwooleBroadcaster::class, SwooleBroadcaster::class)
            ->setPublic(false)
            ->setArgument('$broker', new Reference(Broker::class))
            ->setArgument('$logger', $logger);
        $container->setAlias(Broadcaster::class, SwooleBroadcaster::class)->setPublic(false);

        $container->register(Authorizer::class, Authorizer::class)
            ->setPublic(false)
            ->setArgument('$secret', $config['jwt']['secret'])
            ->setArgument('$algorithm', $config['jwt']['algorithm'])
            ->setArgument('$protocolV1', $protocolV1);

        $container->register(HubRequestHandler::class, HubRequestHandler::class)
            ->setPublic(false)
            ->setDecoratedService(RequestHandler::class, null, self::REQUEST_HANDLER_PRIORITY)
            ->setArgument('$decorated', new Reference(HubRequestHandler::class . '.inner'))
            ->setArgument('$broker', new Reference(Broker::class))
            ->setArgument('$broadcaster', new Reference(Broadcaster::class))
            ->setArgument('$authorizer', new Reference(Authorizer::class))
            ->setArgument('$path', $config['path'])
            ->setArgument('$allowedOrigins', $config['allowed_origins'])
            ->setArgument('$allowAnonymous', $config['anonymous'])
            ->setArgument('$publishEndpoint', $config['publish_endpoint'])
            ->setArgument('$cookieName', $cookieName)
            ->setArgument('$protocolV1', $protocolV1)
            ->setArgument('$heartbeatSeconds', $config['heartbeat'])
            ->setArgument('$subscriberCapacity', $config['subscriber_buffer'])
            ->setArgument('$logger', $logger);

        $container->register(HubLifecycle::class, HubLifecycle::class)
            ->setPublic(false)
            ->setArgument('$broker', new Reference(Broker::class))
            ->setArgument('$broadcaster', new Reference(SwooleBroadcaster::class))
            ->addTag('kernel.event_subscriber')
            // Configurators run before the server forks: the pipe callback must be registered
            // then, and the broker/broadcaster pair is shared by everything in each worker.
            ->addTag('swoole_bundle.server_configurator');

        // A hub usable without symfony/mercure-bundle (e.g. autowired HubInterface).
        $container->register(SwooleHub::class, SwooleHub::class)
            ->setPublic(false)
            ->setArgument('$broadcaster', new Reference(Broadcaster::class))
            ->setArgument('$publicUrl', $config['resource'] ?? $config['path'])
            ->setArgument('$cookieName', $cookieName)
            ->setArgument('$protocolV1', $protocolV1);

        $container->setParameter(MercureBundleHubPass::PARAMETER_HTTP_PUBLISH, $config['publish_endpoint']);
        $container->setParameter(MercureBundleHubPass::PARAMETER_ENABLED, $config['replace_mercure_bundle_hubs']);
        $container->setParameter(MercureBundleHubPass::PARAMETER_COOKIE_NAME, $cookieName);
        $container->setParameter(MercureBundleHubPass::PARAMETER_VERSION, $version);
    }
}
