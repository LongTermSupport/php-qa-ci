<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Tool\Dto;

use LTS\PHPQA\Pipeline\Tool\ToolGateEnum;

/**
 * One row of the tool registry: what `-t` tokens select it, where it runs,
 * and how it is described.
 *
 * `$phase` names the phase a leaf tool belongs to (a PhaseDto name, e.g.
 * PhaseEnum::Linting->value), the phase a phase runner runs, and is null for
 * a pseudo-tool. `$isPhaseRunner` marks the `all*` entries, whose target is a
 * phase rather than a leaf tool. `$target` names the canonical tool a
 * pseudo-tool actually runs (`uniterate` runs `phpunit`). `$banner` is printed
 * before the tool runs as part of a phase.
 *
 * `$supportsAgentMode` declares that the lane can write the per-file JSON
 * reports `--agent-mode` promises. It defaults to false and the CLI refuses
 * the run for a tool that leaves it so, because a lane that quietly printed
 * its ordinary output instead would leave the caller waiting for a report
 * nothing had written.
 *
 * A consuming project constructs one to register its own tool through
 * PipelineBuilder::withTool().
 *
 * @api
 */
final readonly class ToolDefinitionDto
{
    /** @param list<string> $aliases the accepted -t tokens beside the canonical name, which the registry always accepts */
    public function __construct(
        public string $name,
        public array $aliases,
        public string $description,
        public ?string $phase,
        public bool $supportsPaths,
        public ToolGateEnum $gate = ToolGateEnum::None,
        public ?string $banner = null,
        public bool $isPhaseRunner = false,
        public ?string $target = null,
        public bool $supportsJson = false,
        public bool $supportsAgentMode = false,
    ) {
    }

    /**
     * Every token that selects this tool, the canonical name included.
     *
     * @return list<string>
     */
    public function tokens(): array
    {
        return \in_array($this->name, $this->aliases, true) ? $this->aliases : [$this->name, ...$this->aliases];
    }

    /** The "a|b|c" display form of the accepted tokens. */
    public function display(): string
    {
        return implode('|', $this->aliases);
    }
}
