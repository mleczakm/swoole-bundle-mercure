<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Hub;

use BenTools\UrlPattern\URLPattern;

final readonly class Selection
{
    public function __construct(
        private string $pattern,
        private string $resource,
        private ?URLPattern $urlPattern = null,
    ) {}

    public function matches(string $topic): bool
    {
        if ($this->pattern === '*') {
            return true;
        }

        return $this->urlPattern !== null ? $this->urlPattern->test($topic, $this->resource) : $this->pattern === $topic;
    }
}
