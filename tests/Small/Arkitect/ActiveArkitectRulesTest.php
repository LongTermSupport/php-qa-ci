<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Arkitect;

use Closure;
use LTS\PHPQA\Arkitect\ActiveArkitectRules;
use LTS\PHPQA\Arkitect\ArkitectRuleDump;
use LTS\PHPQA\Arkitect\Dto\ActiveArkitectRulesDto;
use LTS\PHPQA\PHPStan\RuleDocResolver;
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
#[CoversClass(ActiveArkitectRulesDto::class)]
#[UsesClass(ArkitectRuleDump::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\PhpArkitect\ArkitectEnvironment::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\ConfigPathResolver::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\IgnoredPaths::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\PhpInvoker::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto::class)]
#[UsesClass(RuleDocResolver::class)]
#[UsesClass(\LTS\PHPQA\PHPStan\Dto\RuleDocEntryDto::class)]
#[UsesClass(\LTS\PHPQA\ComposerPlugin\ChildExit::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\EnvironmentReader::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\PlatformDetector::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\ProjectQaConfigReader::class)]
#[UsesClass(\LTS\PHPQA\Changelog\ReleaseVersionPolicy::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\ComposerBinDirReader::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\CoverageDriverEnum::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\DeadCodeOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\InfectionOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\PhpUnitOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\ProjectPathsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\QaConfigDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\TypeCoverageOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\ProjectConfigLoader::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\QaConfigBuilder::class)]
#[Small]
final class ActiveArkitectRulesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    private const string DISABLED = 'disabled (qa.php withArkitect(false) or useArkitect=0): the phpArkitect lane runs no rule';

    private const string PLAIN_REASON = 'another reason';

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
            self::PLAIN_REASON,
        ));

        $listed = $this->rules()->list($this->project->path);

        self::assertNull($listed->note);
        self::assertCount(2, $listed->rules);
        self::assertSame('phpqaci.interfaceSuffix', $listed->rules[0]->identifier);
        self::assertNotNull($listed->rules[0]->docPath);
        self::assertNull($listed->rules[1]->identifier);
        self::assertSame(self::PLAIN_REASON, $listed->rules[1]->summary);
    }

    #[Test]
    public function anEntryConfigWithNoRuleSaysSo(): void
    {
        $this->processes->willSucceed($this->answer());

        self::assertSame('the entry config registers no rule', $this->rules()->list($this->project->path)->note);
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

    #[Test]
    public function theChildIsTheDumpScriptGivenThePharTheEntryConfigAndTheProjectAutoloader(): void
    {
        $this->project->write('composer.json', '{}');
        $this->project->write('qaConfig/qa.php', $this->qaPhp("->withArkitectExcludedPaths('Legacy')->withIgnoredPaths('src/Old')"));
        $entry = $this->project->write('qaConfig/phparkitect.php', "<?php\n");
        $this->processes->willSucceed($this->answer());

        $this->withEnv(
            ['PHP_QA_CI_PHP_EXECUTABLE' => '/opt/php', 'phpqaMemoryLimit' => '1G'],
            fn (): ActiveArkitectRulesDto => $this->rules()->list($this->project->path . '/'),
        );

        $spec = $this->processes->lastSpec();
        $root = \Safe\realpath($this->project->path);
        $qaCi = \Safe\realpath(self::ROOT);
        self::assertSame('/opt/php', $spec->command[0]);
        self::assertContains('memory_limit=1G', $spec->command);
        self::assertSame(
            [$qaCi . '/bin/arkitect-rules-dump', '--', $qaCi . '/vendor-phar/phparkitect.phar', $entry, $root . '/vendor/autoload.php'],
            \array_slice($spec->command, -5),
        );
        self::assertSame($root, $spec->cwd);
        self::assertFalse($spec->streamOutput);
        self::assertSame($root . '/src', $spec->env['PHPQACI_ARKITECT_SRC_DIR']);
        self::assertSame('Legacy', $spec->env['PHPQACI_ARKITECT_EXCLUDE_PATHS']);
        self::assertStringContainsString($root . '/src/Old', $spec->env['PHPQACI_ARKITECT_IGNORED_PATHS']);
    }

    #[Test]
    public function withoutOverridesTheChildRunsPhpWithTheDefaultMemoryLimit(): void
    {
        $this->processes->willSucceed($this->answer());

        $this->withEnv(
            ['PHP_QA_CI_PHP_EXECUTABLE' => '', 'phpqaMemoryLimit' => ''],
            fn (): ActiveArkitectRulesDto => $this->rules()->list($this->project->path),
        );

        self::assertSame('php', $this->processes->lastSpec()->command[0]);
        self::assertContains('memory_limit=4G', $this->processes->lastSpec()->command);
    }

    #[Test]
    public function aLaneDisabledInQaPhpListsNothingAndSaysWhyWithoutRunningAnything(): void
    {
        $this->project->write('composer.json', '{}');
        $this->project->write('qaConfig/qa.php', $this->qaPhp('->withArkitect(false)'));

        $listed = $this->rules()->list($this->project->path);

        self::assertSame(self::DISABLED, $listed->note);
        self::assertNull($listed->configPath);
        self::assertSame([], $listed->rules);
        self::assertSame([], $this->processes->specs);
    }

    #[Test]
    public function aLaneDisabledInTheEnvironmentListsNothing(): void
    {
        $listed = $this->withEnv(['useArkitect' => '0'], fn (): ActiveArkitectRulesDto => $this->rules()->list($this->project->path));

        self::assertSame(self::DISABLED, $listed->note);
        self::assertSame([], $this->processes->specs);
    }

    #[Test]
    public function aMissingEntryConfigFailsTheListing(): void
    {
        $library = $this->project->mkdir('library');

        $this->expectExceptionObject(new RuntimeException(
            'No PHPArkitect entry config resolved at ' . $library . '/configDefaults/generic/phparkitect.php.',
        ));

        new ActiveArkitectRules($library, $this->processes)->list($this->project->path);
    }

    #[Test]
    public function theFailureNamesTheConfigTheExitAndWhatTheChildPrinted(): void
    {
        $this->processes->willFail(255, "boom\n\n");

        try {
            $this->rules()->list($this->project->path);
            self::fail('the listing did not fail');
        } catch (RuntimeException $runtimeException) {
            self::assertStringStartsWith(
                'Could not load the PHPArkitect config ' . \Safe\realpath(self::ROOT) . '/configDefaults/generic/phparkitect.php (exit 255',
                $runtimeException->getMessage(),
            );
            self::assertStringEndsWith("), so its rules cannot be listed:\nboom", $runtimeException->getMessage());
        }
    }

    #[Test]
    public function aSummaryIsTheIndexsForAnIndexedIdentifierAndTheClauseOtherwise(): void
    {
        $bundled = 'a reason [phpqaci.interfaceSuffix]';
        $this->processes->willSucceed($this->answer($bundled, 'another reason [app.ownRule]  '));

        $listed = $this->rules()->list($this->project->path);

        $indexed = new RuleDocResolver(\Safe\realpath(self::ROOT))->resolve('phpqaci.interfaceSuffix');
        self::assertSame($indexed->summary, $listed->rules[0]->summary);
        self::assertSame($indexed->docPath, $listed->rules[0]->docPath);
        self::assertSame($bundled, $listed->rules[0]->because);
        self::assertSame('app.ownRule', $listed->rules[1]->identifier);
        self::assertSame(self::PLAIN_REASON, $listed->rules[1]->summary);
        self::assertNull($listed->rules[1]->docPath);
    }

    #[Test]
    public function aRuleWithNoClauseIsSummarisedByItsClass(): void
    {
        $this->processes->willSucceed(ArkitectRuleDump::MARKER . \Safe\json_encode(
            [['class' => 'App\Rule', 'because' => null, 'that' => ['IsEnum'], 'should' => ['IsFinal']]],
        ));

        $rule = $this->rules()->list($this->project->path)->rules[0];

        self::assertSame('App\Rule', $rule->summary);
        self::assertSame(['IsEnum'], $rule->that);
        self::assertSame(['IsFinal'], $rule->should);
    }

    private function qaPhp(string $calls): string
    {
        return "<?php\n\nuse LTS\\PHPQA\\Pipeline\\Config\\QaConfigBuilder;\n\n"
            . "return static fn (QaConfigBuilder \$qa): QaConfigBuilder => \$qa{$calls};\n";
    }

    /**
     * @template T
     *
     * @param array<string, string> $variables
     * @param Closure(): T          $run
     *
     * @return T
     */
    private function withEnv(array $variables, Closure $run): mixed
    {
        $before = getenv();
        foreach ($variables as $name => $value) {
            \Safe\putenv($name . '=' . $value);
        }

        try {
            return $run();
        } finally {
            foreach (array_keys($variables) as $name) {
                \Safe\putenv(isset($before[$name]) ? $name . '=' . $before[$name] : $name);
            }
        }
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
