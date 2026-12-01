<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Security;

use SwooleBundle\Mercure\Hub\Selection;

/**
 * The "mercure" claim of a verified JWT.
 */
final readonly class Claims
{
    /**
     * @param list<string|Selection> $subscribe topic selectors of private updates the bearer may receive
     * @param list<string|Selection> $publish topic selectors the bearer may publish to
     */
    public function __construct(
        public array $subscribe = [],
        public array $publish = [],
        public ?int $expiresAt = null,
    ) {}
}
