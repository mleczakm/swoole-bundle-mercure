<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\DependencyInjection;

use SwooleBundle\Mercure\DependencyInjection\Compiler\MercureBundleHubPass;
use SwooleBundle\Mercure\Hub\Broadcaster;
use SwooleBundle\Mercure\Hub\Broker;
use SwooleBundle\Mercure\Hub\SwooleHub;
use SwooleBundle\Mercure\Hub\TopicMatcher;
use SwooleBundle\Mercure\Security\Authorizer;
use SwooleBundle\Mercure\Swoole\HubLifecycle;
use SwooleBundle\Mercure\Swoole\HubRequestHandler;
use SwooleBundle\Mercure\Swoole\SwooleBroadcaster;
use SwooleBundle\SwooleBundle\Server\RequestHandler\RequestHandler;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Reference;

/**
 * @phpstan-type MercureConfig array{
 *   enabled: bool,
 *   path: string,
 *   jwt: array{secret: string|null, algorithm: string},
 *   anonymous: bool,
 *   allowed_origins: list<string>,
 *   cookie_name: string,
 *   publish_endpoint: bool,
 *   heartbeat: int,
 *   history_size: int,
 *   history_path: string|null,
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

        $logger = new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE);

        $container->register(TopicMatcher::class, TopicMatcher::class)->setPublic(false);

        $container->register(Broker::class, Broker::class)
            ->setPublic(false)
            ->setArgument('$matcher', new Reference(TopicMatcher::class))
            ->setArgument('$historyPath', $config['history_path'])
            ->setArgument('$historySize', $config['history_size'])
            ->setArgument('$logger', $logger);

        $container->register(SwooleBroadcaster::class, SwooleBroadcaster::class)
            ->setPublic(false)
            ->setArgument('$broker', new Reference(Broker::class))
            ->setArgument('$logger', $logger);
        $container->setAlias(Broadcaster::class, SwooleBroadcaster::class)->setPublic(false);

        $container->register(Authorizer::class, Authorizer::class)
            ->setPublic(false)
            ->setArgument('$secret', $config['jwt']['secret'])
            ->setArgument('$algorithm', $config['jwt']['algorithm']);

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
            ->setArgument('$cookieName', $config['cookie_name'])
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
            ->setArgument('$publicUrl', $config['path'])
            ->setArgument('$cookieName', $config['cookie_name']);

        $container->setParameter(MercureBundleHubPass::PARAMETER_HTTP_PUBLISH, $config['publish_endpoint']);
        $container->setParameter(MercureBundleHubPass::PARAMETER_ENABLED, $config['replace_mercure_bundle_hubs']);
        $container->setParameter(MercureBundleHubPass::PARAMETER_COOKIE_NAME, $config['cookie_name']);
    }
}
