<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane;

use FilesystemIterator;
use LTS\PHPQA\PHPStan\Rules\RuleIdentifierInterface;
use LTS\PHPQA\Pipeline\Config\Dto\QaConfigDto;
use LTS\PHPQA\Pipeline\Lane\AnalysedPaths\AnalysedPathsAudit;
use LTS\PHPQA\Pipeline\Lane\AnalysedPaths\Dto\AnalysedPathsVerdictDto;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto;
use LTS\PHPQA\Pipeline\Tool\Dto\ToolResultDto;
use LTS\PHPQA\Pipeline\Tool\ToolContext;
use LTS\PHPQA\Pipeline\Tool\ToolInterface;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every PHP file in the project is analysed, or declared unanalysed with a
 * reason. PHPStan, Rector, PHP-CS-Fixer and the lint lanes read only the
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

        $phpFiles = $this->phpFiles($context);
        if (null === $phpFiles) {
            return $this->unlisted($context);
        }

        $analysed      = $this->analysedPaths($config);
        $verdict       = new AnalysedPathsAudit($analysed, $config->pathsToIgnore, $config->unanalysedPaths)->audit(...$phpFiles);
        $staleIgnored  = $this->staleIgnoredPaths($context);
        if ($verdict->passes() && [] === $staleIgnored) {
            $this->reportPass($context, $verdict, ...$analysed);

            return ToolResultDto::passed();
        }

        $this->reportUnclassified($context, $verdict, ...$analysed);
        $this->reportStale($context, ...$verdict->stale);
        $this->reportContradicted($context, $verdict);
        $this->reportStaleIgnored($context, ...$staleIgnored);
        $context->writeIdentifier(self::IDENTIFIER);

        return ToolResultDto::failed('PHP that is neither analysed nor declared unanalysed, or a declaration that does not hold');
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
            fn (string $path): bool => !file_exists($root . self::SEPARATOR . ltrim($path, self::SEPARATOR))
                && !$this->gitIgnores($context, $path),
        ));
    }

    /** Whether git's own ignore rules cover the path, asked of git rather than guessed from patterns. */
    private function gitIgnores(ToolContext $context, string $path): bool
    {
        $relative = ltrim($path, self::SEPARATOR);
        if (str_starts_with($relative, './')) {
            $relative = substr($relative, 2);
        }

        return $context->processes->run(new ProcessSpecDto(
            ['git', 'check-ignore', '--quiet', '--no-index', '--', $relative],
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
     * The project's PHP files, tracked or untracked-but-not-ignored, that are
     * on disk; null when git cannot answer.
     *
     * @return list<string>|null
     */
    private function phpFiles(ToolContext $context): ?array
    {
        $files = $this->files->files($context);
        if (null === $files) {
            return null;
        }

        return array_values(array_filter(
            [...$files, ...$this->submoduleFiles($context->config->paths->projectRoot)],
            static fn (string $file): bool => str_ends_with($file, self::PHP_EXTENSION),
        ));
    }

    /**
     * What to say when git lists nothing. With no repository there is nothing to account for;
     * a repository git will not read (another user's checkout, say) leaves the question open.
     */
    private function unlisted(ToolContext $context): ToolResultDto
    {
        if (!$this->inRepository($context->config->paths->projectRoot)) {
            return ToolResultDto::skipped('the project is not a git work tree, so there is no file list to account for');
        }

        $answer = $context->processes->run(new ProcessSpecDto(
            ['git', 'rev-parse', '--is-inside-work-tree'],
            $context->config->paths->projectRoot,
            streamOutput: false,
        ))->output;

        $context->writeln('git cannot list the files of this repository, so no PHP in it is accounted for:');
        $context->writeln(trim($answer));
        $context->writeIdentifier(self::IDENTIFIER);

        return ToolResultDto::failed('git could not list the project files');
    }

    private function inRepository(string $directory): bool
    {
        do {
            if (file_exists($directory . self::SEPARATOR . '.git')) {
                return true;
            }

            $child     = $directory;
            $directory = \dirname($directory);
        } while ($child !== $directory);

        return false;
    }

    /**
     * The files of each submodule .gitmodules names, which git lists as one entry. A
     * submodule's own `vendor/` is third-party code, as the project's is.
     *
     * @return list<string> project-relative
     */
    private function submoduleFiles(string $projectRoot): array
    {
        $manifest = $projectRoot . self::SEPARATOR . '.gitmodules';
        if (!is_file($manifest)) {
            return [];
        }

        \Safe\preg_match_all('~^[ \t]*path[ \t]*=[ \t]*(.+?)[ \t]*$~m', \Safe\file_get_contents($manifest), $matches);

        $files = [];
        foreach ($matches[1] ?? [] as $submodule) {
            $directory = $projectRoot . self::SEPARATOR . $submodule;
            if (!is_dir($directory)) {
                continue;
            }

            $entries = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                static fn (SplFileInfo $entry): bool => !\in_array($entry->getFilename(), ['.git', 'vendor'], true),
            ));
            foreach ($entries as $entry) {
                if ($entry instanceof SplFileInfo && $entry->isFile()) {
                    $files[] = substr($entry->getPathname(), \strlen($projectRoot) + 1);
                }
            }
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
