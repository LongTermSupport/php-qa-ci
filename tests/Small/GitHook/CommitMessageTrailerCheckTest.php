<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\GitHook;

use LTS\PHPQA\Changelog\ChangelogTrailers;
use LTS\PHPQA\GitHook\CommitMessageTrailerCheck;
use LTS\PHPQA\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The second argument of each run is what `git interpret-trailers --parse` read from the message.
 *
 * @internal
 */
#[CoversClass(CommitMessageTrailerCheck::class)]
#[UsesClass(ChangelogTrailers::class)]
#[Small]
final class CommitMessageTrailerCheckTest extends TestCase
{
    private const string TRAILER = 'Changelog: none — internal refactor';

    private const string CO_AUTHOR = 'Co-Authored-By: A <a@example.invalid>';

    private const string MISPLACED = "Subject\n\n" . self::TRAILER . "\n\n" . self::CO_AUTHOR . "\n";

    private const string CHANGELOG = 'CHANGELOG.md';

    private TempDir $project;

    private BufferedOutput $errors;

    protected function setUp(): void
    {
        $this->project = TempDir::create('phpqaci-commit-msg');
        $this->project->write(self::CHANGELOG, "# Changelog\n\n## Unreleased\n");
        $this->errors = new BufferedOutput();
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    #[Test]
    public function aChangelogLineAboveTheTrailerBlockStopsTheCommit(): void
    {
        self::assertSame(CommitMessageTrailerCheck::BLOCKED, $this->check(self::MISPLACED, self::CO_AUTHOR));

        self::assertSame(
            "COMMIT BLOCKED: git reads trailers only from a message's final paragraph, so this is not one:\n"
            . '    ' . self::TRAILER . "\n"
            . "Move it into the last paragraph, with Co-Authored-By: and the other trailers, with no blank line between them.\n",
            $this->errors->fetch(),
        );
    }

    /** Only a declaration is judged: a project not running the lane may write about its changelog. */
    #[Test]
    public function proseThatStartsWithTheKeyIsNotADeclaration(): void
    {
        self::assertSame(0, $this->check("Subject\n\nChangelog: updated the wording\n\nMore.\n", ''));
    }

    /** The subject is the first line with text; a line straight under it is already body. */
    #[Test]
    public function theSubjectIsTheFirstLineWithText(): void
    {
        self::assertSame(0, $this->check("\n\n" . self::TRAILER . "\n", ''));
        self::assertSame(CommitMessageTrailerCheck::BLOCKED, $this->check("\nSubject\n" . self::TRAILER . "\n\nMore.\n", ''));
    }

    #[Test]
    public function aChangelogLineInTheTrailerBlockPasses(): void
    {
        self::assertSame(0, $this->check("Subject\n\nBody.\n\n" . self::TRAILER . "\n" . self::CO_AUTHOR . "\n", self::TRAILER . "\n" . self::CO_AUTHOR));
        self::assertSame('', $this->errors->fetch());
    }

    /** What the editor shows below the message is not part of it. */
    #[Test]
    public function commentLinesAndTheDiffBelowTheScissorsAreNotJudged(): void
    {
        $message = "Subject\n\n# " . self::TRAILER . "\n# ------------------------ >8 ------------------------\n" . self::TRAILER . "\n";

        self::assertSame(0, $this->check($message, ''));
    }

    #[Test]
    public function aProjectWithNoUnreleasedSectionIsNotJudged(): void
    {
        $this->project->write(self::CHANGELOG, "# Changelog\n");
        self::assertSame(0, $this->check(self::MISPLACED, ''));

        \Safe\unlink($this->project->path . '/' . self::CHANGELOG);
        self::assertSame(0, $this->check(self::MISPLACED, ''));
    }

    private function check(string $message, string $trailers): int
    {
        $file = $this->project->write('COMMIT_EDITMSG', $message);

        return CommitMessageTrailerCheck::main($this->errors, $this->project->path, $file, $trailers);
    }
}
