<?php

declare(strict_types=1);

namespace LTS\PHPQA\Arkitect\Dto;

/**
 * One rule the project's PHPArkitect entry config registers. The identifier is
 * the bracketed one ending its because clause, null when the clause ends with
 * none; the summary is the rule index's where the identifier is indexed, else
 * the because clause.
 *
 * @internal
 */
final readonly class ActiveArkitectRuleDto
{
    /**
     * @param list<string> $that   the expressions selecting classes
     * @param list<string> $should the expressions those classes must satisfy
     */
    public function __construct(
        public ?string $identifier,
        public string $summary,
        public ?string $because,
        public ?string $docPath,
        public array $that,
        public array $should,
    ) {
    }
}
