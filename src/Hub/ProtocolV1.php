<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Hub;

use BenTools\UrlPattern\Exception\InvalidPatternException;
use BenTools\UrlPattern\URLPattern;
use InvalidArgumentException;
use Uri\WhatWg\Url;

use function count;
use function preg_match;
use function preg_replace_callback;
use function rawurldecode;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strtolower;

final readonly class ProtocolV1
{
    public const int MAX_MATCHERS = 32;
    public const string AUTHORIZATION_DETAIL = 'https://mercure.rocks/authorization-detail';
    public const string METADATA_PATH_PREFIX = '/.well-known/oauth-protected-resource';

    private Url $baseUrl;

    public function __construct(public string $resource, public string $issuer)
    {
        $baseUrl = Url::parse($resource);
        if ($baseUrl === null || !self::secureOrigin($baseUrl)
            || $baseUrl->getUsername() !== null || $baseUrl->getPassword() !== null
            || $baseUrl->getFragment() !== null || $issuer === '') {
            throw new InvalidArgumentException(
                'Mercure 1.0 requires an HTTPS resource URL (plain HTTP only for localhost) and a trusted issuer.',
            );
        }
        $this->baseUrl = $baseUrl;
    }

    public function metadataUrl(): string
    {
        return $this->baseUrl
            ->withPath(self::METADATA_PATH_PREFIX . $this->baseUrl->getPath())
            ->withQuery(null)
            ->toAsciiString();
    }

    public function sameOrigin(string $referrer): bool
    {
        $url = Url::parse($referrer);

        return $url !== null
            && $url->getScheme() === $this->baseUrl->getScheme()
            && $url->getAsciiHost() === $this->baseUrl->getAsciiHost()
            && $url->getPort() === $this->baseUrl->getPort();
    }

    /**
     * @param array<array-key, list<string>> $query
     *
     * @return non-empty-list<Selection>
     */
    public function subscription(array $query): array
    {
        $matchers = [];
        foreach ($query as $name => $values) {
            if (!str_starts_with(strtolower((string) $name), 'match')) {
                continue;
            }

            $type = match ($name) {
                'match', 'match_exact' => 'exact',
                'match_urlpattern' => 'urlpattern',
                default => throw new InvalidArgumentException('Unknown Mercure matcher.'),
            };
            foreach ($values as $value) {
                if (count($matchers) >= self::MAX_MATCHERS) {
                    throw new InvalidArgumentException('Too many Mercure matchers.');
                }
                $matchers[] = $this->selection($value, $type);
            }
        }

        if ($matchers === []) {
            throw new InvalidArgumentException('A Mercure subscription requires a matcher.');
        }

        return $matchers;
    }

    public function selection(string $value, string $type): Selection
    {
        if (strlen($value) > 1024 || !self::validText($value) || !($type === 'exact' || $type === 'urlpattern')) {
            throw new InvalidArgumentException('Invalid Mercure matcher.');
        }
        if ($type === 'exact' || $value === '*') {
            return new Selection($value, $this->resource);
        }

        // Restrict untrusted patterns to the standard syntax without regular expression groups.
        // The size limit bounds compilation and the PCRE work limit bounds matching.
        try {
            $pattern = new URLPattern($value, $this->resource, ['backtrackLimit' => 10000]);
        } catch (InvalidPatternException $e) {
            throw new InvalidArgumentException('Invalid Mercure URL Pattern.', 0, $e);
        }
        if ($pattern->hasRegExpGroups) {
            throw new InvalidArgumentException('Mercure URL Patterns cannot contain regular expression groups.');
        }

        return new Selection($value, $this->resource, $pattern);
    }

    public function validatePublication(Message $message): void
    {
        $basePath = $this->baseUrl->getPath();
        foreach ($message->topics as $topic) {
            if ($topic === '' || $topic === '*' || !self::validText($topic)) {
                throw new InvalidArgumentException('Invalid Mercure topic.');
            }
            $url = Url::parse($topic, $this->baseUrl);
            if ($url !== null) {
                $path = preg_replace_callback('/%[0-9a-f]{2}/i', static function (array $match): string {
                    $decoded = rawurldecode($match[0]);

                    return preg_match('/^[A-Za-z0-9._~-]$/D', $decoded) === 1 ? $decoded : $match[0];
                }, $url->getPath()) ?? '';
                if ($path === $basePath || str_starts_with($path, $basePath . '/')) {
                    throw new InvalidArgumentException('The topic is reserved for the Mercure hub.');
                }
            }
        }

        if ($message->id === 'earliest' || preg_match('/^[!-~](?:[ -~]*[!-~])?$/D', $message->id) !== 1 || str_starts_with($message->id, '#')) {
            throw new InvalidArgumentException('Invalid Mercure event ID.');
        }
        if ($message->type !== null && ($message->type === 'mercure' || !self::validText($message->type))) {
            throw new InvalidArgumentException('Invalid Mercure event type.');
        }
        if (preg_match('//u', $message->data) !== 1 || ($message->retry !== null && $message->retry < 0)) {
            throw new InvalidArgumentException('Invalid Mercure publication.');
        }
    }

    /**
     * HTTPS, or plain HTTP on a loopback host so development servers and tests can use 1.0 mode.
     */
    private static function secureOrigin(Url $url): bool
    {
        $host = $url->getAsciiHost();
        if ($host === null) {
            return false;
        }

        return match ($url->getScheme()) {
            'https' => true,
            'http' => $host === 'localhost' || $host === '127.0.0.1' || $host === '[::1]'
                || str_ends_with($host, '.localhost'),
            default => false,
        };
    }

    private static function validText(string $value): bool
    {
        return preg_match('/^[^\p{Cc}\p{Cf}]*$/uD', $value) === 1;
    }
}
