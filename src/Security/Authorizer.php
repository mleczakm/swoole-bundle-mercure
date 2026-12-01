<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Security;

use DateTimeImmutable;
use InvalidArgumentException;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\Ecdsa;
use Lcobucci\JWT\Signer\Eddsa;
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
use SwooleBundle\Mercure\Hub\ProtocolV1;
use Throwable;

use function array_is_list;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function strlen;
use function strtolower;

/**
 * Verifies the signed JWTs of the Mercure protocol and reads their "mercure" claim
 * ({"subscribe": [...], "publish": [...]}).
 */
final readonly class Authorizer
{
    public const array ALGORITHMS = ['hmac.sha256', 'hmac.sha384', 'hmac.sha512', 'rsa.sha256', 'rsa.sha384', 'rsa.sha512', 'ecdsa.sha256', 'eddsa'];

    private ?SignedWith $signedWith;

    private Parser $parser;

    private Validator $validator;

    private LooseValidAt $validAt;

    public function __construct(
        ?string $secret,
        string $algorithm = 'hmac.sha256',
        ClockInterface $clock = new SystemClock(),
        private ?ProtocolV1 $protocolV1 = null,
    ) {
        $this->signedWith = $secret === null || $secret === ''
            ? null
            : new SignedWith(
                self::signer($algorithm),
                $algorithm === 'eddsa' ? InMemory::base64Encoded($secret) : InMemory::plainText($secret),
            );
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

        if ($jwt === '' || ($this->protocolV1 !== null && strlen($jwt) > 32768)) {
            throw new InvalidToken('Invalid JWT length.');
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

        if ($this->protocolV1 !== null) {
            return $this->accessTokenClaims($token, $this->protocolV1);
        }

        $claim = $token->claims()->get('mercure');
        if (!is_array($claim)) {
            return new Claims();
        }

        return new Claims(self::selectors($claim['subscribe'] ?? []), self::selectors($claim['publish'] ?? []));
    }

    private function accessTokenClaims(UnencryptedToken $token, ProtocolV1 $protocol): Claims
    {
        $type = $token->headers()->get('typ');
        $claims = $token->claims();
        $exp = $claims->get('exp');
        if (
            !is_string($type) || !in_array(strtolower($type), ['at+jwt', 'application/at+jwt'], true)
            || $claims->get('iss') !== $protocol->issuer
            || !in_array($protocol->resource, (array) $claims->get('aud'), true)
            || !$exp instanceof DateTimeImmutable
        ) {
            throw new InvalidToken('Invalid Mercure access token claims.');
        }

        $details = $claims->get('authorization_details', []);
        if (!is_array($details) || !array_is_list($details) || count($details) > ProtocolV1::MAX_MATCHERS) {
            throw new InvalidToken('Invalid Mercure authorization details.');
        }

        $subscribe = $publish = [];
        $count = 0;
        foreach ($details as $detail) {
            if (!is_array($detail) || !is_string($detail['type'] ?? null)) {
                throw new InvalidToken('Invalid authorization detail.');
            }
            if ($detail['type'] !== ProtocolV1::AUTHORIZATION_DETAIL) {
                continue;
            }

            $actions = $detail['actions'] ?? null;
            $topics = $detail['topics'] ?? null;
            if (!is_array($actions) || !array_is_list($actions) || $actions === [] || !is_array($topics)
                || !array_is_list($topics) || $topics === [] || ($count += count($topics)) > ProtocolV1::MAX_MATCHERS) {
                throw new InvalidToken('Invalid Mercure grant.');
            }
            foreach ($actions as $action) {
                if (!is_string($action)) {
                    throw new InvalidToken('Invalid Mercure action.');
                }
            }

            foreach ($topics as $topic) {
                if (!is_array($topic) || !is_string($topic['match'] ?? null)) {
                    throw new InvalidToken('Invalid Mercure topic matcher.');
                }
                $matcherType = $topic + ['match_type' => 'exact'];
                if (!is_string($matcherType['match_type'])) {
                    throw new InvalidToken('Invalid Mercure matcher type.');
                }
                try {
                    $selector = $protocol->selection($topic['match'], $matcherType['match_type']);
                } catch (InvalidArgumentException $exception) {
                    throw new InvalidToken('Invalid Mercure topic matcher.', 0, $exception);
                }

                if (in_array('subscribe', $actions, true)) {
                    $subscribe[] = $selector;
                }
                if (in_array('publish', $actions, true)) {
                    $publish[] = $selector;
                }
            }
        }

        return new Claims($subscribe, $publish, $exp->getTimestamp());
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
            'ecdsa.sha256' => new Ecdsa\Sha256(),
            'eddsa' => new Eddsa(),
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
