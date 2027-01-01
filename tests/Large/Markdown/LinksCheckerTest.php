<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Large\Markdown;

use Exception;
use LTS\PHPQA\Markdown\LinksChecker;
use LTS\PHPQA\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Class LinksCheckerTest.
 *
 * @internal
 */
#[\PHPUnit\Framework\Attributes\CoversClass(LinksChecker::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Filesystem\UnresolvablePath::class)]
#[\PHPUnit\Framework\Attributes\Large]
final class LinksCheckerTest extends TestCase
{
    private const string GH_TOKEN_VAR = 'GH_TOKEN';

    private const string GITHUB_TOKEN_VAR = 'GITHUB_TOKEN';

    private const string README = '/README.md';

    private const string README_FILE = 'README.md';

    private const string NOTES = 'notes';

    private const string FINE = "fine\n";

    private const string BROKEN_LINK = "[gone](nothere.md)\n";

    /** @var list<TempDir> */
    private array $tempDirs = [];

    private ?Process $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop(0);

        foreach ($this->tempDirs as $dir) {
            $dir->remove();
        }
    }

    /**
     * @throws Exception
     */
    public function testInvalidProject(): void
    {
        $pathToProject    = __DIR__ . '/../../assets/linksChecker/projectWithBrokenLinks';
        $expectedExitCode = 1;
        $expectedOutput   = '
/docs/linksCheckerTest.md
-------------------------

Bad link for "incorrect link" to "./../nothere.md"

/README.md
----------

Bad link for "incorrect link" to "./foo.md"
';
        self::assertResult($pathToProject, $expectedExitCode, $expectedOutput);
    }

    /**
     * @throws Exception
     */
    public function testMainNoReadmeFile(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('You have no README.md file in your project');
        LinksChecker::main(__DIR__ . '/../../assets/linksChecker/projectNoReadme');
    }

    /**
     * A root README.md that is a dangling symlink still fails the check, naming the dangling
     * symlink as the cause rather than claiming there is no README.md (#241).
     *
     * @throws Exception
     */
    public function testADanglingRootReadmeFailsNamingTheSymlink(): void
    {
        $dir              = TempDir::create('linksCheckerDanglingReadme');
        $this->tempDirs[] = $dir;
        \Safe\symlink('missing-target.md', $dir->path . self::README);

        try {
            LinksChecker::main($dir->path);
            self::fail('A dangling root README.md did not fail the check');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('README.md is a symlink whose target does not exist', $runtimeException->getMessage());
            self::assertStringNotContainsString('You have no README.md', $runtimeException->getMessage());
        }
    }

    /**
     * @throws Exception
     */
    public function testValidNoDocsFolder(): void
    {
        $pathToProject    = __DIR__ . '/../../assets/linksChecker/projectWithReadmeNoDocsFolder';
        $expectedExitCode = 0;
        $expectedOutput   = '';
        self::assertResult($pathToProject, $expectedExitCode, $expectedOutput);
    }

    public function testItHandlesNonFileLinks(): void
    {
        // Hermetic HTTP checking: a local `php -S` server with a status-code
        // router replaces the old httpstat.us dependency, whose outages used
        // to fail (or skip) this test. The real network code path
        // (get_headers with a stream context) is still fully exercised.
        [$serverProcess, $baseUrl] = $this->startLocalStatusServer();

        try {
            $pathToProject = $this->createProjectWithNonFileLinks($baseUrl);

            $expectedExitCode = 1;
            $expectedOutput   = '
/README.md
----------

Bad link for "invalid link" to "' . $baseUrl . '/404"
result: HTTP status: 404
';
            self::assertResult($pathToProject, $expectedExitCode, $expectedOutput);
        } finally {
            $serverProcess->stop(0);
        }
    }

    /**
     * Only a link the server says is gone (404, 410) fails the check. A server error, a refusal
     * to be checked (401, 403, 429) and a redirect are warnings: the page may well be fine, or
     * the link wants a new address, and a host being down must not stop a release.
     *
     * @throws Exception
     */
    public function testOnlyAGoneLinkFailsAndEverythingElseWarns(): void
    {
        [$serverProcess, $baseUrl] = $this->startLocalStatusServer();

        try {
            $dir              = TempDir::create('linksCheckerWarnings');
            $this->tempDirs[] = $dir;
            $dir->write(
                self::README_FILE,
                '[gone](' . $baseUrl . "/410)\n\n"
                . '[down](' . $baseUrl . "/502)\n\n"
                . '[busy](' . $baseUrl . "/503)\n\n"
                . '[private](' . $baseUrl . "/401)\n\n"
                . '[refused](' . $baseUrl . "/403)\n\n"
                . '[throttled](' . $baseUrl . "/429)\n\n"
                . '[moved](' . $baseUrl . "/301)\n\n"
                . '[found](' . $baseUrl . "/302)\n",
            );

            $note     = ' is not treated as a broken link';
            $expected = '
/README.md
----------

Bad link for "gone" to "' . $baseUrl . '/410"
result: HTTP status: 410

Warning for "down" to "' . $baseUrl . '/502"
result: HTTP status: 502, a server error' . $note . '

Warning for "busy" to "' . $baseUrl . '/503"
result: HTTP status: 503, a server error' . $note . '

Warning for "private" to "' . $baseUrl . '/401"
result: HTTP status: 401, the server would not say whether the page exists, so it' . $note . '

Warning for "refused" to "' . $baseUrl . '/403"
result: HTTP status: 403, the server would not say whether the page exists, so it' . $note . '

Warning for "throttled" to "' . $baseUrl . '/429"
result: HTTP status: 429, the server would not say whether the page exists, so it' . $note . '

Warning for "moved" to "' . $baseUrl . '/301"
result: HTTP status: 301, redirected to /200; update the link to the address it ends on

Warning for "found" to "' . $baseUrl . '/302"
result: HTTP status: 302, redirected to /200; update the link to the address it ends on
';
            self::assertResult($dir->path, 1, $expected);
        } finally {
            $serverProcess->stop(0);
        }
    }

    /**
     * Warnings alone never fail the check, so a run is green when the only findings are a host
     * that is down and a link that has moved.
     *
     * @throws Exception
     */
    public function testWarningsAloneLeaveTheCheckPassing(): void
    {
        [$serverProcess, $baseUrl] = $this->startLocalStatusServer();

        try {
            $dir              = TempDir::create('linksCheckerWarningsOnly');
            $this->tempDirs[] = $dir;
            $dir->write(
                self::README_FILE,
                '[down](' . $baseUrl . "/502)\n\n[moved](" . $baseUrl . "/301)\n",
            );

            \Safe\ob_start();
            $exit   = LinksChecker::main($dir->path);
            $output = \Safe\ob_get_clean();

            self::assertSame(0, $exit);
            self::assertStringContainsString('Warning for "down"', $output);
            self::assertStringContainsString('Warning for "moved"', $output);
            self::assertStringNotContainsString('Bad link', $output);
        } finally {
            $serverProcess->stop(0);
        }
    }

    /**
     * What one run found is not carried into the next: the same broken link fails both.
     *
     * @throws Exception
     */
    public function testASecondRunInTheSameProcessReportsTheLinkAgain(): void
    {
        [$serverProcess, $baseUrl] = $this->startLocalStatusServer();

        try {
            $dir              = TempDir::create('linksCheckerTwice');
            $this->tempDirs[] = $dir;
            $dir->write(self::README_FILE, '[gone](' . $baseUrl . "/404)\n");

            $runs = [];
            foreach ([1, 2] as $run) {
                \Safe\ob_start();
                $exit       = LinksChecker::main($dir->path);
                $runs[$run] = [$exit, str_contains(\Safe\ob_get_clean(), 'Bad link for "gone"')];
            }

            self::assertSame([1 => [1, true], 2 => [1, true]], $runs);
        } finally {
            $serverProcess->stop(0);
        }
    }

    /**
     * The paths a project names are checked as README.md and docs/ are, a file or a directory.
     *
     * @throws Exception
     */
    public function testExtraPathsAreCheckedToo(): void
    {
        $dir              = TempDir::create('linksCheckerExtraPaths');
        $this->tempDirs[] = $dir;
        $dir->write(self::README_FILE, "# Readme\n");
        $dir->write('AGENTS.md', "[file](missing-from-file.md)\n");
        $dir->write('notes/deep/page.md', "[dir](missing-from-directory.md)\n");
        $dir->write('notes/JOURNAL/day.md', "[old](missing-from-journal.md)\n");

        \Safe\ob_start();
        $exit   = LinksChecker::main($dir->path, 'AGENTS.md', self::NOTES);
        $output = \Safe\ob_get_clean();

        self::assertSame(1, $exit);
        self::assertStringContainsString('missing-from-file.md', $output);
        self::assertStringContainsString('missing-from-directory.md', $output);
        self::assertStringNotContainsString('missing-from-journal.md', $output, 'a journal is append-only');
    }

    /**
     * A named path that is not there is reported, never passed over.
     *
     * @throws Exception
     */
    public function testAnExtraPathThatDoesNotExistFails(): void
    {
        $dir              = TempDir::create('linksCheckerNoSuchPath');
        $this->tempDirs[] = $dir;
        $dir->write(self::README_FILE, "# Readme\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('gone.md');

        LinksChecker::main($dir->path, 'gone.md');
    }

    /**
     * A host that cannot be reached at all is a warning too: the network, not the page, may be
     * what is down.
     *
     * @throws Exception
     */
    public function testAnUnreachableHostWarnsAndDoesNotFail(): void
    {
        $probe = \Safe\stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $name  = \Safe\stream_socket_get_name($probe, false);
        $port  = (int)substr($name, (int)strrpos($name, ':') + 1);
        \Safe\fclose($probe);

        $dir              = TempDir::create('linksCheckerUnreachable');
        $this->tempDirs[] = $dir;
        $dir->write(self::README_FILE, '[nobody home](http://127.0.0.1:' . $port . "/page)\n");

        \Safe\ob_start();
        $exit   = LinksChecker::main($dir->path);
        $output = \Safe\ob_get_clean();

        self::assertSame(0, $exit);
        self::assertStringContainsString('Warning for "nobody home" to "http://127.0.0.1:' . $port . '/page"', $output);
        self::assertStringContainsString('is not treated as a broken link', $output);
        self::assertStringNotContainsString('Bad link', $output);
    }

    /**
     * GitHub-owned hosts cannot be verified anonymously (private repos return
     * 404, indistinguishable from a genuine miss). With no token available the
     * checker must SKIP them — never fail — and emit a clear notice. This runs
     * fully offline: the skip happens before any HTTP request is made.
     *
     * @throws Exception
     */
    public function testGithubLinksAreSkippedWithoutToken(): void
    {
        $originalGhToken     = getenv(self::GH_TOKEN_VAR);
        $originalGithubToken = getenv(self::GITHUB_TOKEN_VAR);
        \Safe\putenv(self::GH_TOKEN_VAR);
        \Safe\putenv(self::GITHUB_TOKEN_VAR);

        try {
            $pathToProject    = __DIR__ . '/../../assets/linksChecker/projectWithGithubLink';
            $expectedExitCode = 0;
            $expectedOutput   = '
/README.md
----------

Skipped link check for "private repo" to "https://github.com/BallicomDev/ballicom-accountsiq"
reason: GitHub URLs cannot be verified anonymously'
                . ' (private repos return 404); set GH_TOKEN or GITHUB_TOKEN to enable checking.

Skipped link check for "raw file" to'
                . ' "https://raw.githubusercontent.com/BallicomDev/ballicom-accountsiq/main/README.md"
reason: GitHub URLs cannot be verified anonymously'
                . ' (private repos return 404); set GH_TOKEN or GITHUB_TOKEN to enable checking.
';
            self::assertResult($pathToProject, $expectedExitCode, $expectedOutput);
        } finally {
            $this->restoreEnv(self::GH_TOKEN_VAR, $originalGhToken);
            $this->restoreEnv(self::GITHUB_TOKEN_VAR, $originalGithubToken);
        }
    }

    /**
     * The project root is stripped from a docs file's directory to resolve a relative link, and a
     * root holding a regex metacharacter must be matched literally: `a+b` as a pattern does not
     * match the path `a+b`, so every relative link under docs/ was reported as broken.
     *
     * @throws Exception
     */
    public function testARelativeLinkResolvesUnderAProjectRootHoldingARegexMetacharacter(): void
    {
        $dir              = TempDir::create('linksCheckerMetacharacter');
        $this->tempDirs[] = $dir;
        $projectDir       = $dir->path . '/project+one (copy)';
        \Safe\mkdir($projectDir . '/docs', 0o755, true);
        \Safe\file_put_contents($projectDir . self::README, "[guide](docs/guide.md)\n");
        \Safe\file_put_contents($projectDir . '/docs/guide.md', "[other page](other.md)\n");
        \Safe\file_put_contents($projectDir . '/docs/other.md', "nothing to link\n");

        $this->assertResult($projectDir, 0, '');
    }

    /**
     * A docs file whose real path cannot be resolved is named as skipped, and the rest is
     * still checked (#241).
     *
     * @throws Exception
     */
    public function testADanglingSymlinkIsNamedAsSkippedAndTheRestStillChecked(): void
    {
        $dir              = TempDir::create('linksCheckerDangling');
        $this->tempDirs[] = $dir;
        $dir->write(self::README_FILE, "[guide](docs/guide.md)\n");
        $dir->write('docs/guide.md', self::BROKEN_LINK);
        \Safe\symlink('missing-target.md', $dir->path . '/docs/Gone.md');

        $this->assertResult($dir->path, 1, 'Markdown links skipped docs/Gone.md: its real path cannot be resolved (a symlink whose target does not exist), so it was not checked

/docs/guide.md
--------------

Bad link for "gone" to "nothere.md"
');
    }

    /**
     * @throws Exception
     */
    public function testALinkedDirectoryInsideAnExtraPathIsCheckedAndALoopEnds(): void
    {
        $dir              = TempDir::create('linksCheckerLinked');
        $this->tempDirs[] = $dir;
        $dir->write(self::README_FILE, self::FINE);
        $dir->write('elsewhere/page.md', self::BROKEN_LINK);
        $dir->write('notes/index.md', self::FINE);
        \Safe\symlink('../elsewhere', $dir->path . '/notes/linked');
        \Safe\symlink('.', $dir->path . '/notes/self');

        \Safe\ob_start();
        $exitCode = LinksChecker::main($dir->path, self::NOTES);
        $output   = \Safe\ob_get_clean();

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Bad link for "gone" to "nothere.md"', $output);
    }

    /**
     * A link into a journal is not followed, whichever side of it is read first, and it does not
     * hide the directory it shares with one.
     *
     * @throws Exception
     */
    public function testLinksAroundAJournalNeitherHideNorExposeFiles(): void
    {
        $dir              = TempDir::create('linksCheckerJournal');
        $this->tempDirs[] = $dir;
        $dir->write(self::README_FILE, self::FINE);
        $dir->write('notes/JOURNAL/day.md', "[gone](journal-only.md)\n");
        $dir->write('notes/guides/page.md', self::BROKEN_LINK);
        \Safe\symlink('JOURNAL', $dir->path . '/notes/A-archive');
        \Safe\symlink('../guides', $dir->path . '/notes/JOURNAL/ref');

        \Safe\ob_start();
        $exitCode = LinksChecker::main($dir->path, self::NOTES);
        $output   = \Safe\ob_get_clean();

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('to "nothere.md"', $output);
        self::assertStringNotContainsString('journal-only.md', $output);
    }

    /**
     * @throws Exception
     */
    protected function assertResult(string $pathToProject, int $expectedExitCode, string $expectedOutput): void
    {
        \Safe\ob_start();
        $actualExitCode = LinksChecker::main($pathToProject);
        $actualOutput   = \Safe\ob_get_clean();
        echo $actualOutput;
        self::assertSame($expectedOutput, $actualOutput);
        self::assertSame($expectedExitCode, $actualExitCode);
    }

    /**
     * Start PHP's built-in web server on a free localhost port, serving
     * arbitrary status codes via tests/assets/linksChecker/statusRouter.php.
     *
     * @return array{Process, string} the server process and base URL
     */
    private function startLocalStatusServer(): array
    {
        $router = \Safe\realpath(__DIR__ . '/../../assets/linksChecker/statusRouter.php');

        // Bind port 0 to let the OS pick a free port, then release it for the
        // server (a tiny reuse race, acceptable in a test on localhost).
        $probe = \Safe\stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $name  = \Safe\stream_socket_get_name($probe, false);
        $port  = (int)substr($name, (int)strrpos($name, ':') + 1);
        \Safe\fclose($probe);

        // Held in a property, so tearDown() stops the server whatever fails: an orphan keeps
        // phpunit's output pipe open and hangs the surrounding qa run.
        $this->server = new Process([PHP_BINARY, '-d', 'display_errors=stderr', '-S', '127.0.0.1:' . $port, $router]);
        $this->server->disableOutput();
        $this->server->start();

        $baseUrl   = 'http://127.0.0.1:' . $port;
        $deadline  = microtime(true) + 10.0;
        $lastError = 'no attempt made';
        while (microtime(true) < $deadline) {
            try {
                @\Safe\get_headers($baseUrl . '/200');

                return [$this->server, $baseUrl];
            } catch (Throwable $e) {
                $lastError = $e->getMessage();
                usleep(50_000);
            }
        }

        self::fail('Local status server failed to start on ' . $baseUrl . ': ' . $lastError);
    }

    /**
     * Build a throwaway project fixture whose README points at the local
     * status server (the fixture cannot be static — the port is dynamic).
     */
    private function createProjectWithNonFileLinks(string $baseUrl): string
    {
        $dir              = TempDir::create('linksCheckerNonFile');
        $this->tempDirs[] = $dir;
        $projectDir       = $dir->path;

        \Safe\file_put_contents(
            $projectDir . self::README,
            "contains links to external resource and in page links\n\n"
            . '[valid link](' . $baseUrl . "/200)\n\n"
            . '[invalid link](' . $baseUrl . "/404);\n\n"
            . "[ignored in page link](#link-target-not-validated)\n",
        );

        return $projectDir;
    }

    /**
     * @throws Exception
     */
    private function restoreEnv(string $name, string|false $original): void
    {
        if (false === $original) {
            \Safe\putenv($name);

            return;
        }

        \Safe\putenv($name . '=' . $original);
    }
}
