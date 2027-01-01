<?php

declare(strict_types=1);

/*
 * The tools php-qa-ci runs on itself and ships to nobody. Their identifiers are
 * indexed by qaConfig/rule-docs.json.
 */

use LTS\PHPQA\Pipeline\Tool\Dto\ToolDefinitionDto;
use LTS\PHPQA\Pipeline\Tool\PhaseEnum;
use LTS\PHPQA\Pipeline\Tool\PipelineBuilder;
use LTS\PHPQA\Tests\Support\PharReproducibilityTool;

return static fn (PipelineBuilder $pipeline): PipelineBuilder => $pipeline
    ->withTool(
        new ToolDefinitionDto(
            name: PharReproducibilityTool::NAME,
            aliases: [PharReproducibilityTool::NAME],
            description: 'the self-built PHARs are what build/ builds (in CI, or when named)',
            phase: PhaseEnum::StaticAnalysis->value,
            supportsPaths: false,
            banner: 'Rebuilding The Self-Built PHARs',
        ),
        new PharReproducibilityTool(),
    )
;
