<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\DependencyInjection\Compiler;

use SwooleBundle\Mercure\Hub\Broadcaster;
use SwooleBundle\Mercure\Hub\SwooleHub;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Mercure\FrankenPhpHub;
use Symfony\Component\Mercure\Hub;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\LcobucciFactory;
use Symfony\Component\Mercure\ProtocolVersion;

use function array_key_exists;
use function is_a;
use function is_string;
use function str_starts_with;
use function substr;

/**
 * Turns every hub symfony/mercure-bundle registered (tag "mercure.hub") into the embedded hub,
 * keeping its public URL and token factory, and switches that factory to the legacy protocol the
 * embedded hub speaks. The bundle's Twig mercure() helper, authorization cookie, Discovery and
 * Messenger handler then all work against it unchanged.
 */
final class MercureBundleHubPass implements CompilerPassInterface
{
    public const string PARAMETER_ENABLED = 'swoole_bundle_mercure.replace_mercure_bundle_hubs';
    public const string PARAMETER_COOKIE_NAME = 'swoole_bundle_mercure.cookie_name';

    /**
     * Argument positions in the definitions symfony/mercure-bundle registers.
     */
    private const int REMOTE_HUB_FACTORY = 2;
    private const int REMOTE_HUB_PUBLIC_URL = 3;
    private const int REMOTE_HUB_URL = 0;
    private const int FRANKENPHP_HUB_PUBLIC_URL = 0;
    private const int FRANKENPHP_HUB_FACTORY = 1;
    private const int LCOBUCCI_PROTOCOL_VERSION = 4;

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
            $original = $container->getDefinition($id);
            $class = $original->getClass() ?? '';

            [$publicUrl, $factory] = match (true) {
                is_a($class, Hub::class, true) => [
                    ($original->getArguments()[self::REMOTE_HUB_PUBLIC_URL] ?? null)
                        ?? ($original->getArguments()[self::REMOTE_HUB_URL] ?? null),
                    $original->getArguments()[self::REMOTE_HUB_FACTORY] ?? null,
                ],
                is_a($class, FrankenPhpHub::class, true) => [
                    $original->getArguments()[self::FRANKENPHP_HUB_PUBLIC_URL] ?? null,
                    $original->getArguments()[self::FRANKENPHP_HUB_FACTORY] ?? null,
                ],
                default => [null, null],
            };

            if ($publicUrl === null) {
                // A hub class this pass doesn't know the arguments of: leave it alone.
                continue;
            }

            if ($factory instanceof Reference) {
                $this->useLegacyProtocol($container, (string) $factory);
            }

            $replacement = (new Definition(SwooleHub::class))
                ->setArgument('$broadcaster', new Reference(Broadcaster::class))
                ->setArgument('$publicUrl', $publicUrl)
                ->setArgument('$tokenFactory', $factory)
                ->setArgument('$cookieName', $container->getParameter(self::PARAMETER_COOKIE_NAME));

            foreach ($tags as $attributes) {
                $replacement->addTag('mercure.hub', $attributes);
            }

            $container->setDefinition($id, $replacement);
        }
    }

    private function useLegacyProtocol(ContainerBuilder $container, string $factoryId): void
    {
        // mercure-bundle wraps its factory as ".lazy.<id>" (a closure over the real one).
        $realId = str_starts_with($factoryId, '.lazy.') ? substr($factoryId, 6) : $factoryId;

        if (!$container->hasDefinition($realId)) {
            return;
        }

        $definition = $container->getDefinition($realId);
        $class = $definition->getClass();
        if (!is_string($class) || !is_a($class, LcobucciFactory::class, true)) {
            return;
        }

        $arguments = $definition->getArguments();
        // Positional arguments before it must exist for a positional replacement.
        for ($i = 0; $i < self::LCOBUCCI_PROTOCOL_VERSION; $i++) {
            if (!array_key_exists($i, $arguments)) {
                return;
            }
        }

        $definition->setArgument(self::LCOBUCCI_PROTOCOL_VERSION, ProtocolVersion::Legacy);
    }
}
