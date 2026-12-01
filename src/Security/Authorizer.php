<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Security;

use InvalidArgumentException;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Hmac\Sha384;
use Lcobucci\JWT\Signer\Hmac\Sha512;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\LooseValidAt;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use Psr\Clock\ClockInterface;
use Throwable;

use function array_values;
use function is_array;
use function is_string;

/**
 * Verifies the signed JWTs of the Mercure protocol and reads their "mercure" claim
 * ({"subscribe": [...], "publish": [...]}).
 */
final readonly class Authorizer
{
    public const array ALGORITHMS = ['hmac.sha256', 'hmac.sha384', 'hmac.sha512', 'rsa.sha256', 'rsa.sha384', 'rsa.sha512'];

    private ?SignedWith $signedWith;

    private Parser $parser;

    private Validator $validator;

    private LooseValidAt $validAt;

    public function __construct(
        ?string $secret,
        string $algorithm = 'hmac.sha256',
        ClockInterface $clock = new SystemClock(),
    ) {
        $this->signedWith = $secret === null || $secret === ''
            ? null
            : new SignedWith(self::signer($algorithm), InMemory::plainText($secret));
        $this->parser = new Parser(new JoseEncoder());
        $this->validator = new Validator();
        $this->validAt = new LooseValidAt($clock);
    }

    /**
     * @throws InvalidToken when the token is malformed, badly signed, expired, or no secret is configured
     */
    public function authorize(string $jwt): Claims
    {
        if ($this->signedWith === null) {
            throw new InvalidToken('The hub has no JWT secret configured.');
        }

        if ($jwt === '') {
            throw new InvalidToken('Empty JWT.');
        }

        try {
            $token = $this->parser->parse($jwt);
        } catch (Throwable $e) {
            throw new InvalidToken('Malformed JWT.', 0, $e);
        }

        if (!$token instanceof UnencryptedToken) {
            throw new InvalidToken('Malformed JWT.');
        }

        if (!$this->validator->validate($token, $this->signedWith, $this->validAt)) {
            throw new InvalidToken('Invalid JWT signature or validity period.');
        }

        $claim = $token->claims()->get('mercure');
        if (!is_array($claim)) {
            return new Claims();
        }

        return new Claims(self::selectors($claim['subscribe'] ?? []), self::selectors($claim['publish'] ?? []));
    }

    private static function signer(string $algorithm): Signer
    {
        return match ($algorithm) {
            'hmac.sha256' => new Sha256(),
            'hmac.sha384' => new Sha384(),
            'hmac.sha512' => new Sha512(),
            'rsa.sha256' => new Rsa\Sha256(),
            'rsa.sha384' => new Rsa\Sha384(),
            'rsa.sha512' => new Rsa\Sha512(),
            default => throw new InvalidArgumentException("Unsupported JWT algorithm \"{$algorithm}\"."),
        };
    }

    /**
     * @return list<string>
     */
    private static function selectors(mixed $value): array
    {
        if (is_string($value)) {
            return [$value];
        }

        if (!is_array($value)) {
            return [];
        }

        $selectors = [];
        foreach (array_values($value) as $selector) {
            if (is_string($selector)) {
                $selectors[] = $selector;
            }
        }

        return $selectors;
    }
}
