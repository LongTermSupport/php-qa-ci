<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Arkitect;

use LTS\PHPQA\Arkitect\ActiveArkitectRules;
use LTS\PHPQA\Arkitect\ArkitectRuleDump;
use LTS\PHPQA\Tests\Support\FakeProcessRunner;
use LTS\PHPQA\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * How the child process's answer becomes the listing, with the child faked.
 *
 * @internal
 */
#[CoversClass(ActiveArkitectRules::class)]
#[CoversClass(\LTS\PHPQA\Arkitect\Dto\ActiveArkitectRuleDto::class)]
#[CoversClass(\LTS\PHPQA\Arkitect\Dto\ActiveArkitectRulesDto::class)]
#[UsesClass(ArkitectRuleDump::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\PhpArkitect\ArkitectEnvironment::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\ConfigPathResolver::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\IgnoredPaths::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\PhpInvoker::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto::class)]
#[UsesClass(\LTS\PHPQA\PHPStan\RuleDocResolver::class)]
#[UsesClass(\LTS\PHPQA\PHPStan\Dto\RuleDocEntryDto::class)]
#[UsesClass(\LTS\PHPQA\ComposerPlugin\ChildExit::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\EnvironmentReader::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\PlatformDetector::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\ProjectQaConfigReader::class)]
#[Small]
final class ActiveArkitectRulesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    private TempDir $project;

    private FakeProcessRunner $processes;

    protected function setUp(): void
    {
        $this->project   = TempDir::create('phpqa-arkrules');
        $this->processes = new FakeProcessRunner();
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    #[Test]
    public function anIdentifierResolvesThroughTheIndexAndARuleWithoutOneIsKept(): void
    {
        $this->processes->willSucceed($this->answer(
            'a reason [phpqaci.interfaceSuffix]',
            'another reason',
        ));

        $listed = $this->rules()->list($this->project->path);

        self::assertNull($listed->note);
        self::assertCount(2, $listed->rules);
        self::assertSame('phpqaci.interfaceSuffix', $listed->rules[0]->identifier);
        self::assertNotNull($listed->rules[0]->docPath);
        self::assertNull($listed->rules[1]->identifier);
        self::assertSame('another reason', $listed->rules[1]->summary);
    }

    #[Test]
    public function anEntryConfigWithNoRuleSaysSo(): void
    {
        $this->processes->willSucceed($this->answer());

        self::assertNotNull($this->rules()->list($this->project->path)->note);
    }

    #[Test]
    public function aChildThatFailsFailsTheListing(): void
    {
        $this->processes->willFail(255, 'Fatal error: no such class');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('no such class');

        $this->rules()->list($this->project->path);
    }

    #[Test]
    public function aChildThatExitsCleanlyWithoutAnAnswerFailsTheListing(): void
    {
        $this->processes->willSucceed('the config called exit');

        $this->expectException(RuntimeException::class);

        $this->rules()->list($this->project->path);
    }

    /** The child runs in the project root, so a relative one would resolve twice. */
    #[Test]
    public function aRelativeProjectRootReachesTheChildAsAbsolutePaths(): void
    {
        $this->processes->willSucceed($this->answer());
        $cwd = \Safe\getcwd();
        \Safe\chdir(\dirname($this->project->path));

        try {
            $this->rules()->list(basename($this->project->path));
        } finally {
            \Safe\chdir($cwd);
        }

        $root = \Safe\realpath($this->project->path);
        self::assertSame($root, $this->processes->lastSpec()->cwd);
        self::assertStringContainsString($root . '/vendor/autoload.php', $this->processes->lastSpec()->commandLine());
    }

    private function rules(): ActiveArkitectRules
    {
        return new ActiveArkitectRules(\Safe\realpath(self::ROOT), $this->processes);
    }

    private function answer(string ...$becauses): string
    {
        $rules = array_map(
            static fn (string $because): array => ['class' => 'R', 'because' => $because, 'that' => [], 'should' => []],
            array_values($becauses),
        );

        return ArkitectRuleDump::MARKER . \Safe\json_encode($rules);
    }
}
