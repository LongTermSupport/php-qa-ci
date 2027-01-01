<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane\BranchNamePolicy;

/**
 * What a GitHub Actions run says about its repository, from the event payload
 * the runner writes. It needs no credentials, which a checkout of a private
 * repository with persist-credentials off does not have for its remote.
 *
 * @internal
 */
final readonly class GitHubEvent
{
    /** @var array<string, string> */
    private array $environment;

    /** @param array<string, string>|null $environment null for this process's */
    public function __construct(?array $environment = null)
    {
        $this->environment = $environment ?? getenv();
    }

    /** The repository's default branch, or null outside a workflow run that says. */
    public function defaultBranch(): ?string
    {
        $file = $this->environment['GITHUB_EVENT_PATH'] ?? null;
        if (null === $file || !is_file($file)) {
            return null;
        }

        $payload    = \Safe\json_decode(\Safe\file_get_contents($file), true);
        $repository = \is_array($payload) ? $payload['repository']           ?? null : null;
        $branch     = \is_array($repository) ? $repository['default_branch'] ?? null : null;

        return \is_string($branch) && '' !== $branch ? $branch : null;
    }
}
