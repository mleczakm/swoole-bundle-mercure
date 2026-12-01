<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Tests\Unit\Security;

use DateTimeImmutable;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token\Builder;
use PHPUnit\Framework\TestCase;
use SwooleBundle\Mercure\Security\Authorizer;
use SwooleBundle\Mercure\Security\InvalidToken;

final class AuthorizerTest extends TestCase
{
    private const string SECRET = 'a-very-long-secret-for-hmac-sha256-tokens!';

    /**
     * @param array<string, mixed> $mercure
     */
    public static function token(array $mercure, string $secret = self::SECRET, ?DateTimeImmutable $expiresAt = null): string
    {
        $builder = (new Builder(new JoseEncoder(), ChainedFormatter::default()))->withClaim('mercure', $mercure);
        if ($expiresAt !== null) {
            $builder = $builder->expiresAt($expiresAt);
        }

        return $builder->getToken(new Sha256(), InMemory::plainText($secret))->toString();
    }

    public function testReadsMercureClaim(): void
    {
        $claims = (new Authorizer(self::SECRET))->authorize(self::token([
            'subscribe' => ['/payments/1', '/users/{id}'],
            'publish' => '*',
        ]));

        self::assertSame(['/payments/1', '/users/{id}'], $claims->subscribe);
        self::assertSame(['*'], $claims->publish);
    }

    public function testTokenWithoutMercureClaimGrantsNothing(): void
    {
        $token = (new Builder(new JoseEncoder(), ChainedFormatter::default()))
            ->getToken(new Sha256(), InMemory::plainText(self::SECRET))
            ->toString();

        $claims = (new Authorizer(self::SECRET))->authorize($token);

        self::assertSame([], $claims->subscribe);
        self::assertSame([], $claims->publish);
    }

    public function testRejectsWrongSignature(): void
    {
        $this->expectException(InvalidToken::class);

        (new Authorizer(self::SECRET))->authorize(self::token([], 'another-very-long-secret-for-hmac-sha256!!'));
    }

    public function testRejectsExpiredToken(): void
    {
        $this->expectException(InvalidToken::class);

        (new Authorizer(self::SECRET))->authorize(self::token([], self::SECRET, new DateTimeImmutable('-1 minute')));
    }

    public function testRejectsGarbage(): void
    {
        $this->expectException(InvalidToken::class);

        (new Authorizer(self::SECRET))->authorize('not.a.jwt');
    }

    public function testRejectsEverythingWithoutSecret(): void
    {
        $this->expectException(InvalidToken::class);

        (new Authorizer(null))->authorize(self::token([]));
    }
}
