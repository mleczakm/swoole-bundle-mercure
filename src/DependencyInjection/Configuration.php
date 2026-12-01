<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\DependencyInjection;

use SwooleBundle\Mercure\Security\Authorizer;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

use function is_bool;

final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('swoole_bundle_mercure');

        $treeBuilder->getRootNode()
            ->addDefaultsIfNotSet()
            ->beforeNormalization()
                ->ifTrue(static fn($v): bool => is_bool($v) || $v === null)
                ->then(static fn($v): array => ['enabled' => (bool) $v])
            ->end()
            ->children()
                ->booleanNode('enabled')
                    ->info('Serve a Mercure hub from the Swoole HTTP workers.')
                    ->defaultFalse()
                    ->treatNullLike(false)
                ->end()
                ->scalarNode('path')
                    ->info('Path of the hub endpoint, served ahead of the Symfony kernel.')
                    ->defaultValue('/.well-known/mercure')
                    ->cannotBeEmpty()
                ->end()
                ->arrayNode('jwt')
                    ->info('Key verifying subscriber (and publisher) JWTs. Without it only public updates can be received.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('secret')->defaultNull()->end()
                        ->enumNode('algorithm')->values(Authorizer::ALGORITHMS)->defaultValue('hmac.sha256')->end()
                    ->end()
                ->end()
                ->arrayNode('allowed_origins')->scalarPrototype()->cannotBeEmpty()->end()->defaultValue([])->end()
                ->booleanNode('anonymous')
                    ->info('Accept subscribers without a JWT (they receive public updates only).')
                    ->defaultTrue()
                ->end()
                ->scalarNode('cookie_name')
                    ->info('Cookie carrying the subscriber JWT.')
                    ->defaultValue('mercureAuthorization')
                    ->cannotBeEmpty()
                ->end()
                ->booleanNode('publish_endpoint')
                    ->info('Accept updates POSTed to the hub with a publisher JWT, for publishers outside the server process.')
                    ->defaultFalse()
                ->end()
                ->integerNode('heartbeat')
                    ->info('Seconds between keep-alive comments on an idle stream.')
                    ->defaultValue(15)
                    ->min(1)
                    ->max(3600)
                ->end()
                ->scalarNode('history_path')->defaultNull()->end()
                ->integerNode('history_size')
                    ->info('Recent updates kept per worker for clients reconnecting with Last-Event-ID; 0 disables replay.')
                    ->defaultValue(100)
                    ->min(0)
                ->end()
                ->integerNode('subscriber_buffer')
                    ->info('Updates queued per subscriber before it is dropped as too slow (it reconnects and replays).')
                    ->defaultValue(64)
                    ->min(1)
                ->end()
                ->booleanNode('replace_mercure_bundle_hubs')
                    ->info('Replace the hubs of symfony/mercure-bundle with the embedded one, so publish() stays in-process.')
                    ->defaultTrue()
                ->end()
            ->end();

        return $treeBuilder;
    }
}
