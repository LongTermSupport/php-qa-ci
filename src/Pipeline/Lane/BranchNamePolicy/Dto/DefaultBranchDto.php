<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\Dto;

/**
 * The repository's default branch and, in words, what answered.
 *
 * @internal
 */
final readonly class DefaultBranchDto
{
    public function __construct(
        public string $name,
        public string $answeredBy,
    ) {
    }
}
