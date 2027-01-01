<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane;

use LTS\PHPQA\PHPStan\Rules\RuleIdentifierInterface;
use LTS\PHPQA\Pipeline\Lane\Rector\StaleConfigDiagnosis;
use LTS\PHPQA\Pipeline\Tool\Dto\ToolResultDto;
use LTS\PHPQA\Pipeline\Tool\ToolContext;
use LTS\PHPQA\Pipeline\Tool\ToolInterface;
use LTS\PHPQA\Turbo\TurboFreshness;

/**
 * Rector: automated refactoring in up to four passes, in order: the Safe
 * function conversion over the checked paths, the PHPUnit upgrade over the
 * tests directory (on a `-p` run, only the checked paths inside it, and not at
 * all when there are none), then either every project rector.php (root or qaConfig/)
 * or, when the project has none, the shipped PHP 8.5 config. Rector mutates
 * code; a read-only run passes --dry-run and a pending change fails the lane
 * with remediation guidance, while a writable run applies it. The first
 * failing pass ends the lane.
 *
 * A pass whose config names a set Rector has emptied exits 0 having applied
 * nothing; Rector's warning is the only sign, so the lane fails on it.
 *
 * @internal
 */
final readonly class RectorTool implements ToolInterface
{
    public const string IDENTIFIER = RuleIdentifierInterface::PREFIX . '.rector';

    public const string EMPTY_SET_WARNING = '%\[WARNING\] The (?:"LevelSetList::UP_TO_PHP_\*" sets are|per-version PHP set "[^"]*" is) deprecated and no longer contains? any rules%';

    private const string RULE = '------------------------------------------------------------------------------';

    private const int EXIT_PENDING_CHANGES = 2;

    public function __construct(private TurboFreshness $freshness = new TurboFreshness())
    {
    }

    public function name(): string
    {
        return 'rector';
    }

    public function identifier(): string
    {
        return self::IDENTIFIER;
    }

    public function run(ToolContext $context): ToolResultDto
    {
        $paths = $context->config->paths;
        $phar  = $paths->pharDir . '/rector.phar';
        if (!is_file($phar)) {
            $context->writeln('ERROR: Rector PHAR not found at ' . $phar);
            $context->writeln('It should be committed under vendor-phar/. Reinstall php-qa-ci, or');
            $context->writeln('(maintainer) rebuild it: scripts/build-rector-phar.bash');
            $context->writeIdentifier(self::IDENTIFIER);

            return ToolResultDto::crashed('Rector PHAR not found at ' . $phar);
        }

        // Rector's workers load Turbo only from vendor-phar/turbo-ext/ and run without it silently;
        // this is said, not enforced, so the lane's verdict stays Rector's own.
        $stale = $this->freshness->problem($paths->pharDir, $context->config->phpBinPath);
        if (null !== $stale) {
            $context->writeln($stale);
        }

        $checked = $context->config->pathsToCheck;

        $result = $this->pass($context, $phar, 'Safe', $context->configPath('rector-safe.php'), ...$checked);
        if (!$result->isSuccess()) {
            return $result;
        }

        $testPaths = null === $context->config->specifiedPath
            ? [$paths->testsDir]
            : $this->pathsInsideTestsDir($paths->testsDir, ...$checked);
        if ([] === $testPaths) {
            $context->writeln('Skipping PHPUnit Rector: no checked path is inside ' . $paths->testsDir);
        } else {
            $context->writeln('Running PHPUnit Rector on ' . implode(' ', $testPaths));
            $result = $this->pass($context, $phar, 'PHPUnit', $context->configPath('rector-phpunit.php'), ...$testPaths);
            if (!$result->isSuccess()) {
                return $result;
            }
        }

        $projectRectorFound = false;
        foreach ([$paths->projectRoot . '/rector.php', $paths->projectRoot . '/qaConfig/rector.php'] as $projectConfig) {
            if (!is_file($projectConfig)) {
                continue;
            }

            $projectRectorFound = true;
            $context->writeln('Running Project Specific Rector as configured in ' . $projectConfig);
            $result = $this->pass($context, $phar, 'Project Specific', $projectConfig, ...$checked);
            if (!$result->isSuccess()) {
                return $result;
            }
        }

        if ($projectRectorFound) {
            $context->writeln('Skipping standard PHP 8.5 Rector as we assume its handled in project rector');
        } else {
            $result = $this->pass($context, $phar, 'PHP 8.5', $context->configPath('rector-php85.php'), ...$checked);
            if (!$result->isSuccess()) {
                return $result;
            }
        }

        if (!$context->config->readOnly) {
            $this->writableAdvisory($context);
        }

        return ToolResultDto::passed();
    }

    /**
     * The part of a `-p` run the PHPUnit set applies to: each checked path inside the tests
     * directory, or the whole tests directory for a checked path that contains it.
     *
     * @return list<string>
     */
    private function pathsInsideTestsDir(string $testsDir, string ...$checked): array
    {
        $inside = [];
        foreach ($checked as $path) {
            $path = $this->normalised($path);
            if ($path === $testsDir || str_starts_with($path, $testsDir . '/')) {
                $inside[] = $path;
            } elseif (str_starts_with($testsDir, $path . '/')) {
                $inside[] = $testsDir;
            }
        }

        return array_values(array_unique($inside));
    }

    /**
     * A checked path with `.`, `..` and repeated or trailing slashes resolved lexically, so `-p .`,
     * `-p tests/` and `-p ./tests/Foo` compare as the directories they name.
     */
    private function normalised(string $path): string
    {
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ('' === $segment || '.' === $segment) {
                continue;
            }

            if ('..' === $segment && [] !== $segments && '..' !== end($segments)) {
                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        return (str_starts_with($path, '/') ? '/' : '') . implode('/', $segments);
    }

    /** One Rector config over one or more paths, honouring read-only mode. */
    private function pass(ToolContext $context, string $phar, string $label, string $configFile, string ...$paths): ToolResultDto
    {
        $readOnly    = $context->config->readOnly;
        $projectRoot = $context->config->paths->projectRoot;
        $args        = [
            'process',
            '--autoload-file',
            $projectRoot . '/vendor/autoload.php',
            '--config',
            $configFile,
            '--clear-cache',
        ];
        if ($readOnly) {
            $args[] = '--dry-run';
        }

        // Rector's own default caches under sys_get_temp_dir(), which two projects on one host
        // share; with --clear-cache, concurrent runs delete each other's files. The shipped
        // configs set Rector's file cache under this directory, read from rectorCacheDir (as
        // they read rectorIgnorePaths); TMPDIR moves anything else Rector or PHP puts in the
        // temp directory to a sibling, because --clear-cache deletes the cache directory itself.
        $cacheDir = $context->config->paths->cacheDir . '/rector';
        $tmpDir   = $cacheDir . '/tmp';
        if (!is_dir($tmpDir)) {
            \Safe\mkdir($tmpDir, 0o777, true);
        }

        $env = ['rectorIgnorePaths' => implode("\n", $context->config->pathsToIgnore), 'rectorCacheDir' => $cacheDir, 'TMPDIR' => $tmpDir];

        $context->writeln($readOnly
            ? \sprintf("Running Rector ('%s') in read-only check mode", $label)
            : \sprintf("Running Rector ('%s')", $label));

        $result = $context->php->withoutXdebug($phar, [...$args, ...array_values($paths)], $projectRoot, $env);
        if ($result->succeeded()) {
            if (1 !== \Safe\preg_match(self::EMPTY_SET_WARNING, $result->output)) {
                return ToolResultDto::passed();
            }

            $context->writeln('ERROR: ' . $configFile . ' names a Rector set that holds no rules (warning above), so');
            $context->writeln('the upgrade it stands for is not applied. Delete it and call withPhpSets() instead.');
            $context->writeIdentifier(self::IDENTIFIER);

            return ToolResultDto::failed(\sprintf("Rector ('%s') names a set that holds no rules", $label));
        }

        $stale = new StaleConfigDiagnosis($projectRoot, $cacheDir)->lines($label, $result->output, $configFile, $result->exitCode);
        if ([] !== $stale) {
            foreach ($stale as $line) {
                $context->writeln($line);
            }

            $context->writeIdentifier(self::IDENTIFIER);

            return ToolResultDto::crashed(\sprintf("Rector ('%s') cannot load %s", $label, $configFile));
        }

        $toolName = \sprintf("Rector ('%s')", $label);
        if (!$readOnly) {
            $context->writeIdentifier(self::IDENTIFIER);

            return ToolResultDto::failed(\sprintf('%s failed (%s)', $toolName, $result->describeExit()));
        }

        if (self::EXIT_PENDING_CHANGES === $result->exitCode) {
            ReadOnlyGuidance::wouldModify($context, $toolName, 'rector');
            $context->writeIdentifier(self::IDENTIFIER);

            return ToolResultDto::failed(\sprintf('%s has pending changes in a read-only run', $toolName));
        }

        $context->writeln(\sprintf(
            '%s failed with %s (a genuine error, not a pending-change diff) — see output above.',
            $toolName,
            $result->describeExit(),
        ));
        $context->writeIdentifier(self::IDENTIFIER);

        return ToolResultDto::crashed(\sprintf('%s crashed (%s)', $toolName, $result->describeExit()));
    }

    private function writableAdvisory(ToolContext $context): void
    {
        $context->writeln('');
        $context->writeln(self::RULE);
        $context->writeln('Rector ran in WRITABLE mode and may have rewritten files. DO NOT FIGHT IT.');
        $context->writeln(self::RULE);
        $context->writeln('Rector is a DETERMINISTIC, CONFIG-DRIVEN autofixer. Every edit it just made is');
        $context->writeln('intentional and part of the standard — treat it as authoritative, not as a');
        $context->writeln('suggestion to negotiate:');
        $context->writeln('');
        $context->writeln('  - Do NOT revert, undo, partially back out, or hand-"tidy" a Rector edit to');
        $context->writeln('    keep a smaller or "cleaner" diff. The change is reproducible from the config,');
        $context->writeln('    so a local revert is simply re-applied on the next run — reverting Rector is');
        $context->writeln('    wasted effort and is forbidden.');
        $context->writeln('  - KEEP every change. When a Rector edit surfaces a DOWNSTREAM error (most');
        $context->writeln('    commonly a PHPStan type error from a newly-precise \Safe\* return type, or');
        $context->writeln('    mutation debt dragged in when a touched file enters the diff-MSI gate), fix');
        $context->writeln('    the CAUSE the honest way — narrow the type, write the missing test — NEVER by');
        $context->writeln('    reverting the Rector edit or suppressing the follow-on check.');
        $context->writeln('  - COMMIT what Rector produced. Prefer an ATOMIC commit of just the autofix');
        $context->writeln('    output (e.g. "style: apply Rector autofixes"), kept separate from your');
        $context->writeln('    feature/bugfix change so the mechanical rewrite is trivial to review.');
        $context->writeln('');
        $context->writeln('Roll with Rector. It is part of the gate, not an obstacle to it.');
        $context->writeln(self::RULE);
        $context->writeln('');
    }
}
