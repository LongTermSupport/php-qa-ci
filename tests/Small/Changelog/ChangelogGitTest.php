<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Changelog;

use LTS\PHPQA\Changelog\ChangelogGit;
use LTS\PHPQA\Changelog\Exception\ChangelogHistoryException;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto;
use LTS\PHPQA\Tests\Support\FakeProcessRunner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ChangelogGit::class)]
#[CoversClass(ChangelogHistoryException::class)]
#[UsesClass(ProcessResultDto::class)]
#[UsesClass(ProcessSpecDto::class)]
#[Small]
#[UsesClass(\LTS\PHPQA\ComposerPlugin\ChildExit::class)]
final class ChangelogGitTest extends TestCase
{
    private const string ROOT = '/project';

    private const string BASE = 'abc123';

    private const string REMOTE_BRANCH = 'origin/php8.5';

    private const string CHANGELOG_FILE = 'CHANGELOG.md';

    private const string NONE_LINE = "Changelog: none — x y\n";

    private FakeProcessRunner $processes;

    private ChangelogGit $git;

    protected function setUp(): void
    {
        $this->processes = new FakeProcessRunner();
        $this->git       = new ChangelogGit($this->processes, self::ROOT);
    }

    #[Test]
    public function tagsAreTheNonEmptyLinesOfTheTagList(): void
    {
        $this->processes->willSucceed("84.0.0\n85.0.0\n\n");

        self::assertSame(['84.0.0', '85.0.0'], $this->git->tags());
        self::assertSame(['git tag --list'], $this->processes->commandLines());
        $spec = $this->processes->lastSpec();
        self::assertSame(self::ROOT, $spec->cwd);
        self::assertFalse($spec->streamOutput);
    }

    #[Test]
    public function aFailingGitCommandIsAHistoryProblemNamingTheCommand(): void
    {
        $this->processes->willFail(128, 'fatal: not a git repository');

        $this->expectException(ChangelogHistoryException::class);
        $this->expectExceptionMessageIsOrContains('`git tag --list` failed (exit 128): fatal: not a git repository');

        $this->git->tags();
    }

    #[Test]
    public function theFailureMessageQuotesGitsOutputWithoutItsTrailingNewline(): void
    {
        $this->processes->willFail(128, "fatal: not a git repository\n");

        try {
            $this->git->tags();
        } catch (ChangelogHistoryException $changelogHistoryException) {
            self::assertSame('`git tag --list` failed (exit 128): fatal: not a git repository', $changelogHistoryException->getMessage());

            return;
        }

        self::fail('expected a history problem');
    }

    #[Test]
    public function linesAreTrimmedAndWhitespaceOnlyLinesDropped(): void
    {
        $this->processes->willSucceed("84.0.0\r\n  \r\n 85.0.0 \r\n");

        self::assertSame(['84.0.0', '85.0.0'], $this->git->tags());
    }

    #[Test]
    public function aShallowCloneSaysSo(): void
    {
        $this->processes->willSucceed("true\n")->willSucceed("false\n")->willFail(128);

        self::assertTrue($this->git->isShallow());
        self::assertFalse($this->git->isShallow());
        self::assertFalse($this->git->isShallow());
        self::assertSame('git rev-parse --is-shallow-repository', $this->processes->commandLines()[0]);
    }

    #[Test]
    public function aRefResolvesOnlyToACommit(): void
    {
        $this->processes->willSucceed("abc\n")->willFail(1);

        self::assertTrue($this->git->resolves(self::REMOTE_BRANCH));
        self::assertFalse($this->git->resolves('origin/nope'));
        self::assertSame(["git rev-parse --verify --quiet 'origin/php8.5^{commit}'", "git rev-parse --verify --quiet 'origin/nope^{commit}'"], $this->processes->commandLines());
    }

    #[Test]
    public function theMergeBaseIsTheTrimmedShaOrNull(): void
    {
        $this->processes->willSucceed(self::BASE . "\n")->willFail(1)->willSucceed("\n");

        self::assertSame(self::BASE, $this->git->mergeBase(self::REMOTE_BRANCH));
        self::assertNull($this->git->mergeBase(self::REMOTE_BRANCH));
        self::assertNull($this->git->mergeBase(self::REMOTE_BRANCH), 'a successful but empty answer is no merge base');
        self::assertSame('git merge-base HEAD origin/php8.5', $this->processes->commandLines()[0]);
    }

    #[Test]
    public function changedFilesAreTheDiffAgainstTheWorkingTreePlusUntrackedFilesOnce(): void
    {
        $this->processes->willSucceed("src/A.php\0CHANGELOG.md\0")->willSucceed("src/New.php\0src/A.php\0");

        self::assertSame(['src/A.php', self::CHANGELOG_FILE, 'src/New.php'], $this->git->changedFiles(self::BASE));
        self::assertSame([
            'git diff --relative --name-only -z --no-renames abc123 --',
            'git ls-files -z --others --exclude-standard',
        ], $this->processes->commandLines());
    }

    #[Test]
    public function everyUntrackedFileIsAddedAndTheResultIsAList(): void
    {
        $this->processes->willSucceed("src/A.php\0src/B.php\0")->willSucceed("src/A.php\0src/New.php\0src/Other.php\0");

        self::assertSame(['src/A.php', 'src/B.php', 'src/New.php', 'src/Other.php'], $this->git->changedFiles(self::BASE));
    }

    #[Test]
    public function aFileAtARevisionIsItsContentsOrNullWhenAbsent(): void
    {
        $this->processes->willSucceed()->willSucceed("# Changelog\n")->willFail(128);

        self::assertSame("# Changelog\n", $this->git->fileAt(self::BASE, self::CHANGELOG_FILE));
        self::assertNull($this->git->fileAt(self::BASE, self::CHANGELOG_FILE));
        self::assertSame([
            'git cat-file -e abc123:./CHANGELOG.md',
            'git show abc123:./CHANGELOG.md',
            'git cat-file -e abc123:./CHANGELOG.md',
        ], $this->processes->commandLines());
    }

    #[Test]
    public function aFileThatExistsButCannotBeShownIsAHistoryProblem(): void
    {
        $this->processes->willSucceed()->willFail(128, 'fatal: bad object');

        $this->expectException(ChangelogHistoryException::class);

        $this->git->fileAt(self::BASE, self::CHANGELOG_FILE);
    }

    #[Test]
    public function theCommitChangingATextIsTheNewestPickaxeHitOrNull(): void
    {
        $this->processes->willSucceed("abc123\n")->willSucceed("\n");
        self::assertSame('abc123', $this->git->commitChanging('## 85.1.0 — 2026-10-09', 'CHANGELOG.md'));
        self::assertNull($this->git->commitChanging('## 85.2.0', 'CHANGELOG.md'));
        self::assertSame("git log -n1 --format=%H '-S## 85.1.0 — 2026-10-09' HEAD -- CHANGELOG.md", $this->processes->commandLines()[0]);
    }

    #[Test]
    public function trailersAreTheChangelogValuesOfEveryCommitInTheRange(): void
    {
        $this->processes->willSucceed("none — tests only\n\n\nnone\n");

        self::assertSame(['none — tests only', 'none'], $this->git->trailers(self::BASE));
        self::assertSame(["git log '--format=%(trailers:key=Changelog,valueonly)' abc123..HEAD"], $this->processes->commandLines());
    }

    #[Test]
    public function messagesAreEachCommitsShaBodyAndChangelogTrailersInTheRange(): void
    {
        $this->processes->willSucceed("sha1\0Subject one\n\nBody one\n\0Changelog: none — x y\n\0sha2\0Subject only\n\0\0sha3\0\0\0");

        self::assertSame(
            [
                ['commit' => 'sha1', 'body' => "\nBody one\n", 'trailers' => self::NONE_LINE],
                ['commit' => 'sha2', 'body' => '', 'trailers' => ''],
                ['commit' => 'sha3', 'body' => '', 'trailers' => ''],
            ],
            $this->git->messages(self::BASE),
        );
        self::assertSame(["git log -z '--format=%H%x00%B%x00%(trailers:key=Changelog,unfold)' abc123..HEAD"], $this->processes->commandLines());
    }

    #[Test]
    public function aMessageWithNoNewlineIsAllSubjectAndHasNoBody(): void
    {
        $this->processes->willSucceed("sha1\0Changelog: none — x y\0\0");

        self::assertSame('', $this->git->messages(self::BASE)[0]['body']);
    }

    #[Test]
    public function theBodyKeepsTheRestOfTheSubjectParagraphAndDropsOnlyTheSubjectLine(): void
    {
        $this->processes->willSucceed("sha1\0Changelog: tidy the entry\nChangelog: none — x y\n\0\0");

        self::assertSame(self::NONE_LINE, $this->git->messages(self::BASE)[0]['body']);
    }

    #[Test]
    public function leadingBlankLinesAreNotTheSubjectGitSkipsThemToTheFirstLineWithText(): void
    {
        $this->processes->willSucceed("sha1\0\n \t\nChangelog: tidy the entry\nChangelog: none — x y\n\nBody\n\0\0");

        self::assertSame("Changelog: none — x y\n\nBody\n", $this->git->messages(self::BASE)[0]['body']);
    }

    #[Test]
    public function aCarriageReturnLineIsBlankAndAOneCharacterSubjectIsStillTheSubject(): void
    {
        $this->processes->willSucceed("sha1\0\r\n\nx\nChangelog: none — x y\n\0\0");

        self::assertSame(self::NONE_LINE, $this->git->messages(self::BASE)[0]['body']);
    }

    #[Test]
    public function aOneCharacterSubjectAfterASingleBlankLineIsNotEatenBySkippingTheBlankLine(): void
    {
        $this->processes->willSucceed("sha1\0\nx\nChangelog: none — x y\n\0\0");

        self::assertSame(self::NONE_LINE, $this->git->messages(self::BASE)[0]['body']);
    }

    #[Test]
    #[DataProvider('linesGitDoesNotSkip')]
    public function aLineOfOnlyOtherWhitespaceIsTheSubjectBecauseGitDoesNotSkipIt(string $line): void
    {
        $this->processes->willSucceed("sha1\0" . $line . "\nChangelog: none — x y\n\0\0");

        self::assertSame(self::NONE_LINE, $this->git->messages(self::BASE)[0]['body']);
    }

    /** @return iterable<string, array{string}> */
    public static function linesGitDoesNotSkip(): iterable
    {
        yield 'a vertical tab' => ["\x0B"];

        yield 'a form feed' => ["\f"];
    }

    #[Test]
    public function aMessageOfNothingButBlankLinesHasNoBody(): void
    {
        $this->processes->willSucceed("sha1\0\n\n \n\0\0");

        self::assertSame('', $this->git->messages(self::BASE)[0]['body']);
    }

    #[Test]
    public function anEmptyRangeHasNoMessages(): void
    {
        $this->processes->willSucceed();

        self::assertSame([], $this->git->messages(self::BASE));
    }

    #[Test]
    public function outputThatDoesNotSplitIntoWholeCommitsIsAHistoryProblem(): void
    {
        $this->processes->willSucceed("sha1\0Body\0");

        $this->expectException(ChangelogHistoryException::class);
        $this->expectExceptionMessageIs('the commit messages of abc123..HEAD could not be split into commits; git printed 2 NUL-separated fields');

        $this->git->messages(self::BASE);
    }
}
