<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane\ShellCheck;

/**
 * Which files the shellCheck lane hands to ShellCheck, decided from the
 * repository rather than from the working tree: the candidate set is what git
 * tracks, so untracked scratch is excluded by construction and a new script is
 * checked the day it is committed.
 *
 * A tracked file qualifies by shell extension or by shell shebang, which is
 * how the extensionless wrappers under bin/ are found without being named.
 * A project that wants a different set gives an explicit glob list instead,
 * and then the globs decide alone — it has said which files it means.
 * The ignored paths subtract from whichever set was produced.
 *
 * @internal
 */
final readonly class ShellFileFinder
{
    private const array EXTENSIONS = ['.bash', '.sh'];

    private const array INTERPRETERS = ['sh', 'bash', 'dash', 'ksh'];

    private const string SHEBANG = '#!';

    private const string ENV = 'env';

    /** `env` options whose value is the next word. */
    private const array ENV_OPTIONS_WITH_VALUE = ['-u', '--unset', '-C', '--chdir'];

    /** `env` option that takes the rest of the shebang as words, also written with them attached. */
    private const string ENV_SPLIT_PATTERN = '/^(?:-S|--split-string=?)/';

    private const int SHEBANG_READ_BYTES = 512;

    private const string WORKFLOW = '#^\.github/workflows/[^/]+\.ya?ml$#';

    private const string PHP_INTERPRETER = '/^php(\d+(\.\d+)*)?$/';

    public function __construct(private string $projectRoot)
    {
    }

    /**
     * @param list<string> $trackedFiles    project-relative, as `git ls-files` prints them
     * @param list<string> $globs           project-relative; empty means discover
     * @param string       ...$ignoredPaths project-relative directories or files to subtract
     *
     * @return list<string> project-relative, sorted
     */
    public function find(array $trackedFiles, array $globs, string ...$ignoredPaths): array
    {
        $found = [];
        foreach ($trackedFiles as $relative) {
            // git lists what the index holds, which on a dirty tree names files
            // that are not on disk. ShellCheck exits 2 on one of those, and the
            // lane reads exit 2 as a crash.
            if (!is_file($this->projectRoot . '/' . $relative)) {
                continue;
            }

            if ($this->under($relative, ...$ignoredPaths)) {
                continue;
            }

            $wanted = [] === $globs ? $this->isShellFile($relative) : $this->matchesAny($relative, ...$globs);
            if ($wanted) {
                $found[] = $relative;
            }
        }

        sort($found);

        return $found;
    }

    /**
     * The tracked GitHub Actions workflows directly under `.github/workflows/`, whose run scripts
     * are shell embedded in YAML.
     *
     * @param list<string> $trackedFiles    project-relative, as `git ls-files` prints them
     * @param string       ...$ignoredPaths project-relative directories or files to subtract
     *
     * @return list<string> project-relative, sorted
     */
    public function workflows(array $trackedFiles, string ...$ignoredPaths): array
    {
        $found = array_values(array_filter(
            $trackedFiles,
            fn (string $relative): bool => 1 === \Safe\preg_match(self::WORKFLOW, $relative)
                && is_file($this->projectRoot . '/' . $relative)
                && !$this->under($relative, ...$ignoredPaths),
        ));
        sort($found);

        return $found;
    }

    /**
     * The file names of the tracked scripts whose shebang runs PHP, so a shell line that runs one
     * by its path is known to run PHP.
     *
     * @param string ...$trackedFiles project-relative, as `git ls-files` prints them
     *
     * @return list<string>
     */
    public function phpScripts(string ...$trackedFiles): array
    {
        $names = [];
        foreach ($trackedFiles as $relative) {
            $interpreter = is_file($this->projectRoot . '/' . $relative) ? $this->interpreter($relative) : null;
            if (null !== $interpreter && 1 === \Safe\preg_match(self::PHP_INTERPRETER, $interpreter)) {
                $names[] = basename($relative);
            }
        }

        return $names;
    }

    private function matchesAny(string $relative, string ...$globs): bool
    {
        return array_any($globs, static fn (string $glob): bool => fnmatch($glob, $relative));
    }

    private function under(string $relative, string ...$ignoredPaths): bool
    {
        return array_any(
            $ignoredPaths,
            static fn (string $ignored): bool => $relative === $ignored || str_starts_with($relative, rtrim($ignored, '/') . '/'),
        );
    }

    private function isShellFile(string $relative): bool
    {
        foreach (self::EXTENSIONS as $extension) {
            if (str_ends_with($relative, $extension)) {
                return true;
            }
        }

        return \in_array($this->interpreter($relative), self::INTERPRETERS, true);
    }

    /** The interpreter a shebang names, resolved through `env`, or null when there is no shebang. */
    private function interpreter(string $relative): ?string
    {
        $line = $this->firstLine($relative);
        if (null === $line || !str_starts_with($line, self::SHEBANG)) {
            return null;
        }

        $words = array_values(array_filter(
            explode(' ', str_replace("\t", ' ', trim(substr($line, \strlen(self::SHEBANG))))),
            static fn (string $word): bool => '' !== $word,
        ));

        $interpreter = isset($words[0]) ? basename($words[0]) : null;
        if (self::ENV !== $interpreter) {
            return $interpreter;
        }

        return $this->commandOfEnv(...\array_slice($words, 1));
    }

    /** The command an `env` shebang runs, past env's own options and assignments. */
    private function commandOfEnv(string ...$words): ?string
    {
        $isValue = false;
        foreach ($words as $word) {
            if ($isValue) {
                $isValue = false;

                continue;
            }

            $isValue = \in_array($word, self::ENV_OPTIONS_WITH_VALUE, true);
            $word    = \Safe\preg_replace(self::ENV_SPLIT_PATTERN, '', $word);
            if ('' === $word || str_starts_with($word, '-') || str_contains($word, '=')) {
                continue;
            }

            return basename($word);
        }

        return null;
    }

    /** The first line of a tracked file, or null when it cannot be read. */
    private function firstLine(string $relative): ?string
    {
        $absolute = $this->projectRoot . '/' . $relative;
        if (!is_readable($absolute)) {
            return null;
        }

        $handle = \Safe\fopen($absolute, 'rb');
        $line   = fgets($handle, self::SHEBANG_READ_BYTES);
        \Safe\fclose($handle);

        return false === $line ? null : $line;
    }
}
