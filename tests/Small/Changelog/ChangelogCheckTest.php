<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Changelog;

use LTS\PHPQA\Changelog\ChangelogCheck;
use LTS\PHPQA\Changelog\ChangelogGit;
use LTS\PHPQA\Changelog\ChangelogHeadingEnum;
use LTS\PHPQA\Changelog\ChangelogParser;
use LTS\PHPQA\Changelog\ChangelogRangeResolver;
use LTS\PHPQA\Changelog\ChangelogTrailers;
use LTS\PHPQA\Changelog\ComposerRequirementChanges;
use LTS\PHPQA\Changelog\DefaultRuleChanges;
use LTS\PHPQA\Changelog\Dto\ChangelogCheckResultDto;
use LTS\PHPQA\Changelog\Dto\ChangelogDocumentDto;
use LTS\PHPQA\Changelog\Dto\ChangelogHeadingBlockDto;
use LTS\PHPQA\Changelog\Dto\ChangelogRangeDto;
use LTS\PHPQA\Changelog\Dto\ChangelogTrailerVerdictDto;
use LTS\PHPQA\Changelog\Dto\ReleasedSectionDto;
use LTS\PHPQA\Changelog\Exception\ChangelogHistoryException;
use LTS\PHPQA\Changelog\Exception\ChangelogReleaseException;
use LTS\PHPQA\Changelog\Exception\InvalidChangelogException;
use LTS\PHPQA\Changelog\ReleasedSections;
use LTS\PHPQA\Changelog\ReleaseLine;
use LTS\PHPQA\Changelog\ReleaseVersionPolicy;
use LTS\PHPQA\Changelog\WatchedPaths;
use LTS\PHPQA\Pipeline\Config\EnvironmentReader;
use LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\GitBranches;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto;
use LTS\PHPQA\Tests\Support\FakeProcessRunner;
use LTS\PHPQA\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ChangelogCheck::class)]
#[CoversClass(ChangelogCheckResultDto::class)]
#[UsesClass(ChangelogGit::class)]
#[UsesClass(ChangelogHeadingEnum::class)]
#[UsesClass(ChangelogParser::class)]
#[UsesClass(ChangelogRangeResolver::class)]
#[UsesClass(ChangelogTrailers::class)]
#[UsesClass(ComposerRequirementChanges::class)]
#[UsesClass(DefaultRuleChanges::class)]
#[UsesClass(ChangelogDocumentDto::class)]
#[UsesClass(ChangelogHeadingBlockDto::class)]
#[UsesClass(ChangelogRangeDto::class)]
#[UsesClass(ChangelogTrailerVerdictDto::class)]
#[UsesClass(ChangelogHistoryException::class)]
#[UsesClass(ChangelogReleaseException::class)]
#[UsesClass(InvalidChangelogException::class)]
#[UsesClass(ReleaseLine::class)]
#[UsesClass(ReleaseVersionPolicy::class)]
#[UsesClass(ReleasedSections::class)]
#[UsesClass(ReleasedSectionDto::class)]
#[UsesClass(WatchedPaths::class)]
#[UsesClass(EnvironmentReader::class)]
#[UsesClass(GitBranches::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\Dto\DefaultBranchDto::class)]
#[UsesClass(ProcessResultDto::class)]
#[UsesClass(ProcessSpecDto::class)]
#[Small]
final class ChangelogCheckTest extends TestCase
{
    private const string WITH_ENTRY = "# Changelog\n\n## Unreleased\n\n### Fixed\n\n- Old fix.\n\n- New fix.\n";

    private const string BASE_CHANGELOG = "# Changelog\n\n## Unreleased\n\n### Fixed\n\n- Old fix.\n";

    private const string COMPOSER = '{"require": {"php": "^8.5"}}';

    private const string FEATURE_BRANCH = "feature/x\n";

    private const string ORIGIN_HEAD = "ref: refs/heads/php8.5\tHEAD\n";

    private const string DEFAULT_BRANCH = "php8.5\n";

    private const string RESOLVED = "abc\n";

    private const string BASE = "base1\n";

    private const string RECORDED_ONE = '1 watched file changed; recorded by 1 new "## Unreleased" entry.';

    private const string CHANGED_SOURCE = "src/A.php\0";

    private const string CHANGED_TEST = "tests/ATest.php\0";

    private const string COMPOSER_WITH_PCNTL = '{"require": {"php": "^8.5", "ext-pcntl": "*"}}';

    private const string CHANGED_COMPOSER = "composer.json\0";

    private const string COMPOSER_JSON = 'composer.json';

    private const string NOT_SHALLOW = "false\n";

    private const string EMPTY_BASE_CHANGELOG = "## Unreleased\n";

    private const string MISPLACED_MESSAGE = "0123456789abcdef\0Tidy the tests\n\nChangelog: none — tests only, misplaced\n\nCo-Authored-By: X <x@example.invalid>\n\0\0";

    private TempDir $project;

    private FakeProcessRunner $processes;

    protected function setUp(): void
    {
        $this->project   = TempDir::create('phpqa-changelog-check');
        $this->processes = new FakeProcessRunner();
        $this->project->write(self::COMPOSER_JSON, self::COMPOSER);
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    #[Test]
    public function aMissingChangelogFailsWithoutTouchingGit(): void
    {
        $result = $this->check();

        self::assertFalse($result->passed());
        self::assertSame(['no CHANGELOG.md in the project root'], $result->problems);
        self::assertSame([], $this->processes->specs);
    }

    #[Test]
    public function anInvalidChangelogReportsEveryProblemWithoutTouchingGit(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, "## Unreleased\n\n### Fixed\n\n### Fixed\n");

        $result = $this->check();

        self::assertSame(['line 3: "### Fixed" has no entries', 'line 5: "### Fixed" repeats the heading at line 3'], $result->problems);
        self::assertSame(['CHANGELOG.md "## Unreleased" is invalid.'], $result->report);
        self::assertSame([], $this->processes->specs);
    }

    #[Test]
    public function aShallowCloneFailsWithTheFetchRemedy(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, self::WITH_ENTRY);
        $this->processes->willSucceed("true\n");

        $result = $this->check();

        self::assertCount(1, $result->problems);
        self::assertStringContainsString('this is a shallow clone', $result->problems[0]);
        self::assertStringContainsString('`fetch-depth: 0` on actions/checkout', $result->problems[0]);
    }

    #[Test]
    public function aWatchedChangeWithANewEntryPasses(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, self::WITH_ENTRY);
        $this->featureBranch("src/A.php\0CHANGELOG.md\0");
        $this->processes->willSucceed()->willSucceed(self::BASE_CHANGELOG);
        $this->composerUnchangedAndNoMessages();

        $result = $this->check();

        self::assertSame([], $result->problems, implode("\n", $result->problems));
        self::assertTrue($result->passed());
        self::assertSame([
            'CHANGELOG.md "## Unreleased" is valid: 2 entries, the next release bumps the patch.',
            'Range: since the merge base with origin/php8.5 (base1).',
            'Default branch: php8.5 (answered by origin).',
            self::RECORDED_ONE,
        ], \array_slice($result->report, 0, 4));
        self::assertStringStartsWith('Release range not judged here: no X.Y.Z release tag', $result->report[4]);
    }

    #[Test]
    public function aChangelogAbsentAtTheBaseMakesEveryEntryNew(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, self::WITH_ENTRY);
        $this->featureBranch("src/A.php\0src/B.php\0");
        $this->processes->willFail(128);
        $this->composerUnchangedAndNoMessages();

        $result = $this->check();

        self::assertTrue($result->passed());
        self::assertSame('2 watched files changed; recorded by 2 new "## Unreleased" entries.', $result->report[3]);
    }

    #[Test]
    public function anUnparseableBaseChangelogCountsEntriesItsTextDoesNotContain(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, self::WITH_ENTRY);
        $this->featureBranch(self::CHANGED_SOURCE);
        $this->processes->willSucceed()->willSucceed("# Changelog\n\n- Old fix.\n");
        $this->composerUnchangedAndNoMessages();

        self::assertSame(self::RECORDED_ONE, $this->check()->report[3]);
    }

    #[Test]
    public function aWatchedChangeWithoutAnEntryOrTrailerFailsNamingTheFilesAndBothRemedies(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, self::BASE_CHANGELOG);
        $this->featureBranch("src/A.php\0tests/ATest.php\0");
        $this->processes->willSucceed()->willSucceed(self::BASE_CHANGELOG)->willSucceed("none\n");
        $this->composerUnchangedAndNoMessages();

        $result = $this->check();

        self::assertCount(1, $result->problems);
        $problem = $result->problems[0];
        self::assertStringContainsString('1 watched file changed since the merge base with origin/php8.5 (base1) with no new "## Unreleased" entry and no "Changelog: none — <reason>" trailer:', $problem);
        self::assertStringContainsString('    src/A.php', $problem);
        self::assertStringNotContainsString('tests/ATest.php', $problem);
        self::assertStringContainsString('vendor/bin/changelog-release add-entry <heading> "<text>"', $problem);
        self::assertStringContainsString('Changelog: none — <why no consuming project could notice>', $problem);
        self::assertStringContainsString('Ignored for want of a reason: "none"', $problem);
    }

    #[Test]
    public function aLongListOfChangedFilesIsCut(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, self::BASE_CHANGELOG);
        $files = '';
        for ($index = 1; $index <= 25; ++$index) {
            $files .= 'src/F' . $index . ".php\0";
        }

        $this->featureBranch($files);
        $this->processes->willSucceed()->willSucceed(self::BASE_CHANGELOG)->willSucceed();
        $this->composerUnchangedAndNoMessages();

        $problem = $this->check()->problems[0];

        self::assertStringContainsString('    src/F20.php', $problem);
        self::assertStringNotContainsString('src/F21.php', $problem);
        self::assertStringContainsString('    … and 5 more', $problem);
        self::assertStringNotContainsString('Ignored for want of a reason', $problem);
    }

    #[Test]
    public function exactlyTheListedNumberOfFilesIsShownWhole(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, self::BASE_CHANGELOG);
        $files = '';
        for ($index = 1; $index <= 20; ++$index) {
            $files .= 'src/F' . $index . ".php\0";
        }

        $this->featureBranch($files);
        $this->processes->willSucceed()->willSucceed(self::BASE_CHANGELOG)->willSucceed();
        $this->composerUnchangedAndNoMessages();

        $problem = $this->check()->problems[0];

        self::assertStringContainsString("\n    src/F20.php\n", $problem);
        self::assertStringNotContainsString('more', $problem);
    }

    #[Test]
    public function theRemedyNamesTheCommandFirstAndTheTrailerSecond(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, self::BASE_CHANGELOG);
        $this->featureBranch(self::CHANGED_SOURCE);
        $this->processes->willSucceed()->willSucceed(self::BASE_CHANGELOG)->willSucceed();
        $this->composerUnchangedAndNoMessages();

        self::assertStringEndsWith(
            "\n    src/A.php"
            . "\n  Record the change under the right heading of \"## Unreleased\" in CHANGELOG.md (vendor/bin/changelog-release add-entry <heading> \"<text>\"),"
            . "\n  or, when no consuming project could notice it, give one commit in the range the trailer"
            . "\n    Changelog: none — <why no consuming project could notice>",
            $this->check()->problems[0],
        );
    }

    #[Test]
    public function everyNewEntryCountsWhereverItSitsAmongTheOldOnes(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, "# Changelog\n\n## Unreleased\n\n### Fixed\n\n- Old fix.\n\n- New fix.\n\n- Another new fix.\n");
        $this->featureBranch(self::CHANGED_SOURCE);
        $this->processes->willSucceed()->willSucceed(self::BASE_CHANGELOG);
        $this->composerUnchangedAndNoMessages();

        self::assertSame('1 watched file changed; recorded by 2 new "## Unreleased" entries.', $this->check()->report[3]);
    }

    #[Test]
    public function anUnparseableBaseChangelogCountsOnlyTheEntriesItsTextLacks(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, "# Changelog\n\n## Unreleased\n\n### Fixed\n\n- Old fix.\n\n- New fix.\n\n- Another new fix.\n");
        $this->featureBranch(self::CHANGED_SOURCE);
        $this->processes->willSucceed()->willSucceed("# Changelog\n\n- Old fix.\n");
        $this->composerUnchangedAndNoMessages();

        self::assertSame('1 watched file changed; recorded by 2 new "## Unreleased" entries.', $this->check()->report[3]);
    }

    #[Test]
    public function anEmptySectionIsValidAndDuesNoRelease(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, "# Changelog\n\n## Unreleased\n");
        $this->featureBranch(self::CHANGED_TEST);
        $this->composerUnchangedAndNoMessages();

        $result = $this->check();

        self::assertTrue($result->passed());
        self::assertSame('CHANGELOG.md "## Unreleased" is valid: no entries, no release is due.', $result->report[0]);
    }

    #[Test]
    public function aValidTrailerStandsInForAnEntry(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, self::BASE_CHANGELOG);
        $this->featureBranch(self::CHANGED_SOURCE);
        $this->processes->willSucceed()->willSucceed(self::BASE_CHANGELOG)->willSucceed("none — internal refactor only\n");
        $this->composerUnchangedAndNoMessages();

        $result = $this->check();

        self::assertTrue($result->passed());
        self::assertSame('1 watched file changed; a "Changelog: none — <reason>" trailer states no entry is needed.', $result->report[3]);
    }

    #[Test]
    public function aMisplacedChangelogLineOnABranchFailsNamingTheCommitAndTheRemedy(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, self::BASE_CHANGELOG);
        $this->featureBranch(self::CHANGED_TEST);
        $this->processes->willSucceed()->willSucceed(self::COMPOSER);
        $this->processes->willSucceed(self::MISPLACED_MESSAGE);

        $result = $this->check();

        self::assertSame(
            ['1 "Changelog:" line in the range is not a commit trailer: git reads trailers only from a message\'s final paragraph, and this one sits in a paragraph above it:'
            . "\n    0123456789ab Changelog: none — tests only, misplaced"
            . "\n  Reword each commit (git rebase -i --rebase-merges base1, which keeps merges) and"
            . "\n  move each line into the final trailer block, the last paragraph with Co-Authored-By: and the"
            . "\n  other trailers, with no blank line between them."],
            $result->problems,
        );
    }

    #[Test]
    public function misplacedChangelogLinesOnTheDefaultBranchAreReportedNotFailed(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, self::BASE_CHANGELOG);
        $this->processes
            ->willSucceed(self::NOT_SHALLOW)
            ->willSucceed(self::ORIGIN_HEAD)
            ->willSucceed(self::DEFAULT_BRANCH)
            ->willSucceed("85.1.0\n")
            ->willSucceed()
            ->willSucceed()
            ->willSucceed()
            ->willSucceed(self::COMPOSER)
            ->willSucceed(self::MISPLACED_MESSAGE . "fedcba9876543210\0Tidy more\nChangelog: none — a second, misplaced\n\0\0")
        ;

        $result = $this->check(policy: ReleaseVersionPolicy::lockedMajorFromPhpRequirement());

        self::assertSame([], $result->problems);
        self::assertSame([
            '2 "Changelog:" lines since the last release are not commit trailers; history already on the default branch is not rewritten, so it is reported, not failed:',
            '    0123456789ab Changelog: none — tests only, misplaced',
            '    fedcba987654 Changelog: none — a second, misplaced',
        ], \array_slice($result->report, 4));
    }

    #[Test]
    public function nothingWatchedChangingNeedsNoEntry(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, self::BASE_CHANGELOG);
        $this->featureBranch("tests/ATest.php\0docs/a.md\0");
        $this->composerUnchangedAndNoMessages();

        $result = $this->check();

        self::assertTrue($result->passed());
        self::assertSame('2 files changed, none of them watched (src/, composer.json): no entry needed.', $result->report[3]);
    }

    #[Test]
    public function aChangedRequirementWithoutABreakingEntryFails(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, self::WITH_ENTRY);
        $this->project->write(self::COMPOSER_JSON, self::COMPOSER_WITH_PCNTL);
        $this->featureBranch(self::CHANGED_COMPOSER);
        $this->processes->willSucceed()->willSucceed(self::BASE_CHANGELOG);
        $this->processes->willSucceed()->willSucceed(self::COMPOSER);
        $this->noMessages();

        $result = $this->check();

        self::assertSame(
            ['composer.json "require" changed since the merge base with origin/php8.5 (base1) (ext-pcntl * added), and "## Unreleased" has no "### Changed — breaking" entry: a new or tightened requirement breaks every consumer that cannot meet it, so record it there.'],
            $result->problems,
        );
    }

    #[Test]
    public function aChangedRequirementWithABreakingEntryPasses(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, "## Unreleased\n\n### Changed — breaking\n\n- Requires ext-pcntl.\n");
        $this->project->write(self::COMPOSER_JSON, self::COMPOSER_WITH_PCNTL);
        $this->featureBranch(self::CHANGED_COMPOSER);
        $this->processes->willFail(128);
        $this->processes->willSucceed()->willSucceed(self::COMPOSER);
        $this->noMessages();

        self::assertTrue($this->check()->passed());
    }

    /** The default branch would fail on it after the merge, so the pull request fails on it first. */
    #[Test]
    public function aRequirementMergedSinceTheReleaseWithoutABreakingEntryFailsAnUnrelatedBranch(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, self::WITH_ENTRY);
        $this->project->write(self::COMPOSER_JSON, self::COMPOSER_WITH_PCNTL);
        $this->featureBranch(self::CHANGED_TEST);
        $this->processes->willSucceed()->willSucceed(self::COMPOSER_WITH_PCNTL);
        $this->noMessages();
        // The range since the release: its tag, its CHANGELOG.md, its changed files, then its composer.json.
        $this->processes->willSucceed("85.1.0\n");
        $this->processes->willSucceed()->willSucceed(self::BASE_CHANGELOG);
        $this->processes->willSucceed(self::CHANGED_COMPOSER)->willSucceed();
        $this->processes->willSucceed()->willSucceed(self::COMPOSER);

        $result = $this->check();

        self::assertContains('Release range: ' . self::RECORDED_ONE, $result->report);
        self::assertCount(1, $result->problems, implode("\n", $result->problems));
        self::assertStringContainsString('since the last release tag 85.1.0', $result->problems[0]);
        self::assertStringContainsString('(ext-pcntl * added), and "## Unreleased" has no "### Changed — breaking" entry', $result->problems[0]);
    }

    #[Test]
    public function anEntryChangedOnlyInCaseSpacingOrClosingPunctuationRecordsNothing(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, "# Changelog\n\n## Unreleased\n\n### Fixed\n\n- old  fix\n");
        $this->featureBranch(self::CHANGED_SOURCE);
        $this->processes->willSucceed()->willSucceed(self::BASE_CHANGELOG)->willSucceed();
        $this->composerUnchangedAndNoMessages();

        $result = $this->check();

        self::assertCount(1, $result->problems, implode("\n", $result->report));
        self::assertStringContainsString('with no new "## Unreleased" entry', $result->problems[0]);
    }

    #[Test]
    public function anEntryThatDiffersInASymbolInsideItIsANewOne(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, "# Changelog\n\n## Unreleased\n\n### Fixed\n\n- Old-fix.\n");
        $this->featureBranch(self::CHANGED_SOURCE);
        $this->processes->willSucceed()->willSucceed(self::BASE_CHANGELOG);
        $this->composerUnchangedAndNoMessages();

        self::assertSame(self::RECORDED_ONE, $this->check()->report[3]);
    }

    #[Test]
    public function underThePhpLinePolicyAMissingComposerJsonCanOnlyBeMeasuredOnABranch(): void
    {
        \Safe\unlink($this->project->path . '/composer.json');
        $this->project->write(ChangelogCheck::CHANGELOG, self::BASE_CHANGELOG);
        $this->processes->willSucceed(self::NOT_SHALLOW)->willSucceed(self::ORIGIN_HEAD)->willSucceed(self::DEFAULT_BRANCH);

        $result = $this->check(policy: ReleaseVersionPolicy::lockedMajorFromPhpRequirement());

        self::assertSame(['composer.json has no require.php, so it names no release line'], $result->problems);
    }

    #[Test]
    public function aBranchRunDoesNotFailOnAPolicyThePhpRequirementCannotResolve(): void
    {
        $multiLine = '{"require": {"php": "^8.4 || ^8.5"}}';
        $this->project->write(ChangelogCheck::CHANGELOG, self::WITH_ENTRY);
        $this->project->write(self::COMPOSER_JSON, $multiLine);
        $this->featureBranch("src/A.php\0CHANGELOG.md\0");
        $this->processes->willSucceed()->willSucceed(self::BASE_CHANGELOG);
        $this->processes->willSucceed()->willSucceed($multiLine);
        $this->noMessages();

        $result = $this->check(policy: ReleaseVersionPolicy::lockedMajorFromPhpRequirement());

        self::assertSame([], $result->problems, implode("\n", $result->problems));
        self::assertStringStartsWith('Release range not judged here: ', $result->report[4]);
    }

    #[Test]
    public function theDefaultBranchRunFailsOnAPolicyThePhpRequirementCannotResolve(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, self::BASE_CHANGELOG);
        $this->project->write(self::COMPOSER_JSON, '{"require": {"php": "^8.4 || ^8.5"}}');
        $this->processes->willSucceed(self::NOT_SHALLOW)->willSucceed(self::ORIGIN_HEAD)->willSucceed(self::DEFAULT_BRANCH);

        $result = $this->check(policy: ReleaseVersionPolicy::lockedMajorFromPhpRequirement());

        self::assertSame(['composer.json require.php must be a single "^X.Y" constraint to name the release line; found "^8.4 || ^8.5"'], $result->problems);
    }

    #[Test]
    public function aHistoryProblemFailsTheCheck(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, self::BASE_CHANGELOG);
        $this->processes->willSucceed(self::NOT_SHALLOW)->willSucceed(self::ORIGIN_HEAD)->willSucceed(self::DEFAULT_BRANCH)->willSucceed("v84.0.0\n");

        $result = $this->check();

        self::assertFalse($result->passed());
        self::assertStringContainsString('no X.Y.Z release tag', $result->problems[0]);
    }

    #[Test]
    public function aSectionReleasedSinceTheBaseRecordsTheChangeBeforeItIsTagged(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, "# Changelog\n\n## Unreleased\n\n## 85.1.0 — 2026-10-09\n\n### Fixed\n\n- A fix.\n\n## 85.0.0 — 2026-10-02\n\n### Added\n\n- First.\n");
        $this->featureBranch(self::CHANGED_SOURCE);
        $this->processes->willSucceed()->willSucceed("# Changelog\n\n## Unreleased\n\n## 85.0.0 — 2026-10-02\n\n### Added\n\n- First.\n");
        $this->composerUnchangedAndNoMessages();

        $result = $this->check();

        self::assertSame([], $result->problems);
        self::assertSame(self::RECORDED_ONE, $result->report[3]);
    }

    #[Test]
    public function aBreakingEntryInASectionReleasedSinceTheBaseCoversARequirementChange(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, "## Unreleased\n\n## 85.1.0 — 2026-10-09\n\n### Changed — breaking\n\n- Requires ext-pcntl.\n");
        $this->project->write(self::COMPOSER_JSON, self::COMPOSER_WITH_PCNTL);
        $this->featureBranch(self::CHANGED_COMPOSER);
        $this->processes->willSucceed()->willSucceed(self::EMPTY_BASE_CHANGELOG);
        $this->processes->willSucceed()->willSucceed(self::COMPOSER);
        $this->noMessages();

        $result = $this->check();

        self::assertSame([], $result->problems);
        self::assertCount(13, $this->processes->specs, 'the base CHANGELOG.md is read once, for both checks; the last call looks for release tags');
    }

    #[Test]
    public function aBreakingEntryInAReleasedSectionCountsBesideOtherUnreleasedHeadings(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, "## Unreleased\n\n### Fixed\n\n- A fix.\n\n## 85.1.0 — 2026-10-09\n\n### Added\n\n- A feature.\n\n### Changed — breaking\n\n- Requires ext-pcntl.\n");
        $this->project->write(self::COMPOSER_JSON, self::COMPOSER_WITH_PCNTL);
        $this->featureBranch(self::CHANGED_COMPOSER);
        $this->processes->willSucceed()->willSucceed(self::EMPTY_BASE_CHANGELOG);
        $this->processes->willSucceed()->willSucceed(self::COMPOSER);
        $this->noMessages();

        self::assertSame([], $this->check()->problems);
    }

    #[Test]
    public function anUnreleasedBreakingEntryNeedsNoReadOfTheBaseChangelog(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, "## Unreleased\n\n### Changed — breaking\n\n- Requires ext-pcntl.\n");
        $this->project->write(self::COMPOSER_JSON, self::COMPOSER_WITH_PCNTL);
        $this->featureBranch(self::CHANGED_COMPOSER);
        $this->processes->willSucceed()->willSucceed(self::COMPOSER);
        $this->noMessages();

        $result = $this->check(new WatchedPaths('src/'));

        self::assertSame([], $result->problems);
        self::assertNotContains('git cat-file -e base1:./CHANGELOG.md', $this->processes->commandLines());
    }

    /** A merge can carry an entry from "## Unreleased" into a section the base already released. */
    #[Test]
    public function aReleasedSectionThatGainsAnEntryFails(): void
    {
        $base = "## Unreleased\n\n## 85.1.0 — 2026-10-09\n\n### Fixed\n\n- A fix.\n\n## 85.0.0 — 2026-10-02\n\n### Added\n\n- First.\n";
        $this->project->write(ChangelogCheck::CHANGELOG, str_replace("- A fix.\n", "- A fix.\n- Moved here.\n- And this.\n", $base));
        $this->featureBranch("CHANGELOG.md\0");
        $this->composerThenBaseChangelog($base);

        self::assertSame([
            'CHANGELOG.md "## 85.1.0" gained 2 entries since the merge base with origin/php8.5 (base1): that section is already '
            . 'released. A merge can move an entry there without a conflict; put it back under "## Unreleased".',
        ], $this->check()->problems);
    }

    #[Test]
    public function aReleasedSectionThatIsOnlyRewordedPasses(): void
    {
        $base = "## Unreleased\n\n## 85.1.0 — 2026-10-09\n\n### Fixed\n\n- A fix.\n";
        $this->project->write(ChangelogCheck::CHANGELOG, str_replace('A fix.', 'A fix, spelt right.', $base));
        $this->featureBranch("CHANGELOG.md\0");
        $this->composerThenBaseChangelog($base);

        self::assertSame([], $this->check()->problems);
    }

    /** A rule every consumer runs can fail one that passed, however its entry is worded. */
    #[Test]
    public function aNewDefaultRuleWithoutABreakingEntryFails(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, self::WITH_ENTRY);
        $this->project->write('rules-default.neon', "rules:\n    - App\\NewRule\n");
        $this->featureBranch("CHANGELOG.md\0rules-default.neon\0");
        $this->processes->willSucceed()->willSucceed(self::COMPOSER);
        $this->processes->willSucceed()->willSucceed("rules:\n");
        $this->processes->willSucceed()->willSucceed(self::BASE_CHANGELOG);
        $this->noMessages();

        self::assertSame([
            'rules-default.neon lists a rule it did not list since the merge base with origin/php8.5 (base1) (App\NewRule), and '
            . '"## Unreleased" has no "### Changed — breaking" entry: a rule every consumer runs can fail one that passed, so record it there.',
        ], $this->check()->problems);
    }

    #[Test]
    public function anInvalidReleasedSectionFailsTheCheck(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, "## Unreleased\n\n## 85.1.0 — 2026-10-09\n\nLoose text.\n");
        $this->featureBranch(self::CHANGED_SOURCE);
        $this->processes->willSucceed()->willSucceed(self::EMPTY_BASE_CHANGELOG);

        $result = $this->check();

        self::assertSame(['CHANGELOG.md is invalid:' . "\n" . '  - line 5: text outside a "###" heading: "Loose text."'], $result->problems);
    }

    #[Test]
    public function aBreakingEntryIsReportedAsABreakingRelease(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, "## Unreleased\n\n### Fixed\n\n- A fix.\n\n### Removed\n\n- Gone.\n");
        $this->processes->willSucceed("true\n");

        self::assertSame('CHANGELOG.md "## Unreleased" is valid: 2 entries, the next release is breaking.', $this->check()->report[0]);
    }

    #[Test]
    public function theReleasePolicyDecidesWhichTagTheDefaultBranchIsMeasuredFrom(): void
    {
        $this->project->write(ChangelogCheck::CHANGELOG, self::BASE_CHANGELOG);

        $this->onTheDefaultBranchWithTags("85.1.0\n86.0.0\n");
        self::assertSame('Range: since the last release tag 85.1.0.', $this->check(policy: ReleaseVersionPolicy::lockedMajorFromPhpRequirement())->report[1]);

        $this->processes = new FakeProcessRunner();
        $this->onTheDefaultBranchWithTags("85.1.0\n86.0.0\n");
        self::assertSame('Range: since the last release tag 86.0.0.', $this->check()->report[1]);
    }

    private function onTheDefaultBranchWithTags(string $tags): void
    {
        $this->processes
            ->willSucceed(self::NOT_SHALLOW)
            ->willSucceed(self::ORIGIN_HEAD)
            ->willSucceed(self::DEFAULT_BRANCH)
            ->willSucceed($tags)
            ->willSucceed()
            ->willSucceed()
        ;
        $this->composerUnchangedAndNoMessages();
    }

    private function featureBranch(string $changedFiles): void
    {
        $this->processes
            ->willSucceed(self::NOT_SHALLOW)
            ->willSucceed(self::ORIGIN_HEAD)
            ->willSucceed(self::FEATURE_BRANCH)
            ->willSucceed(self::RESOLVED)
            ->willSucceed(self::BASE)
            ->willSucceed($changedFiles)
            ->willSucceed()
        ;
    }

    private function composerUnchangedAndNoMessages(): void
    {
        $this->processes->willSucceed()->willSucceed(self::COMPOSER);
        $this->noMessages();
    }

    /** With no watched change, composer.json is read at the base before CHANGELOG.md is. */
    private function composerThenBaseChangelog(string $changelog): void
    {
        $this->processes->willSucceed()->willSucceed(self::COMPOSER)->willSucceed()->willSucceed($changelog);
        $this->noMessages();
    }

    /** The answer to the last git call, the range's commit messages: an empty range. */
    private function noMessages(): void
    {
        $this->processes->willSucceed();
    }

    private function check(?WatchedPaths $watched = null, ReleaseVersionPolicy $policy = new ReleaseVersionPolicy()): ChangelogCheckResultDto
    {
        $root = $this->project->path;

        // A branch run ends by asking for the release tags; none here, so its release range is not judged.
        $this->processes->willSucceed();

        return new ChangelogCheck()->check(
            $root,
            new ChangelogGit($this->processes, $root),
            new GitBranches($this->processes, $root),
            new EnvironmentReader([]),
            $watched ?? new WatchedPaths('src/', self::COMPOSER_JSON),
            $policy,
        );
    }
}
