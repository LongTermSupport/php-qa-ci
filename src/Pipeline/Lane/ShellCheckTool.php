<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane;

use LTS\PHPQA\Pipeline\Config\ShellCheckBinary;
use LTS\PHPQA\Pipeline\Lane\Git\GitRepository;
use LTS\PHPQA\Pipeline\Lane\ShellCheck\CapturedPhpOutputScanner;
use LTS\PHPQA\Pipeline\Lane\ShellCheck\DaemonOwnedFiles;
use LTS\PHPQA\Pipeline\Lane\ShellCheck\ShellFileFinder;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto;
use LTS\PHPQA\Pipeline\Tool\Dto\ToolResultDto;
use LTS\PHPQA\Pipeline\Tool\ToolContext;
use LTS\PHPQA\Pipeline\Tool\ToolInterface;
use LTS\PHPQA\Pipeline\Tool\ToolOutcomeEnum;

/**
 * Lints the project's shell scripts with the ShellCheck build php-qa-ci ships,
 * so `bin/qa` covers the Bash around a PHP project rather than leaving it to a
 * separate CI job. A green local pipeline that is still a red branch is the
 * defect this lane exists to remove.
 *
 * The binary is vendored and pinned: a ShellCheck whose version depends on
 * what the host has installed is not the same check, so a mismatch against the
 * pin is a crash rather than a quiet difference in verdict.
 *
 * The lane also reads the same scripts, and the run scripts of the tracked
 * GitHub Actions workflows, for a check ShellCheck has no rule for: a command
 * substitution that captures PHP's output with its warnings on stdout
 * ({@see CapturedPhpOutputScanner}).
 *
 * @internal
 */
final readonly class ShellCheckTool implements ToolInterface
{
    /** The lane's stable identifier, printed on failure; owned by ShellCheckBinary. */
    public const string IDENTIFIER = ShellCheckBinary::IDENTIFIER;

    /** ShellCheck exits 1 for findings; anything above that is its own failure, not the code's. */
    private const int EXIT_FINDINGS = 1;

    /** One line where a command substitution captures PHP with its warnings on stdout: the file, then the line. */
    private const string CAPTURED_FINDING = "%s:%d: PHP's output is captured with its warnings on stdout";

    /** What to do about those lines, printed once after them. */
    private const string CAPTURED_GUIDANCE = 'The PHP CLI displays errors on stdout unless an ini says otherwise, so a warning or deprecation becomes part of the captured value. '
        . 'Pass -d display_errors=stderr to php, before the script (docs/tools/shellCheck.md#php-output-captured-by-a-command-substitution).';

    /** The run's one-line summary when such a line was found. */
    private const string CAPTURED_SUMMARY = "a command substitution captures PHP's output with its warnings on stdout";

    /** Printed when files were left out as third-party, so the skip is never silent. */
    private const string DAEMON_SKIPPED = '%d file(s) skipped: generated or installed by the Claude Code hooks daemon, which rewrites them on every upgrade';

    /**
     * @param string      $os      PHP_OS_FAMILY of the host the binary runs on
     * @param string|null $machine php_uname('m') of that host; this host's when null
     */
    public function __construct(
        private string $os = \PHP_OS_FAMILY,
        private ?string $machine = null,
    ) {
    }

    public function name(): string
    {
        return 'shellCheck';
    }

    public function identifier(): string
    {
        return self::IDENTIFIER;
    }

    public function run(ToolContext $context): ToolResultDto
    {
        $machine      = $this->machine ?? php_uname('m');
        $architecture = ShellCheckBinary::architectureFor($this->os, $machine);
        if (null === $architecture) {
            return $this->reportUnsupportedHost($context, $machine);
        }

        $paths    = $context->config->paths;
        $binary   = ShellCheckBinary::pathFor($paths->libraryRoot, $architecture);
        $pinned   = ShellCheckBinary::pinnedVersion($paths->libraryRoot);
        $unusable = ShellCheckBinary::ensureExecutable($binary);
        if (null !== $unusable || null === $pinned) {
            return $this->reportBrokenInstall($context, $architecture, $unusable ?? 'no pinned version recorded', $pinned);
        }

        $listing = $this->listTrackedFiles($context);
        if (!$listing->succeeded()) {
            return new GitRepository()->refusal($context, self::IDENTIFIER, 'no shell script was checked', $listing->output, 'git could not list the project files')
                ?? ToolResultDto::skipped('the project is not a git work tree, so there is no tracked file set to check');
        }

        $tracked = array_values(array_filter(
            explode("\0", $listing->output),
            static fn (string $name): bool => '' !== $name,
        ));

        $mismatch = $this->versionMismatch($context, $architecture, $binary, $pinned);
        if ($mismatch instanceof ToolResultDto) {
            return $mismatch;
        }

        $globs  = $context->config->shellCheckGlobs;
        $finder = new ShellFileFinder($paths->projectRoot);
        $found  = $finder->find($tracked, $globs, ...$context->config->pathsToIgnore);
        if ([] === $found && [] !== $globs && null === $context->config->specifiedPath) {
            return $this->reportEmptyGlobs($context, ...$globs);
        }

        $split = new DaemonOwnedFiles($paths->projectRoot)->partition(...$found);
        if ([] !== $split->skipped) {
            $context->writeln(\sprintf(self::DAEMON_SKIPPED, \count($split->skipped)));
        }

        $files     = $this->narrowToSpecifiedPath($context, ...$split->kept);
        $workflows = $this->narrowToSpecifiedPath($context, ...$finder->workflows($tracked, ...$context->config->pathsToIgnore));
        if ([] === $files && [] === $workflows) {
            $context->writeln('No shell files to check');

            return ToolResultDto::passed();
        }

        $checked = [] === $files ? ToolResultDto::passed() : $this->check($context, $binary, ...$files);
        if (ToolOutcomeEnum::Crashed === $checked->outcome) {
            return $checked;
        }

        $captured = $this->reportCapturedPhpOutput($context, new CapturedPhpOutputScanner(...$finder->phpScripts(...$tracked)), ...$files, ...$workflows);
        if ($checked->isSuccess() && !$captured) {
            return $checked;
        }

        $context->writeIdentifier(self::IDENTIFIER);

        $summaries = $checked->isSuccess() ? [] : [$checked->summary];
        if ($captured) {
            $summaries[] = self::CAPTURED_SUMMARY;
        }

        return ToolResultDto::failed(implode('; ', $summaries));
    }

    /**
     * Prints each line, in the shell files and the workflows, where a command substitution captures
     * PHP's output with its warnings on stdout; true when there is one.
     */
    private function reportCapturedPhpOutput(ToolContext $context, CapturedPhpOutputScanner $scanner, string ...$files): bool
    {
        $found = false;
        foreach ($files as $relative) {
            foreach ($scanner->scan(\Safe\file_get_contents($context->config->paths->projectRoot . '/' . $relative)) as $line) {
                $context->writeln(\sprintf(self::CAPTURED_FINDING, $relative, $line));
                $found = true;
            }
        }

        if ($found) {
            $context->writeln(self::CAPTURED_GUIDANCE);
        }

        return $found;
    }

    private function check(ToolContext $context, string $binary, string ...$files): ToolResultDto
    {
        $absolute = array_map(
            static fn (string $relative): string => $context->config->paths->projectRoot . '/' . $relative,
            array_values($files),
        );

        $result = $context->processes->run(new ProcessSpecDto(
            [$binary, '--severity=' . ShellCheckBinary::SEVERITY, '--', ...$absolute],
            $context->config->paths->projectRoot,
            streamOutput: false,
        ));

        if ($result->succeeded()) {
            $context->writeln(\sprintf('%d shell file(s) checked; no finding at severity %s or above', \count($absolute), ShellCheckBinary::SEVERITY));

            return ToolResultDto::passed();
        }

        $context->writeln($result->output);

        if (self::EXIT_FINDINGS !== $result->exitCode) {
            return ToolResultDto::crashed(\sprintf('ShellCheck crashed (%s)', $result->describeExit()));
        }

        return ToolResultDto::failed('ShellCheck reported findings');
    }

    /** git's answer to what is tracked: project-relative names, NUL-ended so none is quoted. */
    private function listTrackedFiles(ToolContext $context): ProcessResultDto
    {
        return $context->processes->run(new ProcessSpecDto(
            ['git', 'ls-files', '-z', '--cached'],
            $context->config->paths->projectRoot,
            streamOutput: false,
        ));
    }

    /** A crash when the committed binary is not the pinned release, otherwise null. */
    private function versionMismatch(ToolContext $context, string $architecture, string $binary, string $pinned): ?ToolResultDto
    {
        $result   = $this->probeVersion($context, $binary);
        $reported = ShellCheckBinary::reportedVersion($result->output);
        if ($result->succeeded() && $reported === $pinned) {
            return null;
        }

        $context->writeln(\sprintf(
            'The vendored ShellCheck reports %s but this checkout pins %s.',
            $reported ?? \sprintf('nothing readable (%s)', $result->describeExit()),
            $pinned,
        ));
        $context->writeln('One pinned build has to run in every environment, or QA and CI are not the same check.');
        $context->writeln('Restore it with:');
        $context->writeln('  ' . ShellCheckBinary::fetchCommand($context->config->paths->libraryRoot, $pinned, $architecture));
        $context->writeIdentifier(self::IDENTIFIER);

        return ToolResultDto::crashed('the vendored ShellCheck does not match the pinned release');
    }

    private function probeVersion(ToolContext $context, string $binary): ProcessResultDto
    {
        return $context->processes->run(new ProcessSpecDto(
            [$binary, '--version'],
            $context->config->paths->projectRoot,
            streamOutput: false,
        ));
    }

    /**
     * Upstream publishes a static Linux build for x86_64 and aarch64 only, and
     * exec'ing either anywhere else fails in a way that reads as a broken
     * install, so the host is named instead.
     */
    private function reportUnsupportedHost(ToolContext $context, string $machine): ToolResultDto
    {
        $context->writeln(\sprintf('The vendored ShellCheck has no build for this host (%s %s).', $this->os, $machine));
        $context->writeln(\sprintf('The lane runs on Linux with an x86_64 (%s) or aarch64 (%s) CPU.', ShellCheckBinary::ARCHITECTURE, ShellCheckBinary::ARCHITECTURE_AARCH64));
        $context->writeIdentifier(self::IDENTIFIER);

        return ToolResultDto::crashed('ShellCheck has no build for this host');
    }

    private function reportBrokenInstall(ToolContext $context, string $architecture, string $reason, ?string $pinned): ToolResultDto
    {
        $context->writeln(\sprintf('The vendored ShellCheck is not usable: %s', $reason));
        $context->writeln(\sprintf(
            'Expected: %s (%s)',
            ShellCheckBinary::pathFor($context->config->paths->libraryRoot, $architecture),
            $architecture,
        ));
        if (null !== $pinned) {
            $context->writeln('Restore it with:');
            $context->writeln('  ' . ShellCheckBinary::fetchCommand($context->config->paths->libraryRoot, $pinned, $architecture));
        }

        $context->writeIdentifier(self::IDENTIFIER);

        return ToolResultDto::crashed('the vendored ShellCheck binary or its version pin is missing');
    }

    private function reportEmptyGlobs(ToolContext $context, string ...$globs): ToolResultDto
    {
        $context->writeln('withShellCheckGlobs() names files this repository does not track:');
        foreach ($globs as $glob) {
            $context->writeln('  ' . $glob);
        }

        $context->writeln('');
        $context->writeln('A hand-written glob list that matches nothing is a broken configuration, not a clean');
        $context->writeln('result: the list exists so those files are checked. Correct it, or drop it and let the');
        $context->writeln('lane discover shell files by extension and shebang.');
        $context->writeIdentifier(self::IDENTIFIER);

        return ToolResultDto::crashed('every configured ShellCheck glob matched nothing');
    }

    /**
     * `-p` narrows the discovered set rather than replacing it: the shell
     * surface is still whatever the repository tracks, just the part under
     * the given path.
     *
     * @return list<string>
     */
    private function narrowToSpecifiedPath(ToolContext $context, string ...$found): array
    {
        $path = $context->config->specifiedPath;
        if (null === $path) {
            return array_values($found);
        }

        $prefix = rtrim($path, '/');

        return array_values(array_filter(
            $found,
            static fn (string $relative): bool => $relative === $prefix || str_starts_with($relative, $prefix . '/'),
        ));
    }
}
