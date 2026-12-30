<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Large\GitHooks;

use LTS\PHPQA\Tests\Support\GitSandbox;
use LTS\PHPQA\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The deployed commit-msg hook, run by `git commit` itself, with php-qa-ci where Composer puts it.
 *
 * @internal
 */
#[CoversNothing]
#[Large]
final class CommitMsgChangelogTrailerHookTest extends TestCase
{
    private const string TRAILER = 'Changelog: none — internal refactor';

    private const string CO_AUTHOR = 'Co-Authored-By: A <a@example.invalid>';

    private TempDir $project;

    private string $pathPrefix = '';

    protected function setUp(): void
    {
        $this->project = TempDir::create('phpqa-commit-msg-hook');
        $this->git('init');
        $this->project->write('CHANGELOG.md', "# Changelog\n\n## Unreleased\n");
        $this->project->mkdir('vendor/lts');
        \Safe\symlink(\dirname(__DIR__, 3), $this->project->path . '/vendor/lts/php-qa-ci');
        $hook = $this->project->path . '/.git/hooks/commit-msg';
        \Safe\copy(\dirname(__DIR__, 3) . '/git-hooks/commit-msg-changelog-trailer', $hook);
        \Safe\chmod($hook, 0o755);
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    #[Test]
    public function aMisplacedTrailerStopsTheCommit(): void
    {
        $commit = $this->git('commit', '--allow-empty', '-m', 'Subject', '-m', self::TRAILER, '-m', self::CO_AUTHOR);

        self::assertSame(1, $commit->getExitCode(), $commit->getErrorOutput());
        self::assertStringContainsString('COMMIT BLOCKED', $commit->getErrorOutput());
        self::assertStringContainsString(self::TRAILER, $commit->getErrorOutput());
    }

    #[Test]
    public function aTrailerInTheFinalParagraphIsCommitted(): void
    {
        $commit = $this->git('commit', '--allow-empty', '-m', 'Subject', '-m', self::TRAILER . "\n" . self::CO_AUTHOR);

        self::assertSame(0, $commit->getExitCode(), $commit->getErrorOutput());
    }

    /** A host without PHP, or with one too old for php-qa-ci, must still be able to commit. */
    #[Test]
    public function aPhpThatCannotRunTheCheckDoesNotStopTheCommit(): void
    {
        $commit = $this->git(...$this->misplaced());
        self::assertSame(1, $commit->getExitCode(), 'the control: a working php stops this message');

        $this->brokenPhp();
        $commit = $this->git(...$this->misplaced());

        self::assertSame(0, $commit->getExitCode(), $commit->getErrorOutput());
        self::assertStringContainsString('NOTE: the Changelog trailer was not checked', $commit->getErrorOutput());
    }

    #[Test]
    public function aProjectWithNoChangelogRunsNoPhp(): void
    {
        \Safe\unlink($this->project->path . '/CHANGELOG.md');
        $this->brokenPhp();

        $commit = $this->git(...$this->misplaced());

        self::assertSame(0, $commit->getExitCode(), $commit->getErrorOutput());
        self::assertStringNotContainsString('NOTE', $commit->getErrorOutput());
    }

    /** @return list<string> */
    private function misplaced(): array
    {
        return ['commit', '--allow-empty', '-m', 'Subject', '-m', self::TRAILER, '-m', self::CO_AUTHOR];
    }

    private function brokenPhp(): void
    {
        $shim = $this->project->write('shim/php', "#!/bin/sh\nexit 255\n");
        \Safe\chmod($shim, 0o755);
        $this->pathPrefix = \dirname($shim) . ':';
    }

    private function git(string ...$args): Process
    {
        $path = getenv('PATH');
        self::assertIsString($path, 'PATH is not set');
        $git = new Process(['git', ...array_values($args)], $this->project->path, [...GitSandbox::environment(), 'PATH' => $this->pathPrefix . $path]);
        $git->run();

        return $git;
    }
}
