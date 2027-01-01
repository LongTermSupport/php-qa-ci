<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small;

use Closure;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto;
use LTS\PHPQA\Pipeline\Tool\PhaseEnum;
use LTS\PHPQA\Pipeline\Tool\PipelineBuilder;
use LTS\PHPQA\Pipeline\Tool\ToolOutcomeEnum;
use LTS\PHPQA\Tests\Support\ContextFactory;
use LTS\PHPQA\Tests\Support\PharReproducibilityTool;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
#[Small]
final class PharReproducibilityToolTest extends TestCase
{
    private ContextFactory $factory;

    #[Override]
    protected function setUp(): void
    {
        $this->factory = ContextFactory::create();
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->factory->project->remove();
    }

    #[Test]
    public function thisRepositoryRegistersTheToolInAPhaseThatRuns(): void
    {
        $register = require __DIR__ . '/../../qaConfig/pipeline.php';
        self::assertInstanceOf(Closure::class, $register);

        $pipeline = $register(PipelineBuilder::defaults());
        self::assertInstanceOf(PipelineBuilder::class, $pipeline);
        $built = $pipeline->build();

        self::assertInstanceOf(PharReproducibilityTool::class, $built->tools[PharReproducibilityTool::NAME] ?? null);
        self::assertSame(PhaseEnum::StaticAnalysis->value, $built->registry->definition(PharReproducibilityTool::NAME)->phase);
    }

    #[Test]
    public function aRebuildThatChangesNothingPasses(): void
    {
        $this->factory->processes->willSucceed()->willSucceed();

        $result = new PharReproducibilityTool()->run($this->factory->context());

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertSame(
            ['bash scripts/build-phar.bash --all --force', 'git status --porcelain -- vendor-phar'],
            $this->factory->processes->commandLines(),
        );
    }

    #[Test]
    public function aRebuiltPharThatDiffersFails(): void
    {
        $this->factory->processes->willSucceed()->willSucceed(" M vendor-phar/rector.phar\n");

        $result  = new PharReproducibilityTool()->run($this->factory->context());
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertStringContainsString('vendor-phar/rector.phar', $printed);
        self::assertStringContainsString(PharReproducibilityTool::IDENTIFIER, $printed);
    }

    #[Test]
    public function aFailedBuildFails(): void
    {
        $this->factory->processes->willFail();

        $result = new PharReproducibilityTool()->run($this->factory->context());

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertCount(1, $this->factory->processes->specs);
    }

    #[Test]
    public function aStatusThatCannotBeReadFails(): void
    {
        $this->factory->processes->willSucceed()->willReturn(new ProcessResultDto(128, '', 'not a repository'));

        $result = new PharReproducibilityTool()->run($this->factory->context());

        self::assertNotSame(ToolOutcomeEnum::Passed, $result->outcome);
    }

    #[Test]
    public function aLocalFullRunDoesNotBuild(): void
    {
        $config = $this->factory->builder(ci: false)->build();

        $result = new PharReproducibilityTool()->run($this->factory->context($config));

        self::assertSame(ToolOutcomeEnum::Skipped, $result->outcome);
        self::assertSame([], $this->factory->processes->specs);
    }

    #[Test]
    public function aLocalRunThatNamesTheToolBuilds(): void
    {
        $this->factory->processes->willSucceed()->willSucceed();
        $config = $this->factory->builder(ci: false, singleTool: PharReproducibilityTool::NAME)->build();

        $result = new PharReproducibilityTool()->run($this->factory->context($config));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
    }
}
