<?php

declare(strict_types=1);

namespace LTS\PHPQA\Changelog;

use LTS\PHPQA\Changelog\Exception\ChangelogHistoryException;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto;
use LTS\PHPQA\Pipeline\Process\ProcessRunnerInterface;

/**
 * The git history the changelog release and the changelog lane read, each a
 * quiet argv subprocess in the project root. A command that must succeed and
 * does not is a ChangelogHistoryException, never an empty answer: an empty
 * answer from a broken history would read as "nothing changed".
 *
 * @api
 */
final readonly class ChangelogGit
{
    /** The commit trailer that states a change needs no changelog entry. */
    public const string TRAILER_KEY = 'Changelog';

    /** The git subcommand that reads commits and their messages. */
    private const string LOG = 'log';

    /** The commit the checkout is on. */
    private const string HEAD = 'HEAD';

    /** The characters a line may hold and still be blank to git when it looks for a message's subject. */
    private const string BLANK = " \t\r";

    public function __construct(private ProcessRunnerInterface $processes, private string $projectRoot)
    {
    }

    /** @return list<string> */
    public function tags(): array
    {
        return $this->lines($this->required('tag', '--list')->stdout, "\n");
    }

    /**
     * The tags on HEAD's own history: a release made on another line is not one
     * this history has shipped.
     *
     * @return list<string>
     */
    public function mergedTags(): array
    {
        return $this->lines($this->required('tag', '--list', '--merged', self::HEAD)->stdout, "\n");
    }

    public function isShallow(): bool
    {
        $result = $this->git('rev-parse', '--is-shallow-repository');

        return $result->succeeded() && 'true' === trim($result->stdout);
    }

    public function resolves(string $ref): bool
    {
        return $this->git('rev-parse', '--verify', '--quiet', $ref . '^{commit}')->succeeded();
    }

    public function mergeBase(string $ref): ?string
    {
        $result = $this->git('merge-base', self::HEAD, $ref);
        $sha    = trim($result->stdout);

        return $result->succeeded() && '' !== $sha ? $sha : null;
    }

    /**
     * Every path that differs between $base and the working tree, committed or
     * not, plus untracked files: what a run here would ship if it were committed.
     * Both are named from the project root, which may be below the repository's.
     *
     * @return list<string>
     */
    public function changedFiles(string $base): array
    {
        $changed   = $this->lines($this->required('diff', '--relative', '--name-only', '-z', '--no-renames', $base, '--')->stdout, "\0");
        $untracked = $this->lines($this->required('ls-files', '-z', '--others', '--exclude-standard')->stdout, "\0");

        return array_values(array_unique([...$changed, ...$untracked]));
    }

    /** A project file's contents at a revision, or null when the file does not exist there. */
    public function fileAt(string $revision, string $path): ?string
    {
        $object = $revision . ':./' . $path;
        if (!$this->git('cat-file', '-e', $object)->succeeded()) {
            return null;
        }

        return $this->required('show', $object)->stdout;
    }

    /**
     * The newest commit reachable from HEAD that added or removed $text in
     * $path, or null when none did. Merge commits are not diffed, so for a
     * merged pull request this is the commit on the branch that wrote it.
     */
    public function commitChanging(string $text, string $path): ?string
    {
        $sha = trim($this->required(self::LOG, '-n1', '--format=%H', '-S' . $text, self::HEAD, '--', $path)->stdout);

        return '' === $sha ? null : $sha;
    }

    /**
     * The `Changelog:` trailer value of every commit in $base..HEAD that has one.
     *
     * @return list<string>
     */
    public function trailers(string $base): array
    {
        return $this->lines(
            $this->required(self::LOG, '--format=%(trailers:key=' . self::TRAILER_KEY . ',valueonly)', $base . '..HEAD')->stdout,
            "\n",
        );
    }

    /**
     * Every commit in $base..HEAD: its sha, its body and the `Changelog`
     * trailers git reads from it, unfolded, one per line. The body is the
     * whole message less its subject, which is its first line with text (git
     * skips the blank lines a hand-built commit can begin with): the rest of the
     * first paragraph is kept, since a line there is no trailer either.
     *
     * @return list<array{commit: string, body: string, trailers: string}>
     */
    public function messages(string $base): array
    {
        $output = $this->required(self::LOG, '-z', '--format=%H%x00%B%x00%(trailers:key=' . self::TRAILER_KEY . ',unfold)', $base . '..HEAD')->stdout;
        if ('' === $output) {
            return [];
        }

        $fields = explode("\0", $output);
        if ('' !== array_pop($fields) || 0 !== \count($fields) % 3) {
            throw new ChangelogHistoryException(\sprintf('the commit messages of %s..HEAD could not be split into commits; git printed %d NUL-separated fields', $base, \count($fields)));
        }

        $messages = [];
        foreach (array_chunk($fields, 3) as [$commit, $message, $trailers]) {
            $message    = $this->withoutLeadingBlankLines($message);
            $subjectEnd = strpos($message, "\n");
            $body       = false === $subjectEnd ? '' : substr($message, $subjectEnd + 1);
            $messages[] = ['commit' => $commit, 'body' => $body, 'trailers' => $trailers];
        }

        return $messages;
    }

    /** The message from its first line with text: git skips the lines before a subject that are empty or only spaces, tabs and carriage returns (not the vertical tab or NUL that trim() strips by default). */
    private function withoutLeadingBlankLines(string $message): string
    {
        while (false !== ($end = strpos($message, "\n")) && '' === trim(substr($message, 0, $end), self::BLANK)) {
            $message = substr($message, $end + 1);
        }

        return $message;
    }

    /**
     * @param non-empty-string $separator
     *
     * @return list<string> the non-empty, trimmed parts
     */
    private function lines(string $output, string $separator): array
    {
        return array_values(array_filter(
            array_map(trim(...), explode($separator, $output)),
            static fn (string $line): bool => '' !== $line,
        ));
    }

    private function required(string ...$args): ProcessResultDto
    {
        $result = $this->git(...$args);
        if (!$result->succeeded()) {
            throw new ChangelogHistoryException(\sprintf(
                '`git %s` failed (%s): %s',
                implode(' ', $args),
                $result->describeExit(),
                trim($result->output),
            ));
        }

        return $result;
    }

    private function git(string ...$args): ProcessResultDto
    {
        return $this->processes->run(new ProcessSpecDto(['git', ...array_values($args)], $this->projectRoot, streamOutput: false));
    }
}
