<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane\ComposerChecks\Dto;

/**
 * What the advisory ignore entries of a manifest amount to.
 *
 * @internal
 */
final readonly class AuditIgnoreReportDto
{
    /**
     * @param list<string> $problems entries that fail the lane: no usable expiry, or an expired one
     * @param list<string> $warnings entries about to expire
     */
    public function __construct(
        public array $problems,
        public array $warnings,
    ) {
    }
}
