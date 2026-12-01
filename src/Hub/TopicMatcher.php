<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Hub;

use function count;
use function explode;
use function preg_match;
use function preg_quote;
use function preg_replace_callback;
use function str_contains;

/**
 * Matches a topic against a topic selector: "*", an exact string, or an RFC 6570 URI template.
 *
 * Templates are compiled to regular expressions. Every expression operator is supported as far as
 * matching needs (each variable may match any value its expansion could produce); variable values
 * are not extracted.
 */
final class TopicMatcher
{
    private const int CACHE_LIMIT = 1024;

    /** @var array<string, string> */
    private array $compiled = [];

    public function matches(string $topic, string $selector): bool
    {
        if ($selector === '*' || $topic === $selector) {
            return true;
        }

        if (!str_contains($selector, '{')) {
            return false;
        }

        return preg_match($this->compile($selector), $topic) === 1;
    }

    /**
     * @param iterable<string> $topics
     * @param iterable<string|Selection> $selectors
     */
    public function matchesAny(iterable $topics, iterable $selectors): bool
    {
        foreach ($topics as $topic) {
            foreach ($selectors as $selector) {
                if ($selector instanceof Selection ? $selector->matches($topic) : $this->matches($topic, $selector)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function compile(string $template): string
    {
        if (isset($this->compiled[$template])) {
            return $this->compiled[$template];
        }

        $regex = '';
        $quoted = preg_replace_callback(
            '/\{([+#.\/;?&]?)[^}]*\}/',
            static function (array $match): string {
                return "\0" . match ($match[1]) {
                    '+' => '.*',
                    '#' => '(?:#.*)?',
                    '.' => '(?:\.[^\/?#]*)*',
                    '/' => '(?:\/[^\/?#]*)*',
                    ';' => '(?:;[^\/?#]*)*',
                    '?' => '(?:\?[^#]*)?',
                    '&' => '(?:&[^#]*)?',
                    default => '[^\/?#]*',
                } . "\0";
            },
            $template,
        ) ?? $template;

        // Literal segments sit between \0 markers at even positions; expressions at odd ones.
        foreach (explode("\0", $quoted) as $index => $part) {
            $regex .= $index % 2 === 0 ? preg_quote($part, '~') : $part;
        }

        if (count($this->compiled) >= self::CACHE_LIMIT) {
            $this->compiled = [];
        }

        return $this->compiled[$template] = '~^' . $regex . '$~D';
    }
}
