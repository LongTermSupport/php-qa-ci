<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane;

use LTS\PHPQA\Filesystem\UnresolvablePath;
use LTS\PHPQA\PHPStan\Rules\RuleIdentifierInterface;
use LTS\PHPQA\Pipeline\Config\Dto\QaConfigDto;
use LTS\PHPQA\Pipeline\Config\IgnoredPaths;
use LTS\PHPQA\Pipeline\Lane\AnalysedPaths\AnalysedPathsAudit;
use LTS\PHPQA\Pipeline\Lane\AnalysedPaths\Dto\AnalysedPathsVerdictDto;
use LTS\PHPQA\Pipeline\Lane\Git\GitRepository;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto;
use LTS\PHPQA\Pipeline\Tool\Dto\ToolResultDto;
use LTS\PHPQA\Pipeline\Tool\ToolContext;
use LTS\PHPQA\Pipeline\Tool\ToolInterface;

/**
 * Every PHP file in the project is analysed, or declared unanalysed with a
 * reason, and no tracked symlink dangles: a link with no target is a project file no lane can
 * read, which each of them would otherwise skip with a line or nothing. PHPStan, Rector, PHP-CS-Fixer and the lint lanes read only the
 * checked paths, so PHP outside them escapes every rule without a word: no
 * rule can report a file it is never shown. This lane is the one place that
 * looks at the whole project, through git, and asks the question.
 *
 * Its own lane, not an assertion inside phpstan: the input (the project's file
 * list and its path configuration) and the mechanism (accounting for files
 * against paths) are not static analysis, the checked paths it audits feed
 * every scanning lane rather than PHPStan alone, and it has to run in a quick
 * run and in seconds, where phpstan is gated off and takes minutes.
 *
 * @internal
 */
final readonly class AnalysedPathsTool implements ToolInterface
{
    public const string IDENTIFIER = RuleIdentifierInterface::PREFIX . '.analysedPaths';

    private const string GIT = 'git';

    private const string PHP_EXTENSION = '.php';

    private const string PROJECT_CONFIG = 'qaConfig/qa.php';

    private const string SEPARATOR = '/';

    public function __construct(private ProjectFilesInterface $files = new GitProjectFiles())
    {
    }

    public function name(): string
    {
        return 'analysedPaths';
    }

    public function identifier(): string
    {
        return self::IDENTIFIER;
    }

    public function run(ToolContext $context): ToolResultDto
    {
        $config = $context->config;
        if (null !== $config->specifiedPath) {
            return ToolResultDto::skipped('a run narrowed with -p analyses that path alone, so the rest of the project would all read as unanalysed');
        }

        $root       = rtrim($config->paths->projectRoot, self::SEPARATOR);
        $repository = new GitRepository()->enclosing($root);
        $files      = $this->files->files($context);
        if (null === $files) {
            return $this->unlisted($context, $repository, $root);
        }

        $dangling = $this->trackedDanglingLinks($context);
        if (null !== $repository) {
            $unreadable = [];
            array_push($files, ...$this->submoduleFiles($context, $repository, $unreadable));
            if ([] !== $unreadable) {
                return $this->unlisted($context, $repository, ...$unreadable);
            }
        }

        $phpFiles = array_values(array_filter(
            $files,
            static fn (string $file): bool => str_ends_with($file, self::PHP_EXTENSION),
        ));

        $analysed      = $this->analysedPaths($config);
        $verdict       = new AnalysedPathsAudit($analysed, $config->pathsToIgnore, $config->unanalysedPaths)->audit(...$phpFiles);
        $staleIgnored  = $this->staleIgnoredPaths($context);
        if ($verdict->passes() && [] === $staleIgnored && [] === $dangling) {
            $this->reportPass($context, $verdict, ...$analysed);

            return ToolResultDto::passed();
        }

        $this->reportUnclassified($context, $verdict, ...$analysed);
        $this->reportStale($context, ...$verdict->stale);
        $this->reportContradicted($context, $verdict);
        $this->reportStaleIgnored($context, ...$staleIgnored);
        $this->reportDangling($context, ...$dangling);
        $context->writeIdentifier(self::IDENTIFIER);

        return ToolResultDto::failed('PHP that is neither analysed nor declared unanalysed, a declaration that does not hold, or a tracked symlink with no target');
    }

    /**
     * The tracked symlinks whose target does not exist, outside `vendor/` and the ignored paths.
     * An untracked one is the checkout's own affair and each lane skips it by name.
     *
     * @return list<string> project-relative
     */
    private function trackedDanglingLinks(ToolContext $context): array
    {
        $root    = rtrim($context->config->paths->projectRoot, self::SEPARATOR) . self::SEPARATOR;
        $listing = $context->processes->run(new ProcessSpecDto(
            [self::GIT, 'ls-files', '-z', '--cached', '--recurse-submodules'],
            $context->config->paths->projectRoot,
            streamOutput: false,
        ));
        if (!$listing->succeeded()) {
            return [];
        }

        $ignored = IgnoredPaths::of($context->config);

        return array_values(array_filter(
            explode("\0", $listing->output),
            fn (string $file): bool => '' !== $file
                && !$this->isThirdParty($root, $file)
                && UnresolvablePath::is($root . $file)
                && !$ignored->contains($root . $file),
        ));
    }

    private function reportDangling(ToolContext $context, string ...$dangling): void
    {
        foreach ($dangling as $link) {
            $context->writeln(\sprintf(
                '%s is a tracked symlink whose target does not exist, so no lane can check it: restore the target or remove the link.',
                $link,
            ));
        }
    }

    /**
     * The withIgnoredPaths() entries naming a path where nothing exists. Such
     * an exclusion outlived what it excluded, and would hide whatever is added
     * there later from every scanning lane. A missing path that git ignores is
     * not stale: it is a generated file a fresh checkout lacks until a run
     * writes it, and the verdict must not depend on whether that has happened.
     *
     * @return list<string> as the project declared them
     */
    private function staleIgnoredPaths(ToolContext $context): array
    {
        $root = rtrim($context->config->paths->projectRoot, self::SEPARATOR);

        return array_values(array_filter(
            $context->config->pathsToIgnore,
            fn (string $path): bool => !$this->isThere($root . self::SEPARATOR . ltrim($path, self::SEPARATOR))
                && !$this->gitIgnores($context, $path),
        ));
    }

    /** A dangling symlink is there to be ignored, though it names nothing. */
    private function isThere(string $path): bool
    {
        return file_exists($path) || is_link(rtrim($path, self::SEPARATOR));
    }

    /**
     * Whether a file is in the `vendor/` of the project or of a checked-out submodule.
     */
    private function isThirdParty(string $root, string $file): bool
    {
        $segments = explode(self::SEPARATOR, $file);
        foreach (array_keys($segments, 'vendor', true) as $at) {
            $owner = implode(self::SEPARATOR, \array_slice($segments, 0, $at));
            if ('' === $owner || file_exists($root . $owner . '/.git')) {
                return true;
            }
        }

        return false;
    }

    /** Whether git's own ignore rules cover the path, asked of git rather than guessed from patterns. */
    private function gitIgnores(ToolContext $context, string $path): bool
    {
        $relative = ltrim($path, self::SEPARATOR);
        if (str_starts_with($relative, './')) {
            $relative = substr($relative, 2);
        }

        return $context->processes->run(new ProcessSpecDto(
            [self::GIT, 'check-ignore', '--quiet', '--no-index', '--', $relative],
            $context->config->paths->projectRoot,
            streamOutput: false,
        ))->succeeded();
    }

    private function reportStaleIgnored(ToolContext $context, string ...$stale): void
    {
        foreach ($stale as $path) {
            $context->writeln(\sprintf(
                "withIgnoredPaths('%s') names a path where nothing exists: remove it, or it would hide whatever is added there later from every scanning lane.",
                $path,
            ));
        }
    }

    /**
     * What to say when git does not list a directory. With no repository there is nothing to
     * account for; a repository git will not read (another user's checkout, say) leaves the
     * question open.
     */
    private function unlisted(ToolContext $context, ?string $repository, string ...$directories): ToolResultDto
    {
        if (null === $repository) {
            return ToolResultDto::skipped('the project is not a git work tree, so there is no file list to account for');
        }

        foreach ($directories as $directory) {
            $context->writeln(\sprintf('git cannot list the files of %s, so no PHP in it is accounted for:', $directory));
            $context->writeln(trim($this->listing($context, $directory)->output));
        }

        $context->writeIdentifier(self::IDENTIFIER);

        return ToolResultDto::failed('git could not list the project files');
    }

    private function listing(ToolContext $context, string $directory): ProcessResultDto
    {
        return $context->processes->run(new ProcessSpecDto(
            [self::GIT, 'ls-files', '-z', '--cached', '--others', '--exclude-standard'],
            $directory,
            streamOutput: false,
        ));
    }

    /**
     * The files of each checked-out submodule inside the project, which git lists as one
     * entry: asked of git in the submodule, so its own ignore rules apply. A submodule's
     * `vendor/` is third-party code, as the project's is.
     *
     * @param list<string> $unreadable receives each submodule directory git will not list
     *
     * @return list<string> project-relative
     */
    private function submoduleFiles(ToolContext $context, string $repository, array &$unreadable): array
    {
        $manifest = $repository . self::SEPARATOR . '.gitmodules';
        if (!is_file($manifest)) {
            return [];
        }

        $root  = rtrim($context->config->paths->projectRoot, self::SEPARATOR) . self::SEPARATOR;
        $files = [];
        foreach (explode("\n", \Safe\file_get_contents($manifest)) as $line) {
            [$key, $value] = [...explode('=', $line, 2), ''];
            $directory     = $repository . self::SEPARATOR . trim($value);
            if ('path' !== trim($key) || !str_starts_with($directory, $root) || !file_exists($directory . self::SEPARATOR . '.git')) {
                continue;
            }

            $listing = $this->listing($context, $directory);
            if (!$listing->succeeded()) {
                $unreadable[] = $directory;

                continue;
            }

            foreach (explode("\0", $listing->output) as $file) {
                $path = $directory . self::SEPARATOR . $file;
                if (!str_starts_with($path, $directory . '/vendor/') && is_file($path)) {
                    $files[] = substr($path, \strlen($root));
                }
            }

            array_push($files, ...$this->submoduleFiles($context, $directory, $unreadable));
        }

        return $files;
    }

    /**
     * The checked paths, project-relative; one outside the project accounts
     * for none of its files and is dropped.
     *
     * @return list<string>
     */
    private function analysedPaths(QaConfigDto $config): array
    {
        $root     = $config->paths->projectRoot;
        $relative = [];
        foreach ($config->pathsToCheck as $path) {
            if ($path === $root) {
                $relative[] = '';
            } elseif (str_starts_with($path, $root . self::SEPARATOR)) {
                $relative[] = substr($path, \strlen($root) + 1);
            }
        }

        return $relative;
    }

    private function reportPass(ToolContext $context, AnalysedPathsVerdictDto $verdict, string ...$analysed): void
    {
        $context->writeln(\sprintf(
            '%d PHP file(s), every one under an analysed path (%s) or declared unanalysed',
            $verdict->phpFiles,
            $this->displayPaths(...$analysed),
        ));

        if ([] === $verdict->declaredInUse) {
            return;
        }

        $context->writeln('Declared unanalysed in ' . self::PROJECT_CONFIG . ':');
        foreach ($context->config->unanalysedPaths as $path => $reason) {
            $count = $verdict->declaredInUse[$path] ?? null;
            if (null !== $count) {
                $context->writeln(\sprintf('  %s (%d PHP file(s)): %s', $this->display($context, (string)$path), $count, $reason));
            }
        }
    }

    private function reportUnclassified(ToolContext $context, AnalysedPathsVerdictDto $verdict, string ...$analysed): void
    {
        if ([] === $verdict->unclassified) {
            return;
        }

        $context->writeln('PHP that no analysed path reaches and no declaration accounts for:');
        foreach ($verdict->unclassified as $unit => $count) {
            $path = rtrim((string)$unit, self::SEPARATOR);
            $context->writeln(\sprintf('  %s (%d PHP file(s))', $unit, $count));
            $context->writeln(\sprintf("      analyse it:   ->withCheckedPaths('%s')", $path));
            $context->writeln(\sprintf("      or declare:   ->withUnanalysedPath('%s', '<why this PHP is not analysed>')", $path));
        }

        $context->writeln('');
        $context->writeln(\sprintf(
            'PHPStan, Rector, PHP-CS-Fixer and the lint lanes read only the checked paths (%s), so no rule',
            $this->displayPaths(...$analysed),
        ));
        $context->writeln('has seen these files. Classify each in ' . self::PROJECT_CONFIG . ': analyse it, which is right for');
        $context->writeln('code you maintain, or declare it unanalysed with the reason, which every run prints.');
    }

    private function reportStale(ToolContext $context, string ...$stale): void
    {
        foreach ($stale as $path) {
            $context->writeln(\sprintf(
                "withUnanalysedPath('%s', ...) names a path with no PHP file: remove the declaration, or it would excuse PHP added there later unexamined.",
                $path,
            ));
        }
    }

    private function reportContradicted(ToolContext $context, AnalysedPathsVerdictDto $verdict): void
    {
        foreach ($verdict->contradicted as $path => $analysedBy) {
            $context->writeln(\sprintf(
                "withUnanalysedPath('%s', ...) names a path inside the checked path %s: it is analysed, so the declaration is false. Remove it.",
                $path,
                $this->displayPaths($analysedBy),
            ));
        }
    }

    /** A declared path as the reader knows it: a directory with a trailing slash. */
    private function display(ToolContext $context, string $path): string
    {
        return is_dir($context->config->paths->projectRoot . self::SEPARATOR . $path) ? $path . self::SEPARATOR : $path;
    }

    private function displayPaths(string ...$paths): string
    {
        return implode(', ', array_map(
            static fn (string $path): string => '' === $path ? 'the whole project' : $path . self::SEPARATOR,
            $paths,
        ));
    }
}
