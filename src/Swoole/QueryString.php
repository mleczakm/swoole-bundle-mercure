<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Swoole;

use function explode;
use function str_contains;
use function strtok;
use function urldecode;

/**
 * Parses a query string or form body keeping repeated keys (topic=a&topic=b), which
 * PHP's parse_str() collapses to the last value.
 *
 * @internal
 */
final class QueryString
{
    /**
     * @return array<array-key, list<string>>
     */
    public static function parse(string $query): array
    {
        $values = [];

        $pair = strtok($query, '&');
        while ($pair !== false) {
            // strtok() skips empty tokens, so "a=1&&b=2" yields two pairs.
            [$name, $value] = str_contains($pair, '=') ? explode('=', $pair, 2) : [$pair, ''];
            $values[urldecode($name)][] = urldecode($value);
            $pair = strtok('&');
        }

        return $values;
    }
}
