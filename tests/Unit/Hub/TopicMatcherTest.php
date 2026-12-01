<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Tests\Unit\Hub;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SwooleBundle\Mercure\Hub\TopicMatcher;

final class TopicMatcherTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function cases(): iterable
    {
        yield 'wildcard' => ['https://example.com/books/1', '*', true];
        yield 'exact' => ['https://example.com/books/1', 'https://example.com/books/1', true];
        yield 'exact mismatch' => ['https://example.com/books/1', 'https://example.com/books/2', false];
        yield 'simple variable' => ['https://example.com/books/1', 'https://example.com/books/{id}', true];
        yield 'simple variable stops at slash' => ['https://example.com/books/1/pages', 'https://example.com/books/{id}', false];
        yield 'reserved expansion spans slashes' => ['/payments/a/b', '/payments/{+rest}', true];
        yield 'literal regex chars are escaped' => ['/axb', '/a.{x}', false];
        yield 'literal dot matches itself' => ['/a.json', '/a.{format}', true];
        yield 'path segments' => ['/users/1/2', '/users{/ids}', true];
        yield 'query' => ['/search?q=1', '/search{?q}', true];
        yield 'no template no match' => ['/payments/1', '/payments/', false];
        yield 'template must match whole topic' => ['/payments/1/x', '/payments/{id}', false];
    }

    #[DataProvider('cases')]
    public function testMatches(string $topic, string $selector, bool $expected): void
    {
        self::assertSame($expected, (new TopicMatcher())->matches($topic, $selector));
    }

    public function testMatchesAny(): void
    {
        $matcher = new TopicMatcher();

        self::assertTrue($matcher->matchesAny(['/a', '/b'], ['/c', '/b']));
        self::assertFalse($matcher->matchesAny(['/a'], []));
    }
}
