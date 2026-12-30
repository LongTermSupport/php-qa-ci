<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Lane\Git;

use LTS\PHPQA\Pipeline\Lane\Git\GitRepository;
use LTS\PHPQA\Pipeline\Tool\ToolOutcomeEnum;
use LTS\PHPQA\Tests\Support\ContextFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(GitRepository::class)]
#[UsesClass(\LTS\PHPQA\Changelog\ReleaseVersionPolicy::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\ConfigPathResolver::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\CoverageDriverEnum::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\DeadCodeOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\InfectionOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\PhpUnitOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\ProjectPathsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\QaConfigDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\TypeCoverageOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\EnvironmentReader::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\QaConfigBuilder::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\LogArchiver::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\PhpInvoker::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Tool\Dto\ToolResultDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Tool\ToolContext::class)]
#[UsesClass(ToolOutcomeEnum::class)]
#[Small]
final class GitRepositoryTest extends TestCase
{
    private const string IDENTIFIER = 'phpqaci.shellCheck';

    private ContextFactory $factory;

    protected function setUp(): void
    {
        $this->factory = ContextFactory::create();
    }

    protected function tearDown(): void
    {
        $this->factory->project->remove();
    }

    /** `.git` is a file in a linked work tree, and the repository may start above the directory. */
    #[Test]
    public function theNearestDirectoryHoldingDotGitEnclosesThoseBelow(): void
    {
        $root = $this->factory->project->path;
        $this->factory->project->write('app/src/.gitkeep', '');
        $this->factory->project->write('.git', "gitdir: ../elsewhere\n");

        self::assertSame($root, new GitRepository()->enclosing($root . '/app/src'));
        self::assertSame($root, new GitRepository()->enclosing($root));
    }

    #[Test]
    public function outsideARepositoryThereIsNoRefusalToReport(): void
    {
        self::assertNull(new GitRepository()->enclosing($this->factory->project->path));
        self::assertNull($this->refusal());
        self::assertSame('', $this->factory->output->fetch());
    }

    #[Test]
    public function insideARepositoryAGitFailureIsAFailedLaneWithItsAnswer(): void
    {
        $this->factory->project->write('.git/HEAD', "ref: refs/heads/main\n");

        $result = $this->refusal();

        self::assertNotNull($result);
        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertSame('git could not list the project files', $result->summary);
        self::assertSame(
            'git cannot read the repository at ' . $this->factory->project->path . ", so nothing was checked:\n"
            . "fatal: refused\n"
            . "\n🪪  phpqaci.shellCheck  (vendor/bin/rule-doc phpqaci.shellCheck)\n",
            $this->factory->output->fetch(),
        );
    }

    private function refusal(): ?\LTS\PHPQA\Pipeline\Tool\Dto\ToolResultDto
    {
        return new GitRepository()->refusal($this->factory->context(), self::IDENTIFIER, 'nothing was checked', "fatal: refused\n", 'git could not list the project files');
    }
}
