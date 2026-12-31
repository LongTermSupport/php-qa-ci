<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Lane;

use LTS\PHPQA\Pipeline\Lane\AnalysedPathsTool;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto;
use LTS\PHPQA\Pipeline\Tool\ToolOutcomeEnum;
use LTS\PHPQA\Tests\Support\ContextFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The analysedPaths lane, driven over a throwaway project: PHP the checked
 * paths do not reach fails the run until the project either analyses it or
 * declares, with a reason, that it is not analysed.
 *
 * The motivating case is a consumer's `config/services.php` carrying
 * `$_ENV['X'] ?? ''`: an enabled PHPStan rule forbids exactly that, and never
 * saw it, because only src/ and tests/ are analysed.
 *
 * @internal
 */
#[CoversClass(AnalysedPathsTool::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\GitProjectFiles::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\AnalysedPaths\AnalysedPathsAudit::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\AnalysedPaths\Dto\AnalysedPathsVerdictDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\ConfigPathResolver::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\DeadCodeOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\InfectionOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\PhpUnitOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\ProjectPathsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\QaConfigDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\TypeCoverageOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\EnvironmentReader::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\QaConfigBuilder::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\CoverageDriverEnum::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\LogArchiver::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\PhpInvoker::class)]
#[UsesClass(ProcessResultDto::class)]
#[UsesClass(\LTS\PHPQA\Filesystem\UnresolvablePath::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\IgnoredPaths::class)]
#[UsesClass(ProcessSpecDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Tool\Dto\ToolResultDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Tool\ToolContext::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\Git\GitRepository::class)]
#[UsesClass(\LTS\PHPQA\Changelog\ReleaseVersionPolicy::class)]
#[Small]
final class AnalysedPathsToolTest extends TestCase
{
    private const string SRC_FILE = 'src/Service.php';

    private const string TEST_FILE = 'tests/ServiceTest.php';

    private const string SERVICES = 'config/services.php';

    private const string CONFIG = 'config';

    private const string CONFIG_DIR = 'config/';

    private const string REASON = 'Symfony container configuration, linted by lint:container';

    private const string PHP = "<?php\n\ndeclare(strict_types=1);\n";

    private const string ROOT_SCRIPT = 'rector.php';

    private const string GIT = 'git';

    private const string NO_TARGET = 'missing-target';

    private const string DANGLING = 'src/Gone.php';

    private const string IN_VENDOR = '/vendor/Gone.php';

    private const string AT_TOP = '/Gone.php';

    private const string ASSETS = 'tests/assets';

    private const string SUBMODULE = 'modules/pay';

    private const string IGNORES = '--exclude-standard';

    private const string REFUSAL = "fatal: detected dubious ownership in repository\n";

    private const string IDENTIFIER_FOOTER = "\n🪪  phpqaci.analysedPaths  (vendor/bin/rule-doc phpqaci.analysedPaths)\n";

    private ContextFactory $factory;

    protected function setUp(): void
    {
        $this->factory = ContextFactory::create();
        foreach ([self::SRC_FILE, self::TEST_FILE, self::SERVICES, 'vendor/acme/lib/A.php', self::ROOT_SCRIPT] as $file) {
            $this->factory->project->write($file, self::PHP);
        }

        $this->factory->project->write('README.md', "# fixture\n");
        $this->factory->project->write('bin/console', "#!/usr/bin/env php\n<?php\n");
    }

    protected function tearDown(): void
    {
        $this->factory->project->remove();
    }

    #[Test]
    public function aProjectWhosePhpIsAllAnalysedPasses(): void
    {
        $this->tracked(self::SRC_FILE, self::TEST_FILE, 'README.md', 'bin/console');

        $result = new AnalysedPathsTool()->run($this->factory->context());

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertSame(
            "2 PHP file(s), every one under an analysed path (tests/, src/) or declared unanalysed\n",
            $this->factory->output->fetch(),
            'with nothing declared, a pass prints no declaration heading',
        );
    }

    /** A tracked link with no target is checked by no lane, so it is a finding by name. */
    #[Test]
    public function aTrackedDanglingSymlinkFailsByName(): void
    {
        $this->factory->project->write(self::SRC_FILE, self::PHP);
        \Safe\symlink(self::NO_TARGET, $this->factory->project->path . '/' . self::DANGLING);
        $this->tracked(self::SRC_FILE, self::DANGLING);

        $result = new AnalysedPathsTool()->run($this->factory->context());

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertStringContainsString('src/Gone.php is a tracked symlink whose target does not exist', $this->factory->output->fetch());
    }

    /** The link itself can be named as ignored: it is there, though its target is not. */
    #[Test]
    public function anIgnoredPathNamingADanglingSymlinkIsNeitherStaleNorAFinding(): void
    {
        $this->factory->project->write(self::SRC_FILE, self::PHP);
        \Safe\symlink(self::NO_TARGET, $this->factory->project->path . '/' . self::DANGLING);
        $this->tracked(self::SRC_FILE, self::DANGLING);
        $config = $this->factory->builder()->withIgnoredPaths(self::DANGLING)->build();

        $result = new AnalysedPathsTool()->run($this->factory->context($config));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
    }

    #[Test]
    public function aDanglingSymlinkInASubmodulesVendorDoesNotFailButOneElsewhereInItDoes(): void
    {
        $this->factory->project->write(self::SRC_FILE, self::PHP);
        $this->factory->project->write(self::SUBMODULE . '/.git', 'gitdir: ../../.git/modules/pay');
        $this->factory->project->mkdir(self::SUBMODULE . '/vendor');
        \Safe\symlink(self::NO_TARGET, $this->factory->project->path . '/' . self::SUBMODULE . self::IN_VENDOR);
        \Safe\symlink(self::NO_TARGET, $this->factory->project->path . '/' . self::SUBMODULE . self::AT_TOP);
        $this->tracked(self::SRC_FILE, self::SUBMODULE . self::IN_VENDOR, self::SUBMODULE . self::AT_TOP);

        $result  = new AnalysedPathsTool()->run($this->factory->context());
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertStringContainsString(self::SUBMODULE . '/Gone.php is a tracked symlink', $printed);
        self::assertStringNotContainsString(self::SUBMODULE . self::IN_VENDOR, $printed);
    }

    #[Test]
    public function aDanglingSymlinkUnderVendorOrAnIgnoredPathDoesNotFail(): void
    {
        $this->factory->project->write(self::SRC_FILE, self::PHP);
        $this->factory->project->mkdir('vendor');
        $this->factory->project->mkdir(self::ASSETS);
        \Safe\symlink(self::NO_TARGET, $this->factory->project->path . self::IN_VENDOR);
        \Safe\symlink(self::NO_TARGET, $this->factory->project->path . '/tests/assets/Gone.php');
        $this->tracked(self::SRC_FILE, 'vendor/Gone.php', 'tests/assets/Gone.php');
        $config = $this->factory->builder()->withIgnoredPaths(self::ASSETS)->build();

        $result = new AnalysedPathsTool()->run($this->factory->context($config));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
    }

    /**
     * A source dir at the project root analyses the whole project, and a
     * checked path outside the project accounts for none of its files, even
     * one whose name starts with the project's own.
     */
    #[Test]
    public function aCheckedPathAtTheRootIsTheWholeProjectAndOneOutsideItIsDropped(): void
    {
        $this->tracked(self::SRC_FILE, self::SERVICES, self::ROOT_SCRIPT);
        $root   = $this->factory->project->path;
        $paths  = $this->factory->paths();
        $config = $this->factory->builder(paths: new \LTS\PHPQA\Pipeline\Config\Dto\ProjectPathsDto(
            projectRoot: $root,
            libraryRoot: $paths->libraryRoot,
            binDir: $paths->binDir,
            srcDir: $root,
            testsDir: $root . '-tests',
            projectConfigDir: $paths->projectConfigDir,
            varDir: $paths->varDir,
            cacheDir: $paths->cacheDir,
            pharDir: $paths->pharDir,
            configDefaultsDir: $paths->configDefaultsDir,
        ))->build();

        $result = new AnalysedPathsTool()->run($this->factory->context($config));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertSame(
            "3 PHP file(s), every one under an analysed path (the whole project) or declared unanalysed\n",
            $this->factory->output->fetch(),
        );
    }

    #[Test]
    public function phpInADirectoryNothingAnalysesFailsTheLaneNamingTheDirectoryAndBothRemedies(): void
    {
        $this->tracked(self::SRC_FILE, self::TEST_FILE, self::SERVICES);

        $result = new AnalysedPathsTool()->run($this->factory->context());

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertSame('PHP that is neither analysed nor declared unanalysed, a declaration that does not hold, or a tracked symlink with no target', $result->summary);
        self::assertSame(
            <<<'TEXT'
                PHP that no analysed path reaches and no declaration accounts for:
                  config/ (1 PHP file(s))
                      analyse it:   ->withCheckedPaths('config')
                      or declare:   ->withUnanalysedPath('config', '<why this PHP is not analysed>')

                PHPStan, Rector, PHP-CS-Fixer and the lint lanes read only the checked paths (tests/, src/), so no rule
                has seen these files. Classify each in qaConfig/qa.php: analyse it, which is right for
                code you maintain, or declare it unanalysed with the reason, which every run prints.

                TEXT . self::IDENTIFIER_FOOTER,
            $this->factory->output->fetch(),
        );
    }

    #[Test]
    public function aRootLevelFileIsNamedByItself(): void
    {
        $this->tracked(self::SRC_FILE, self::ROOT_SCRIPT);

        $result = new AnalysedPathsTool()->run($this->factory->context());

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertStringContainsString("withUnanalysedPath('rector.php', '", $this->factory->output->fetch());
    }

    #[Test]
    public function aDirectoryDeclaredUnanalysedPassesAndTheRunPrintsTheReason(): void
    {
        $this->tracked(self::SRC_FILE, self::SERVICES, self::ROOT_SCRIPT);
        $config = $this->factory->builder()
            ->withUnanalysedPath(self::CONFIG, self::REASON)
            ->withUnanalysedPath(self::ROOT_SCRIPT, 'Rector configuration, read by Rector itself')
            ->build()
        ;

        $result = new AnalysedPathsTool()->run($this->factory->context($config));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertSame(
            "3 PHP file(s), every one under an analysed path (tests/, src/) or declared unanalysed\n"
            . "Declared unanalysed in qaConfig/qa.php:\n"
            . '  ' . self::CONFIG_DIR . ' (1 PHP file(s)): ' . self::REASON . "\n"
            . "  rector.php (1 PHP file(s)): Rector configuration, read by Rector itself\n",
            $this->factory->output->fetch(),
            'a declared directory is shown with its trailing slash, a declared file without one',
        );
    }

    /**
     * PHP stores an array key that is an all-digit string as an int, so a
     * declaration of a directory named `2024` must still reach the lane, and
     * its report, as the path the project wrote.
     */
    #[Test]
    public function aDirectoryNamedInDigitsDeclaredUnanalysedPassesAndTheRunPrintsTheReason(): void
    {
        $this->tracked(self::SRC_FILE, '2024/Report.php');
        $this->factory->project->write('2024/Report.php', self::PHP);
        $config = $this->factory->builder()->withUnanalysedPath('2024', self::REASON)->build();

        $result = new AnalysedPathsTool()->run($this->factory->context($config));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertSame(
            "2 PHP file(s), every one under an analysed path (tests/, src/) or declared unanalysed\n"
            . "Declared unanalysed in qaConfig/qa.php:\n"
            . '  2024/ (1 PHP file(s)): ' . self::REASON . "\n",
            $this->factory->output->fetch(),
        );
    }

    #[Test]
    public function aDirectoryTheProjectAddsToTheCheckedPathsPasses(): void
    {
        $this->tracked(self::SRC_FILE, self::SERVICES);
        $config = $this->factory->builder()->withCheckedPaths(self::CONFIG)->build();

        $result = new AnalysedPathsTool()->run($this->factory->context($config));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
    }

    #[Test]
    public function anIgnoredPathIsAlreadyADeclarationAndPasses(): void
    {
        $this->tracked(self::SRC_FILE, self::SERVICES);
        $config = $this->factory->builder()->withIgnoredPaths(self::CONFIG)->build();

        $result = new AnalysedPathsTool()->run($this->factory->context($config));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
    }

    #[Test]
    public function trackedVendorCodeIsUnanalysedByDefault(): void
    {
        $this->tracked(self::SRC_FILE, 'vendor/acme/lib/A.php');

        $result = new AnalysedPathsTool()->run($this->factory->context());

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
    }

    #[Test]
    public function aDeclarationThatMatchesNoPhpFileFailsAsStale(): void
    {
        $this->tracked(self::SRC_FILE);
        $config = $this->factory->builder()->withUnanalysedPath('migrations', self::REASON)->build();

        $result  = new AnalysedPathsTool()->run($this->factory->context($config));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertSame(
            "withUnanalysedPath('migrations', ...) names a path with no PHP file: remove the declaration, or it would excuse PHP added there later unexamined.\n"
            . self::IDENTIFIER_FOOTER,
            $printed,
            'with nothing unclassified, the unclassified report and its explanation are not printed',
        );
    }

    #[Test]
    public function anIgnoredPathThatMatchesNothingFailsAsStale(): void
    {
        $this->tracked(self::SRC_FILE);
        $this->factory->project->write('tests/assets/fixture.twig', '');
        $this->factory->processes->willFail(1);

        $config = $this->factory->builder()->withIgnoredPaths('src/Removed', self::ASSETS)->build();

        $result  = new AnalysedPathsTool()->run($this->factory->context($config));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertStringContainsString("withIgnoredPaths('src/Removed') names a path where nothing exists", $printed);
        self::assertStringNotContainsString("withIgnoredPaths('" . self::ASSETS . "')", $printed);
        self::assertStringContainsString(AnalysedPathsTool::IDENTIFIER, $printed);
        self::assertCount(3, $this->factory->processes->specs, 'two listings, then only the missing path is put to git');
    }

    #[Test]
    public function aMissingIgnoredPathThatGitIgnoresIsNotStale(): void
    {
        $this->tracked(self::SRC_FILE);
        $this->factory->processes->willSucceed();
        $config = $this->factory->builder()->withIgnoredPaths('./config/generated.php')->build();

        $result = new AnalysedPathsTool()->run($this->factory->context($config));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        $probe = $this->factory->processes->lastSpec();
        self::assertSame($this->checkIgnore('config/generated.php'), $probe->command);
        self::assertSame($this->factory->project->path, $probe->cwd);
        self::assertFalse($probe->streamOutput);
    }

    #[Test]
    public function aLeadingSlashIsDroppedBeforeGitIsAsked(): void
    {
        $this->tracked(self::SRC_FILE);
        $this->factory->processes->willSucceed();
        $config = $this->factory->builder()->withIgnoredPaths('/build/')->build();

        new AnalysedPathsTool()->run($this->factory->context($config));

        self::assertSame($this->checkIgnore('build/'), $this->factory->processes->lastSpec()->command);
    }

    #[Test]
    public function anIgnoredPathHoldingNoPhpIsNotStale(): void
    {
        $this->tracked(self::SRC_FILE);
        $this->factory->project->write('tests/assets/fixture.twig', '');
        $config = $this->factory->builder()->withIgnoredPaths('./tests/assets/')->build();

        self::assertSame(ToolOutcomeEnum::Passed, new AnalysedPathsTool()->run($this->factory->context($config))->outcome);
    }

    #[Test]
    public function anIgnoredFileThatExistsIsNotStale(): void
    {
        $this->tracked(self::SRC_FILE, self::ROOT_SCRIPT);
        $this->factory->project->write(self::ROOT_SCRIPT, "<?php\n");
        $config = $this->factory->builder()->withIgnoredPaths(self::ROOT_SCRIPT)->build();

        self::assertSame(ToolOutcomeEnum::Passed, new AnalysedPathsTool()->run($this->factory->context($config))->outcome);
    }

    #[Test]
    public function aDeclarationInsideAnAnalysedPathFailsAsContradicted(): void
    {
        $this->tracked(self::SRC_FILE);
        $config = $this->factory->builder()->withUnanalysedPath('src', self::REASON)->build();

        $result  = new AnalysedPathsTool()->run($this->factory->context($config));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertStringContainsString('is analysed', $printed);
    }

    /** git lists what the index holds, so a file deleted from the working tree must not demand a declaration. */
    #[Test]
    public function aTrackedFileNoLongerOnDiskIsNotCounted(): void
    {
        $this->tracked(self::SRC_FILE, 'legacy/Gone.php');

        $result = new AnalysedPathsTool()->run($this->factory->context());

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
    }

    #[Test]
    public function theFileListingIsOneQuietGitCallCoveringUntrackedButNotIgnoredFiles(): void
    {
        $this->tracked(self::SRC_FILE);

        new AnalysedPathsTool()->run($this->factory->context());

        $probe = $this->factory->processes->specs[0];
        self::assertSame([self::GIT, 'ls-files', '-z', '--cached', '--others', self::IGNORES], $probe->command);
        self::assertSame($this->factory->project->path, $probe->cwd);
        self::assertFalse($probe->streamOutput);
    }

    #[Test]
    public function aProjectThatIsNotAGitWorkTreeSkipsWithAReason(): void
    {
        $this->factory->processes->willFail(128, "fatal: not a git repository\n");

        $result = new AnalysedPathsTool()->run($this->factory->context());

        self::assertSame(ToolOutcomeEnum::Skipped, $result->outcome);
        self::assertStringContainsString('not a git work tree', $result->summary);
    }

    /** A repository git will not read is no reason to say nothing was wrong. */
    #[Test]
    public function aRepositoryGitRefusesToReadFailsWithItsAnswer(): void
    {
        $this->factory->project->write('.git/HEAD', "ref: refs/heads/main\n");
        $this->factory->processes->willFail(128, self::REFUSAL);
        $this->factory->processes->willFail(128, self::REFUSAL);

        $result = new AnalysedPathsTool()->run($this->factory->context());

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertSame('git could not list the project files', $result->summary);
        self::assertSame(
            'git cannot list the files of ' . $this->factory->project->path . ", so no PHP in it is accounted for:\n"
            . self::REFUSAL
            . self::IDENTIFIER_FOOTER,
            $this->factory->output->fetch(),
        );
        $asked = $this->factory->processes->lastSpec();
        self::assertSame([self::GIT, 'ls-files', '-z', '--cached', '--others', self::IGNORES], $asked->command);
        self::assertSame($this->factory->project->path, $asked->cwd);
        self::assertFalse($asked->streamOutput);
    }

    /** The repository may start above the project, and `.git` there is a file in a linked work tree. */
    #[Test]
    public function aRefusedRepositoryAboveTheProjectFailsToo(): void
    {
        $root = $this->factory->project->path;
        $this->factory->project->write('app/.gitkeep', '');
        $this->factory->project->write('.git', "gitdir: ../elsewhere\n");
        $this->factory->processes->willFail(128);
        $this->factory->processes->willFail(128);

        $paths  = $this->factory->paths();
        $config = $this->factory->builder(paths: new \LTS\PHPQA\Pipeline\Config\Dto\ProjectPathsDto(
            projectRoot: $root . '/app',
            libraryRoot: $paths->libraryRoot,
            binDir: $paths->binDir,
            srcDir: $paths->srcDir,
            testsDir: $paths->testsDir,
            projectConfigDir: $paths->projectConfigDir,
            varDir: $paths->varDir,
            cacheDir: $paths->cacheDir,
            pharDir: $paths->pharDir,
            configDefaultsDir: $paths->configDefaultsDir,
        ))->build();

        self::assertSame(ToolOutcomeEnum::Failed, new AnalysedPathsTool()->run($this->factory->context($config))->outcome);
    }

    /** git lists a submodule as one entry, so git is asked again inside it. */
    #[Test]
    public function phpInASubmoduleIsAccountedFor(): void
    {
        $this->submodule(self::SUBMODULE);
        $this->tracked(self::SRC_FILE, '.gitmodules', self::SUBMODULE);
        $this->tracked('src/Pay.php', 'vendor/autoload.php', 'ignored/Never.php');

        $result  = new AnalysedPathsTool()->run($this->factory->context());
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertStringContainsString('modules/pay/src/ (1 PHP file(s))', $printed);
        self::assertStringNotContainsString('modules/pay/vendor', $printed);
        $asked = $this->factory->processes->lastSpec();
        self::assertSame($this->factory->project->path . '/modules/pay', $asked->cwd);
        self::assertContains(self::IGNORES, $asked->command);
    }

    #[Test]
    public function aSubmoduleGitWillNotListFailsNamingIt(): void
    {
        $this->submodule(self::SUBMODULE);
        $this->tracked(self::SRC_FILE);
        $this->factory->processes->willFail(128, self::REFUSAL);
        $this->factory->processes->willFail(128, self::REFUSAL);

        $result = new AnalysedPathsTool()->run($this->factory->context());

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertStringContainsString('/modules/pay, so no PHP in it', $this->factory->output->fetch());
    }

    /** `-p` replaces the checked paths for one run, so everything else would read as unanalysed. */
    #[Test]
    public function aRunNarrowedToOnePathSkipsWithoutListingFiles(): void
    {
        $config = $this->factory->builder(specifiedPath: 'src')->build();

        $result = new AnalysedPathsTool()->run($this->factory->context($config));

        self::assertSame(ToolOutcomeEnum::Skipped, $result->outcome);
        self::assertSame([], $this->factory->processes->specs);
    }

    #[Test]
    public function nameAndIdentifierAreStable(): void
    {
        $tool = new AnalysedPathsTool();

        self::assertSame('analysedPaths', $tool->name());
        self::assertSame('phpqaci.analysedPaths', $tool->identifier());
        self::assertSame(AnalysedPathsTool::IDENTIFIER, $tool->identifier());
    }

    /** @return list<string> the argv that asks git whether it ignores the path */
    private function checkIgnore(string $path): array
    {
        return [self::GIT, ...['check-ignore', '--quiet', '--no-index', '--', $path]];
    }

    /** A checked-out submodule beside one .gitmodules names that is not. */
    private function submodule(string $path): void
    {
        $this->factory->project->write('.git/HEAD', "ref: refs/heads/main\n");
        $this->factory->project->write('.gitmodules', "[submodule \"gone\"]\n\tpath = modules/gone\n[submodule \"pay\"]\n\tpath = " . $path . "\n\turl = ../pay\n");
        $this->factory->project->write($path . '/.git', "gitdir: ../../.git/modules/pay\n");
        foreach (['src/Pay.php', 'vendor/autoload.php'] as $file) {
            $this->factory->project->write($path . '/' . $file, self::PHP);
        }
    }

    private function tracked(string ...$files): void
    {
        // Listed twice: once for the project's files, once for the tracked symlinks among them.
        $listing = implode("\0", $files) . "\0";
        $this->factory->processes->willSucceed($listing)->willSucceed($listing);
    }
}
