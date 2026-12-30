<?php

declare(strict_types=1);

namespace LTS\PHPQA\Arkitect\Dto;

/**
 * The PHPArkitect rules active in a project: the entry config they were read
 * from (null when none was loaded), and a note saying why there is no rule
 * when there is none.
 *
 * @internal
 */
final readonly class ActiveArkitectRulesDto
{
    /** @param list<ActiveArkitectRuleDto> $rules */
    public function __construct(
        public ?string $configPath = null,
        public ?string $note = null,
        public array $rules = [],
    ) {
    }
}
