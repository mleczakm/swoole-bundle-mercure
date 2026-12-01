<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Security;

/**
 * The "mercure" claim of a verified JWT.
 */
final readonly class Claims
{
    /**
     * @param list<string> $subscribe topic selectors of private updates the bearer may receive
     * @param list<string> $publish topic selectors the bearer may publish to
     */
    public function __construct(
        public array $subscribe = [],
        public array $publish = [],
    ) {}
}
