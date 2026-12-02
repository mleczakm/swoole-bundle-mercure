<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Tests\Unit\Hub;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SwooleBundle\Mercure\Hub\ProtocolV1;

final class ProtocolV1Test extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function acceptedResources(): iterable
    {
        yield 'https' => ['https://app.example/.well-known/mercure'];
        yield 'localhost' => ['http://localhost:9501/.well-known/mercure'];
        yield 'loopback ipv4' => ['http://127.0.0.1/.well-known/mercure'];
        yield 'loopback ipv6' => ['http://[::1]:9501/.well-known/mercure'];
        yield 'localhost subdomain' => ['http://kiddo.localhost/.well-known/mercure'];
    }

    #[DataProvider('acceptedResources')]
    public function testAcceptsSecureOrLoopbackResources(string $resource): void
    {
        self::assertSame($resource, (new ProtocolV1($resource, 'https://app.example'))->resource);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejectedResources(): iterable
    {
        yield 'plain http' => ['http://app.example/.well-known/mercure'];
        yield 'look-alike host' => ['http://localhost.example.com/.well-known/mercure'];
        yield 'look-alike suffix' => ['http://notlocalhost/.well-known/mercure'];
        yield 'credentials' => ['https://user:pass@app.example/.well-known/mercure'];
        yield 'fragment' => ['https://app.example/.well-known/mercure#x'];
        yield 'other scheme' => ['ftp://localhost/.well-known/mercure'];
        yield 'relative' => ['/.well-known/mercure'];
    }

    #[DataProvider('rejectedResources')]
    public function testRejectsInsecureResources(string $resource): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ProtocolV1($resource, 'https://app.example');
    }

    public function testLoopbackMetadataUrlAndSameOrigin(): void
    {
        $protocol = new ProtocolV1('http://localhost:9501/.well-known/mercure', 'app');

        self::assertSame(
            'http://localhost:9501/.well-known/oauth-protected-resource/.well-known/mercure',
            $protocol->metadataUrl(),
        );
        self::assertTrue($protocol->sameOrigin('http://localhost:9501/page'));
        self::assertFalse($protocol->sameOrigin('http://localhost:9502/page'));
        self::assertFalse($protocol->sameOrigin('https://localhost:9501/page'));
    }
}
