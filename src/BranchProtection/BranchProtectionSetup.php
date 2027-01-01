<?php

declare(strict_types=1);

namespace LTS\PHPQA\BranchProtection;

use LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto;
use LTS\PHPQA\Pipeline\Process\ProcessRunnerInterface;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Protects a branch on GitHub, through `gh`.
 *
 * A branch with no protection is given the whole policy. A protected one is only
 * ever added to: the required status checks it lacks and, with `--harden`, the
 * two hardening settings that are off. Each goes through the endpoint for that
 * one setting, so nothing else on the branch or the repository is written.
 *
 * CONTEXTS are the job names of the pipeline template
 * (templates/github-actions/php-qa-ci.yml), which are the check names GitHub
 * reports. A required check no job produces blocks every merge;
 * RequiredStatusChecksAreProducedTest holds the list to the workflows.
 *
 * @internal
 */
final readonly class BranchProtectionSetup
{
    public const array CONTEXTS = ['QA Pipeline', 'QA Pipeline on arm64'];

    private const array MERGE_SETTINGS = ['delete_branch_on_merge=true', 'allow_squash_merge=false', 'allow_merge_commit=true', 'allow_rebase_merge=false'];

    private const string USAGE = 'Usage: setup-branch-protection.bash [--harden] [--branch <name>] [--no-arm64]';

    private const string CHECKS = 'required_status_checks';

    private const string ADMINS = 'enforce_admins';

    private const string SIGNATURES = 'required_signatures';

    public function __construct(
        private ProcessRunnerInterface $processes,
        private OutputInterface $output,
        private string $directory,
    ) {
    }

    /** @return int 0 when the branch is protected as asked, 1 otherwise */
    public function run(string ...$arguments): int
    {
        $harden = false;
        $arm64  = true;
        $branch = null;
        while ([] !== $arguments) {
            $argument = array_shift($arguments);
            if ('--harden' === $argument) {
                $harden = true;
            } elseif ('--no-arm64' === $argument) {
                $arm64 = false;
            } elseif ('--branch' === $argument && [] !== $arguments) {
                $branch = array_shift($arguments);
            } else {
                $this->output->writeln(self::USAGE);

                return 1;
            }
        }

        $view = $this->gh('repo', 'view', '--json', 'nameWithOwner,defaultBranchRef');
        if (!$view->succeeded()) {
            return $this->failed('Could not identify the GitHub repository', $view);
        }

        $repository = $this->decode($view->stdout);
        $name       = $repository['nameWithOwner']                                                                 ?? null;
        $default    = \is_array($repository['defaultBranchRef'] ?? null) ? $repository['defaultBranchRef']['name'] ?? null : null;
        $branch ??= $default;
        if (!\is_string($name) || !\is_string($branch)) {
            return $this->failed('gh did not name the repository and its branch', $view);
        }

        $contexts = $arm64 ? self::CONTEXTS : [self::CONTEXTS[0]];
        $path     = 'repos/' . $name . '/branches/' . rawurlencode($branch) . '/protection';
        $current  = $this->api($path);
        if ($current->succeeded()) {
            return $this->addTo($path, $this->decode($current->stdout), $harden, ...$contexts);
        }

        // Only this answer means there is nothing to overwrite.
        if (!str_contains($current->output, 'Branch not protected')) {
            return $this->failed('Could not read the branch protection', $current);
        }

        // The merge settings belong to the repository, so only protecting its default branch sets them.
        return $this->protect($path, $branch === $default ? $name : null, $harden, ...$contexts);
    }

    /** @param array<array-key, mixed> $current */
    private function addTo(string $path, array $current, bool $harden, string ...$contexts): int
    {
        $checks = $current[self::CHECKS] ?? null;
        if (!\is_array($checks)) {
            $this->output->writeln('Nothing was changed. The branch is protected but requires no status checks, and GitHub adds one only where checks are required.');
            $this->output->writeln('Turn on "Require status checks to pass before merging" for the branch, then run this again.');

            return 1;
        }

        $present = \is_array($checks['contexts'] ?? null) ? $checks['contexts'] : [];
        foreach (\is_array($checks['checks'] ?? null) ? $checks['checks'] : [] as $check) {
            $present[] = \is_array($check) ? $check['context'] ?? null : null;
        }

        $missing = array_values(array_filter($contexts, static fn (string $context): bool => !\in_array($context, $present, true)));
        if ([] === $missing) {
            $this->output->writeln('The branch already requires: ' . implode(', ', $contexts));
        } else {
            $fields = [];
            foreach ($missing as $context) {
                array_push($fields, '-f', 'contexts[]=' . $context);
            }

            $added = $this->post($path . '/' . self::CHECKS . '/contexts', ...$fields);
            if (!$added->succeeded()) {
                return $this->failed('Could not add the required status checks', $added);
            }

            $this->output->writeln('Added required status check(s): ' . implode(', ', $missing));
        }

        if ($harden) {
            foreach ([self::ADMINS, self::SIGNATURES] as $setting) {
                if (\is_array($current[$setting] ?? null) && true === ($current[$setting]['enabled'] ?? null)) {
                    continue;
                }

                if (1 === $this->turnOn($path, $setting)) {
                    return 1;
                }
            }
        }

        $this->output->writeln('Every other setting is left as it was.');

        return 0;
    }

    /** @param string|null $repository the repository whose merge settings to set, if any */
    private function protect(string $path, ?string $repository, bool $harden, string ...$contexts): int
    {
        $payload = \Safe\tempnam(sys_get_temp_dir(), 'protection');

        try {
            \Safe\file_put_contents($payload, \Safe\json_encode([
                self::CHECKS                       => ['strict' => true, 'contexts' => array_values($contexts)],
                self::ADMINS                       => $harden,
                'required_pull_request_reviews'    => ['dismiss_stale_reviews' => true, 'required_approving_review_count' => 1],
                'restrictions'                     => null,
                'allow_force_pushes'               => false,
                'allow_deletions'                  => false,
                'required_conversation_resolution' => true,
            ]));

            $applied = $this->send('PUT', $path, '--input', $payload);
        } finally {
            \Safe\unlink($payload);
        }

        if (!$applied->succeeded()) {
            return $this->failed('Could not protect the branch', $applied);
        }

        $this->output->writeln('Protected the branch, which had no protection.');
        // The protection payload has no field for signed commits.
        $signed = $harden ? $this->turnOn($path, self::SIGNATURES) : 0;
        // Set even when signing failed: a run on a protected branch never sets them.
        $merged = null === $repository ? 0 : $this->mergeCommitsOnly($repository);

        return max($signed, $merged);
    }

    /** A squash or rebase merge rewrites the commits, so git never sees the branch as merged. */
    private function mergeCommitsOnly(string $repository): int
    {
        $fields = [];
        foreach (self::MERGE_SETTINGS as $setting) {
            array_push($fields, '-F', $setting);
        }

        $changed = $this->send('PATCH', 'repos/' . $repository, ...$fields);
        if (!$changed->succeeded()) {
            $this->failed('The branch is protected, but the repository merge settings were not changed', $changed);
            // A run on a protected branch never writes them.
            $this->output->writeln('Set them by hand in the repository settings: ' . implode(', ', self::MERGE_SETTINGS));

            return 1;
        }

        $this->output->writeln('Set the repository to merge commits only, deleting merged branches.');

        return 0;
    }

    private function turnOn(string $path, string $setting): int
    {
        $result = $this->post($path . '/' . $setting);
        if (!$result->succeeded()) {
            return $this->failed('Could not turn on ' . $setting, $result);
        }

        $this->output->writeln('Turned on ' . $setting);

        return 0;
    }

    private function post(string $path, string ...$fields): ProcessResultDto
    {
        return $this->send('POST', $path, ...array_values($fields));
    }

    private function send(string $method, string $path, string ...$arguments): ProcessResultDto
    {
        return $this->api('--method', $method, $path, ...array_values($arguments));
    }

    private function api(string ...$arguments): ProcessResultDto
    {
        return $this->gh('api', ...array_values($arguments));
    }

    private function gh(string ...$arguments): ProcessResultDto
    {
        return $this->processes->run(new ProcessSpecDto(['gh', ...array_values($arguments)], $this->directory, streamOutput: false));
    }

    /** @return array<array-key, mixed> */
    private function decode(string $json): array
    {
        $decoded = \Safe\json_decode($json, true);
        if (!\is_array($decoded)) {
            throw new RuntimeException('gh answered with something other than a JSON object: ' . $json);
        }

        return $decoded;
    }

    private function failed(string $what, ProcessResultDto $result): int
    {
        $this->output->writeln($what . ' (' . $result->describeExit() . '):');
        $this->output->writeln(trim($result->output));

        return 1;
    }
}
