<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane\BranchNamePolicy;

use LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\Dto\DefaultBranchDto;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto;
use LTS\PHPQA\Pipeline\Process\ProcessRunnerInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

/**
 * The git probes the policy needs, each a quiet subprocess: whether the
 * project is a work tree, the current branch, where origin points, and the
 * repository's default branch (asked of origin, else read from origin/HEAD).
 *
 * @internal
 */
final readonly class GitBranches
{
    private const string HEAD = 'HEAD';

    private const string ORIGIN = 'origin';

    private const string LOCAL_PREFIX = 'refs/remotes/origin/';

    private const float REMOTE_TIMEOUT_SECONDS = 15.0;

    public function __construct(private ProcessRunnerInterface $processes, private string $projectRoot)
    {
    }

    public function isWorkTree(): bool
    {
        if (is_dir($this->projectRoot . '/.git')) {
            return true;
        }

        return $this->workTreeProbe()->succeeded();
    }

    /** git's answer to whether this is a work tree; it fails outside one and where git will not read one. */
    public function workTreeProbe(): ProcessResultDto
    {
        return $this->git('rev-parse', '--is-inside-work-tree');
    }

    /** The current branch, or null when detached. */
    public function currentBranch(): ?string
    {
        $result = $this->git('rev-parse', '--abbrev-ref', self::HEAD);
        $branch = trim($result->output);
        if (!$result->succeeded() || '' === $branch || self::HEAD === $branch) {
            return null;
        }

        return $branch;
    }

    /** Where origin points, or null when there is no origin. */
    public function originUrl(): ?string
    {
        $result = $this->git('remote', 'get-url', self::ORIGIN);

        return $result->succeeded() ? trim($result->output) : null;
    }

    /** The repository's default branch, or null when neither probe can say. */
    public function defaultBranch(): ?string
    {
        return $this->defaultBranchAnswer()?->name;
    }

    /**
     * The default branch and what answered. origin is asked first, because a
     * clone's origin/HEAD is set once and no fetch updates it; that local ref
     * answers only when origin cannot.
     */
    public function defaultBranchAnswer(): ?DefaultBranchDto
    {
        $remote = $this->askOrigin();
        if (null !== $remote) {
            return new DefaultBranchDto($remote, self::ORIGIN);
        }

        $local = $this->git('symbolic-ref', self::LOCAL_PREFIX . self::HEAD);
        $ref   = trim($local->output);
        if (!$local->succeeded() || !str_starts_with($ref, self::LOCAL_PREFIX)) {
            return null;
        }

        return new DefaultBranchDto(
            substr($ref, \strlen(self::LOCAL_PREFIX)),
            'the local origin/HEAD, which may be stale: origin could not be asked',
        );
    }

    /** The branch origin's HEAD names, or null when origin does not say in time. */
    private function askOrigin(): ?string
    {
        try {
            $remote = $this->processes->run(new ProcessSpecDto(
                ['git', 'ls-remote', '--symref', self::ORIGIN, self::HEAD],
                $this->projectRoot,
                ['GIT_TERMINAL_PROMPT' => '0'],
                self::REMOTE_TIMEOUT_SECONDS,
                streamOutput: false,
                callerHandlesTimeout: true,
            ));
        } catch (ProcessTimedOutException $processTimedOutException) {
            // No answer in time is the same as no remote: the local ref answers,
            // and the caller prints that it did.
            unset($processTimedOutException);

            return null;
        }

        if (!$remote->succeeded()) {
            return null;
        }

        foreach (explode("\n", $remote->output) as $line) {
            if (1 === \Safe\preg_match('/^ref:\s+refs\/heads\/(\S+)/', trim($line), $matches) && isset($matches[1])) {
                return $matches[1];
            }
        }

        return null;
    }

    private function git(string ...$args): ProcessResultDto
    {
        return $this->processes->run(new ProcessSpecDto(['git', ...array_values($args)], $this->projectRoot, streamOutput: false));
    }
}
