<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Support;

use LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto;
use LTS\PHPQA\Pipeline\Tool\Dto\ToolResultDto;
use LTS\PHPQA\Pipeline\Tool\ToolContext;
use LTS\PHPQA\Pipeline\Tool\ToolInterface;
use LTS\PHPQA\Pipeline\Tool\ToolOutcomeEnum;

/**
 * This repository's own tool, registered in qaConfig/pipeline.php: the PHARs it
 * builds itself are what their manifests under build/ build. A rebuild is slow
 * and needs the network, so it runs in CI, or when the tool is named with -t.
 *
 * @internal
 */
final readonly class PharReproducibilityTool implements ToolInterface
{
    /** The name `-t` selects it by. */
    public const string NAME = 'pharReproducibility';

    /** The stable identifier printed with a failure. */
    public const string IDENTIFIER = 'phpqaciRepo.pharReproducible';

    public function name(): string
    {
        return self::NAME;
    }

    public function identifier(): string
    {
        return self::IDENTIFIER;
    }

    public function run(ToolContext $context): ToolResultDto
    {
        if (!$context->config->ci && self::NAME !== $context->config->singleTool) {
            return ToolResultDto::skipped('the PHARs are rebuilt in CI, or with -t ' . self::NAME);
        }

        $root  = $context->config->paths->projectRoot;
        $build = ToolResultDto::fromProcessResult(
            $context->processes->run(new ProcessSpecDto(['bash', 'scripts/build-phar.bash', '--all', '--force'], $root)),
            'build-phar',
            1,
        );
        if (ToolOutcomeEnum::Passed !== $build->outcome) {
            $context->writeIdentifier(self::IDENTIFIER);

            return $build;
        }

        $status = $context->processes->run(new ProcessSpecDto(['git', 'status', '--porcelain', '--', 'vendor-phar'], $root, streamOutput: false));
        if (!$status->succeeded()) {
            $context->writeIdentifier(self::IDENTIFIER);

            return ToolResultDto::failed('git status could not compare vendor-phar (' . $status->describeExit() . ')');
        }

        $changed = rtrim($status->stdout);
        if ('' === $changed) {
            return ToolResultDto::passed();
        }

        $context->writeln('');
        $context->writeln('ERROR: a rebuild from build/ is not the committed PHAR:');
        $context->writeln($changed);
        $context->writeln('');
        $context->writeln('TO FIX: change the build manifest or its prepare.bash, never the built tree, and');
        $context->writeln('commit what scripts/build-phar.bash --all --force writes.');
        $context->writeIdentifier(self::IDENTIFIER);

        return ToolResultDto::failed('a committed PHAR differs from its rebuild');
    }
}
