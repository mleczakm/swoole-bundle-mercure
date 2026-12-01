<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Tests\Unit\DependencyInjection;

use LogicException;
use PHPUnit\Framework\TestCase;
use Swoole\Http\Request;
use Swoole\Http\Response;
use SwooleBundle\Mercure\DependencyInjection\Compiler\MercureBundleHubPass;
use SwooleBundle\Mercure\DependencyInjection\SwooleBundleMercureExtension;
use SwooleBundle\Mercure\Hub\ProtocolV1;
use SwooleBundle\Mercure\Hub\SwooleHub;
use SwooleBundle\Mercure\Hub\TopicMatcher;
use SwooleBundle\Mercure\Security\Authorizer;
use SwooleBundle\Mercure\Swoole\HubLifecycle;
use SwooleBundle\Mercure\Swoole\HubRequestHandler;
use SwooleBundle\SwooleBundle\Server\RequestHandler\RequestHandler;
use Symfony\Bundle\MercureBundle\DependencyInjection\MercureExtension;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\Grant;
use Symfony\Component\Mercure\ProtocolVersion;

final class SwooleBundleMercureExtensionTest extends TestCase
{
    private const string SECRET = 'a-very-long-secret-for-hmac-sha256-tokens!';

    public function testDisabledByDefault(): void
    {
        $container = $this->container();
        (new SwooleBundleMercureExtension())->load([[]], $container);

        self::assertFalse($container->hasDefinition(HubRequestHandler::class));
    }

    public function testDecoratesTheSwooleRequestHandlerOutsideTheKernelContext(): void
    {
        $container = $this->container();
        (new SwooleBundleMercureExtension())->load([['enabled' => true, 'jwt' => ['secret' => self::SECRET]]], $container);

        $definition = $container->getDefinition(HubRequestHandler::class);
        self::assertSame(
            [RequestHandler::class, null, SwooleBundleMercureExtension::REQUEST_HANDLER_PRIORITY],
            $definition->getDecoratedService(),
        );
        self::assertTrue($container->getDefinition(HubLifecycle::class)->hasTag('swoole_bundle.server_configurator'));

        $container->addCompilerPass(new MercureBundleHubPass());
        $container->addCompilerPass(new PublicHubAliasPass());
        $container->compile();

        self::assertInstanceOf(HubRequestHandler::class, $container->get(RequestHandler::class));
    }

    public function testStandaloneHubWithoutMercureBundle(): void
    {
        $container = $this->container();
        (new SwooleBundleMercureExtension())->load([['enabled' => true]], $container);
        $container->addCompilerPass(new MercureBundleHubPass());
        $container->addCompilerPass(new PublicHubAliasPass());
        $container->compile();

        $hub = $container->get(HubInterface::class);
        self::assertInstanceOf(SwooleHub::class, $hub);
        self::assertSame('/.well-known/mercure', $hub->getPublicUrl());
    }

    public function testReplacesMercureBundleHubs(): void
    {
        $container = $this->container();
        $this->loadMercureBundle($container, '0.x');
        (new SwooleBundleMercureExtension())->load([['enabled' => true, 'jwt' => ['secret' => self::SECRET]]], $container);
        $container->addCompilerPass(new MercureBundleHubPass());
        $container->addCompilerPass(new PublicHubAliasPass());
        $container->compile();

        $hub = $container->get(HubInterface::class);
        self::assertInstanceOf(SwooleHub::class, $hub);
        self::assertSame('/.well-known/mercure', $hub->getPublicUrl());
        self::assertSame(ProtocolVersion::Legacy, $hub->getProtocolVersion());
        self::assertSame('mercureAuthorization', $hub->getCookieName());

        $factory = $hub->getFactory();
        self::assertNotNull($factory);
        $token = $factory->create([new Grant([Grant::ACTION_SUBSCRIBE], ['/payments/1'])]);

        // The hub's own verifier accepts what the bundle's factory mints.
        self::assertSame(['/payments/1'], (new Authorizer(self::SECRET))->authorize($token)->subscribe);
    }

    public function testReplacesMercure10HubAndAcceptsItsTokens(): void
    {
        $resource = 'https://hub.example/.well-known/mercure';
        $container = $this->container();
        $this->loadMercureBundle($container, '1.0', $resource);
        (new SwooleBundleMercureExtension())->load([[
            'enabled' => true,
            'protocol_version' => '1.0',
            'resource' => $resource,
            'jwt' => ['secret' => self::SECRET, 'issuer' => 'app'],
        ]], $container);
        $container->addCompilerPass(new MercureBundleHubPass());
        $container->addCompilerPass(new PublicHubAliasPass());
        $container->compile();

        $hub = $container->get(HubInterface::class);
        self::assertInstanceOf(SwooleHub::class, $hub);
        self::assertSame(ProtocolVersion::V1, $hub->getProtocolVersion());
        self::assertSame('__Secure-mercure_access_token', $hub->getCookieName());
        self::assertSame($resource, $hub->getPublicUrl());

        $factory = $hub->getFactory();
        self::assertNotNull($factory);
        $token = $factory->create([new Grant([Grant::ACTION_SUBSCRIBE], ['/payments/1'])]);
        $claims = (new Authorizer(self::SECRET, protocolV1: new ProtocolV1($resource, 'app')))->authorize($token);
        self::assertTrue((new TopicMatcher())->matchesAny(['/payments/1'], $claims->subscribe));
    }

    public function testRefusesMismatchedHubProtocol(): void
    {
        $container = $this->container();
        $this->loadMercureBundle($container, '1.0');
        (new SwooleBundleMercureExtension())->load([['enabled' => true, 'jwt' => ['secret' => self::SECRET]]], $container);
        $container->addCompilerPass(new MercureBundleHubPass());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('the same protocol_version');

        $container->compile();
    }

    private function loadMercureBundle(ContainerBuilder $container, string $protocol, string $publicUrl = '/.well-known/mercure'): void
    {
        (new MercureExtension())->load([[
            'hubs' => [
                'default' => [
                    'url' => 'http://localhost/.well-known/mercure',
                    'public_url' => $publicUrl,
                    'protocol_version' => $protocol,
                    'jwt' => [
                        'secret' => self::SECRET,
                        'publish' => '*',
                        'claims' => ['iss' => 'app', 'sub' => 'app', 'client_id' => 'app'],
                    ],
                ],
            ],
        ]], $container);
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.project_dir', __DIR__);
        $container->setParameter('kernel.build_dir', __DIR__);
        $container->setParameter('kernel.cache_dir', __DIR__);
        $container->register(RequestHandler::class, InnerHandler::class)->setPublic(true);

        return $container;
    }
}

final class PublicHubAliasPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $container->getAlias(HubInterface::class)->setPublic(true);
    }
}

final class InnerHandler implements RequestHandler
{
    public function handle(Request $request, Response $response): void {}
}
