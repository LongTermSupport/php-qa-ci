<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Config\Dto;

use LTS\PHPQA\Changelog\ReleaseVersionPolicy;
use LTS\PHPQA\Pipeline\Config\CoverageDriverEnum;
use LTS\PHPQA\Pipeline\Config\DependencyFreshnessPatterns;
use LTS\PHPQA\Pipeline\Config\PlatformEnum;

/**
 * The complete, resolved configuration of one pipeline run. Built by
 * QaConfigBuilder from the environment, the project's qaConfig/qa.php and the
 * CLI; immutable from then on.
 *
 * The four run modes are independent of each other. `$ci` is non-interactive:
 * no prompts, no retry loops. `$readOnly` makes the mutating tools dry-run, so
 * a pending change fails the run instead of being applied. `$aggregate` runs
 * every tool and reports the failures together at the end. `$jsonOutput` puts
 * the structured report on stdout and every line of decoration on stderr, and
 * only phpstan honours it. `$agentMode` discards the decoration entirely and
 * puts a count, a report path and an instruction on stdout, with the findings
 * themselves in per-file JSON under `var/qa`; the CLI has already refused the
 * run if the selected tool cannot produce one.
 *
 * `$singleTool` is the canonical tool name when `-t` was given and
 * `$specifiedPath` the project-relative path when `-p` was; `$quickTests`
 * skips PHPStan, PHPUnit and Infection entirely. `$releaseVersionPolicy` is
 * how releases are numbered, which the changelog lane needs to find the last
 * release tag. `$coverageDriver` is the extension that collects coverage on
 * this host (pcov, else Xdebug, else none); coverage and Infection are forced
 * off with none.
 *
 * @api
 */
final readonly class QaConfigDto
{
    /**
     * @param list<string>             $pathsToCheck                     absolute paths the path-supporting tools scan
     * @param list<string>             $pathsToIgnore                    project-relative paths excluded from scans
     * @param list<string>             $arkitectExcludePaths             src-relative paths excluded from PHPArkitect
     * @param list<string>             $twigDirectories                  absolute; `templates/` on every platform, because
     *                                                                   twigCsFixer is gated on Twig rather than on Symfony
     *                                                                   and skips cleanly when the directory is absent
     * @param list<string>             $yamlDirectories                  absolute; `config/` on every platform, because
     *                                                                   yamlLint is gated on symfony/yaml rather than on
     *                                                                   Symfony and skips cleanly when the directory is absent
     * @param list<string>             $shellCheckGlobs                  project-relative globs replacing shellCheck's default
     *                                                                   discovery; empty means discover by extension and shebang
     * @param list<string>             $changelogWatchedPaths            project-relative paths whose changes need a changelog
     *                                                                   entry; never empty when $useChangelogCheck is on
     * @param array<array-key, string> $unanalysedPaths                  project-relative path => the reason the PHP beneath
     *                                                                   it is deliberately not analysed; PHP makes the key
     *                                                                   of a path written in digits an int
     * @param list<string>             $markdownFormatPaths              files and directories the markdownFormat lane formats,
     *                                                                   project-relative or inside the project; a directory is recursive
     * @param list<string>             $markdownLinksPaths               project-relative files and directories the
     *                                                                   markdownLinks lane checks too
     * @param list<string>             $dependencyFreshnessPatterns      package-name patterns the dependencyFreshness
     *                                                                   lane checks; lts/php-qa-ci is always the first
     * @param list<string>             $composerCooldownInternalVendors  vendors besides the root package's own that
     *                                                                   the project releases itself; the composerChecks
     *                                                                   cooldown assertion wants each exempted by a glob
     * @param ?string                  $composerCooldownOptOutReason     why the project opted out of that assertion;
     *                                                                   printed on every run; null when it has not
     * @param bool                     $useFirstPartyConstraintFreshness whether the dependencyFreshness lane also fails a
     *                                                                   first-party constraint that excludes a newer release
     * @param bool                     $offlineBuild                     whether the project builds without network access:
     *                                                                   a step that needs the network skips, by name
     */
    public function __construct(
        public ProjectPathsDto $paths,
        public PlatformEnum $platform,
        public bool $ci,
        public bool $readOnly,
        public bool $aggregate,
        public bool $jsonOutput,
        public bool $agentMode,
        public ?string $singleTool,
        public ?string $specifiedPath,
        public array $pathsToCheck,
        public array $pathsToIgnore,
        public string $phpBinPath,
        public string $memoryLimit,
        public CoverageDriverEnum $coverageDriver,
        public bool $quickTests,
        public int $halfCpuThreads,
        public PhpUnitOptionsDto $phpUnit,
        public InfectionOptionsDto $infection,
        public bool $useComposerAudit,
        public TypeCoverageOptionsDto $typeCoverage,
        public bool $useArkitect,
        public array $arkitectExcludePaths,
        public bool $useSensitiveParameterCheck,
        public array $twigDirectories,
        public array $yamlDirectories,
        public array $shellCheckGlobs,
        public DeadCodeOptionsDto $deadCode,
        public bool $useChangelogCheck = false,
        public array $changelogWatchedPaths = [],
        public array $unanalysedPaths = [],
        public ReleaseVersionPolicy $releaseVersionPolicy = new ReleaseVersionPolicy(),
        public array $markdownFormatPaths = [],
        public array $markdownLinksPaths = [],
        public array $dependencyFreshnessPatterns = [DependencyFreshnessPatterns::SELF_PACKAGE],
        public bool $enforceComposerCooldown = false,
        public array $composerCooldownInternalVendors = [],
        public ?string $composerCooldownOptOutReason = null,
        public bool $useFirstPartyConstraintFreshness = true,
        public bool $offlineBuild = false,
    ) {
    }
}
