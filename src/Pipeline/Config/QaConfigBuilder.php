<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Config;

use LogicException;
use LTS\PHPQA\Changelog\ReleaseVersionPolicy;
use LTS\PHPQA\Pipeline\Config\Dto\DeadCodeOptionsDto;
use LTS\PHPQA\Pipeline\Config\Dto\InfectionOptionsDto;
use LTS\PHPQA\Pipeline\Config\Dto\PhpUnitOptionsDto;
use LTS\PHPQA\Pipeline\Config\Dto\ProjectPathsDto;
use LTS\PHPQA\Pipeline\Config\Dto\QaConfigDto;
use LTS\PHPQA\Pipeline\Config\Dto\TypeCoverageOptionsDto;

/**
 * Immutable builder for a run's configuration. The pipeline seeds it from the
 * environment and the CLI; a project's qaConfig/qa.php then receives it and
 * returns an adjusted copy:
 *
 *   return static fn (QaConfigBuilder $qa): QaConfigBuilder => $qa
 *       ->withInfectionFloors(msi: 82, coveredMsi: 82)
 *       ->withIgnoredPaths('tests/assets');
 *
 * build() applies the derivations that depend on adjustable inputs (coverage
 * needs a coverage driver, pcov or Xdebug; Infection needs coverage) so an override cannot switch on
 * something the host cannot run.
 *
 * @api
 */
final readonly class QaConfigBuilder
{
    /** Every MSI floor must sit below this; build() says why. */
    private const int MSI_CEILING = 100;

    /** A one-word reason ("legacy", "generated") names a category, not a decision. */
    private const int MIN_REASON_WORDS = 2;

    /**
     * The markdown a project writes itself. A whole-project pass would also
     * rewrite vendored documents and fixtures that must stay byte for byte.
     */
    private const array DEFAULT_MARKDOWN_FORMAT_PATHS = ['README.md', 'CLAUDE.md', 'CHANGELOG.md', 'docs', 'CLAUDE'];

    /**
     * @param list<string>             $pathsToCheck
     * @param list<string>             $pathsToIgnore
     * @param list<string>             $arkitectExcludePaths
     * @param list<string>             $twigDirectories
     * @param list<string>             $yamlDirectories
     * @param list<string>             $shellCheckGlobs
     * @param list<string>|null        $deadCodeEntryPoints             null until a project has listed them or opted out
     * @param list<string>             $changelogWatchedPaths
     * @param array<array-key, string> $unanalysedPaths                 project-relative path => reason; an int for a path in digits
     * @param list<string>             $markdownFormatPaths
     * @param list<string>             $markdownLinksPaths
     * @param list<string>             $dependencyFreshnessPatterns
     * @param list<string>             $composerCooldownInternalVendors
     */
    public function __construct(
        private ProjectPathsDto $paths,
        private PlatformEnum $platform,
        private bool $ci,
        private bool $readOnly,
        private bool $aggregate,
        private bool $jsonOutput,
        private bool $agentMode,
        private ?string $singleTool,
        private ?string $specifiedPath,
        private array $pathsToCheck,
        private array $pathsToIgnore,
        private string $phpBinPath,
        private string $memoryLimit,
        private CoverageDriverEnum $coverageDriver,
        private bool $quickTests,
        private int $halfCpuThreads,
        private bool $phpUnitCoverage,
        private bool $phpUnitQuickTests,
        private bool $phpUnitIterativeMode,
        private bool $useInfection,
        private int $infectionThreads,
        private bool $infectionOnlyCovered,
        private int $minMsi,
        private int $minCoveredMsi,
        private InfectionDiffModeEnum $infectionDiffMode,
        private ?string $infectionDiffBase,
        private ?int $infectionDiffCoveredMsi,
        private bool $useComposerAudit,
        private TypeCoverageOptionsDto $typeCoverage,
        private bool $useArkitect,
        private array $arkitectExcludePaths,
        private bool $useSensitiveParameterCheck,
        private array $twigDirectories,
        private array $yamlDirectories,
        private array $shellCheckGlobs,
        private bool $useDeadCode,
        private ?array $deadCodeEntryPoints,
        private bool $useChangelogCheck,
        private array $changelogWatchedPaths,
        private ReleaseVersionPolicy $releaseVersionPolicy,
        private array $unanalysedPaths = [],
        private array $markdownFormatPaths = self::DEFAULT_MARKDOWN_FORMAT_PATHS,
        private array $markdownLinksPaths = [],
        private array $dependencyFreshnessPatterns = [DependencyFreshnessPatterns::SELF_PACKAGE],
        private bool $enforceComposerCooldown = false,
        private array $composerCooldownInternalVendors = [],
        private ?string $composerCooldownOptOutReason = null,
        private bool $useFirstPartyConstraintFreshness = true,
        private bool $offlineBuild = false,
        private bool $infectionFloorsSet = false,
    ) {
    }

    /**
     * The pipeline's defaults for a project, before any qaConfig/qa.php
     * adjustment. Every value the Bash defaults set is set here.
     */
    public static function defaults(
        ProjectPathsDto $paths,
        PlatformEnum $platform,
        EnvironmentReader $env,
        string $phpBinPath,
        CoverageDriverEnum $coverageDriver,
        int $halfCpuThreads,
        bool $ci,
        bool $readOnly,
        bool $aggregate,
        bool $jsonOutput,
        bool $agentMode,
        ?string $singleTool,
        ?string $specifiedPath,
    ): self {
        $pathsToCheck = null === $specifiedPath
            ? [$paths->testsDir, $paths->srcDir]
            : [$paths->projectRoot . '/' . $specifiedPath];

        $halfCpu  = max(1, $halfCpuThreads);
        $diffBase = $env->string('infectionDiffBase');
        $diffMode = match ($diffBase) {
            null, InfectionDiffModeEnum::Auto->value => InfectionDiffModeEnum::Auto,
            InfectionDiffModeEnum::Full->value       => InfectionDiffModeEnum::Full,
            default                                  => InfectionDiffModeEnum::Ref,
        };

        return new self(
            paths: $paths,
            platform: $platform,
            ci: $ci,
            readOnly: $readOnly,
            aggregate: $aggregate,
            jsonOutput: $jsonOutput,
            agentMode: $agentMode,
            singleTool: $singleTool,
            specifiedPath: $specifiedPath,
            pathsToCheck: $pathsToCheck,
            pathsToIgnore: [],
            phpBinPath: $phpBinPath,
            memoryLimit: $env->string('phpqaMemoryLimit') ?? '4G',
            coverageDriver: $coverageDriver,
            quickTests: $env->bool('phpqaQuickTests', false),
            halfCpuThreads: $halfCpu,
            phpUnitCoverage: $env->bool('phpUnitCoverage', true),
            phpUnitQuickTests: $env->bool('phpUnitQuickTests', false),
            phpUnitIterativeMode: $env->bool('phpUnitIterativeMode', false),
            useInfection: $env->bool('useInfection', true),
            infectionThreads: $env->int('infectionThreads', $halfCpu),
            infectionOnlyCovered: $env->bool('infectionOnlyCovered', false),
            minMsi: $env->int('mutationScoreIndicator', 60),
            minCoveredMsi: $env->int('coveredCodeMSI', 80),
            infectionDiffMode: $diffMode,
            infectionDiffBase: InfectionDiffModeEnum::Ref === $diffMode ? $diffBase : null,
            infectionDiffCoveredMsi: $env->optionalInt('infectionDiffCoveredMsi'),
            // A floor the project chose, as against the shipped one of the same number.
            infectionFloorsSet: null !== $env->optionalInt('mutationScoreIndicator')
                || null              !== $env->optionalInt('coveredCodeMSI')
                || null              !== $env->optionalInt('infectionDiffCoveredMsi'),
            useComposerAudit: $env->bool('useComposerAudit', true),
            typeCoverage: new TypeCoverageOptionsDto(),
            useArkitect: $env->bool('useArkitect', true),
            arkitectExcludePaths: [],
            useSensitiveParameterCheck: $env->bool('useSensitiveParameterCheck', true),
            twigDirectories: [$paths->projectRoot . '/templates'],
            yamlDirectories: [$paths->projectRoot . '/config'],
            shellCheckGlobs: [],
            useDeadCode: false,
            deadCodeEntryPoints: null,
            useChangelogCheck: $env->bool('useChangelogCheck', false),
            changelogWatchedPaths: [],
            releaseVersionPolicy: ReleaseVersionPolicy::semanticVersioning(),
            enforceComposerCooldown: $env->bool('enforceComposerCooldown', false),
            useFirstPartyConstraintFreshness: $env->bool('useFirstPartyConstraintFreshness', true),
        );
    }

    public function withMemoryLimit(string $memoryLimit): self
    {
        return $this->with(memoryLimit: $memoryLimit);
    }

    /** Project-relative paths the scanning tools skip (e.g. 'tests/assets'). */
    public function withIgnoredPaths(string ...$paths): self
    {
        return $this->with(pathsToIgnore: [...$this->pathsToIgnore, ...array_values($paths)]);
    }

    /**
     * Additional project-relative paths the scanning tools cover. A run given
     * a path (`-p`) checks that path alone, so these are not added to it.
     */
    public function withCheckedPaths(string ...$paths): self
    {
        if (null !== $this->specifiedPath) {
            return $this;
        }

        $absolute = array_map(fn (string $path): string => $this->paths->projectRoot . '/' . ltrim($path, '/'), array_values($paths));

        return $this->with(pathsToCheck: [...$this->pathsToCheck, ...$absolute]);
    }

    public function withPhpUnitCoverage(bool $coverage): self
    {
        return $this->with(phpUnitCoverage: $coverage);
    }

    /** Order by defects, stop at the first failure, no coverage (the `uniterate` pseudo-tool). */
    public function withPhpUnitIterativeMode(bool $iterative): self
    {
        return $this->with(phpUnitIterativeMode: $iterative);
    }

    public function withInfection(bool $enabled): self
    {
        return $this->with(useInfection: $enabled);
    }

    public function withInfectionFloors(int $msi, int $coveredMsi): self
    {
        return $this->with(minMsi: $msi, minCoveredMsi: $coveredMsi, infectionFloorsSet: true);
    }

    public function withInfectionThreads(int $threads): self
    {
        return $this->with(infectionThreads: max(1, $threads));
    }

    /**
     * Scope mutation to the files committed since $gitRef, or, with null, to
     * the automatic choice (the default): the merge base with the default
     * branch on any other branch, everything on the default branch. The
     * diff-mode floor defaults to the covered-code floor withInfectionFloors()
     * sets.
     */
    public function withInfectionDiffBase(?string $gitRef, ?int $coveredMsi = null): self
    {
        return $this->with(
            infectionDiffMode: null === $gitRef ? InfectionDiffModeEnum::Auto : InfectionDiffModeEnum::Ref,
            infectionDiffBase: $gitRef,
            infectionDiffCoveredMsi: $coveredMsi,
            infectionFloorsSet: null === $coveredMsi ? null : true,
        );
    }

    /** Mutate all of the source on every run, whatever the branch: the opt-out from automatic diff mode. */
    public function withInfectionFullRun(): self
    {
        return $this->with(infectionDiffMode: InfectionDiffModeEnum::Full);
    }

    public function withComposerAudit(bool $enabled): self
    {
        return $this->with(useComposerAudit: $enabled);
    }

    /**
     * Whether the dependencyFreshness lane also fails a first-party
     * dependency whose constraint excludes a newer release. On by default;
     * `useFirstPartyConstraintFreshness=0` turns it off for one run.
     */
    public function withFirstPartyConstraintFreshness(bool $enabled): self
    {
        return $this->with(useFirstPartyConstraintFreshness: $enabled);
    }

    /**
     * Minimum percentage of declarations carrying a native type, per kind.
     * Every floor is off unless given, so the check does nothing until a
     * project opts in and raises each ratchet as it earns it. The share of
     * files declaring strict types is not one of them: the phpStrictTypes
     * lane requires it of every file.
     */
    public function withTypeCoverageFloors(
        ?int $returnType = null,
        ?int $paramType = null,
        ?int $propertyType = null,
        ?int $constantType = null,
    ): self {
        return $this->with(typeCoverage: new TypeCoverageOptionsDto($returnType, $paramType, $propertyType, $constantType));
    }

    public function withArkitect(bool $enabled): self
    {
        return $this->with(useArkitect: $enabled);
    }

    /** src-relative paths PHPArkitect must not check (generated code). */
    public function withArkitectExcludedPaths(string ...$paths): self
    {
        return $this->with(arkitectExcludePaths: [...$this->arkitectExcludePaths, ...array_values($paths)]);
    }

    public function withSensitiveParameterCheck(bool $enabled): self
    {
        return $this->with(useSensitiveParameterCheck: $enabled);
    }

    /** Absolute or project-relative directories for Symfony's twig linter. */
    public function withTwigDirectories(string ...$directories): self
    {
        return $this->with(twigDirectories: $this->absolute(...$directories));
    }

    /** Absolute or project-relative directories for Symfony's yaml linter. */
    public function withYamlDirectories(string ...$directories): self
    {
        return $this->with(yamlDirectories: $this->absolute(...$directories));
    }

    /**
     * Project-relative globs naming the shell files to check, replacing the
     * lane's default discovery (every git-tracked file with a shell extension
     * or a shell shebang). `*` crosses directory separators, so
     * `scripts/*.bash` covers nested directories too. The ignored paths still
     * subtract, and a list that matches nothing fails the lane rather than
     * quietly checking nothing.
     */
    public function withShellCheckGlobs(string ...$globs): self
    {
        return $this->with(shellCheckGlobs: [...$this->shellCheckGlobs, ...array_values($globs)]);
    }

    /**
     * Project-relative files and directories the markdownFormat lane formats,
     * replacing the default set (README.md, CLAUDE.md, CHANGELOG.md, docs/,
     * CLAUDE/). A directory is formatted recursively, so list only markdown
     * the project writes itself: never vendored or fixture documents.
     */
    public function withMarkdownFormatPaths(string ...$paths): self
    {
        return $this->with(markdownFormatPaths: array_values($paths));
    }

    /**
     * Project-relative markdown files and directories the markdownLinks lane
     * checks as well as README.md and docs/. A directory is checked
     * recursively, and a path that does not exist fails the lane.
     */
    public function withMarkdownLinksPaths(string ...$paths): self
    {
        return $this->with(markdownLinksPaths: array_values($paths));
    }

    /**
     * More locked packages for the dependencyFreshness lane to hold to what
     * `composer update` would install: exact `vendor/package` names, or globs
     * such as `acme/*`, added to lts/php-qa-ci. A pattern that cannot name a
     * package is refused here, at load time.
     */
    public function withDependencyFreshnessPatterns(string ...$patterns): self
    {
        return $this->with(dependencyFreshnessPatterns: new DependencyFreshnessPatterns(...$this->dependencyFreshnessPatterns, ...array_values($patterns))->patterns);
    }

    /**
     * Replace the dependencyFreshness patterns, the earlier additions with
     * them. lts/php-qa-ci stays checked whatever the list says: the only way
     * past that check is a pin in composer.json.
     */
    public function withOnlyDependencyFreshnessPatterns(string ...$patterns): self
    {
        return $this->with(dependencyFreshnessPatterns: new DependencyFreshnessPatterns(...array_values($patterns))->patterns);
    }

    /**
     * Dead-code detection (shipmonk/dead-code-detector through phpstan.phar).
     * Off by default. Enabling it also requires withDeadCodeEntryPoints() or
     * withoutDeadCodeEntryPoints(), because a script the detector never sees
     * has every function it calls reported dead.
     */
    public function withDeadCodeDetection(bool $enabled): self
    {
        return $this->with(useDeadCode: $enabled);
    }

    /** Absolute or project-relative PHP scripts (bin/console, bin/*) the detector analyses as entry points. */
    public function withDeadCodeEntryPoints(string ...$files): self
    {
        return $this->with(deadCodeEntryPoints: [...($this->deadCodeEntryPoints ?? []), ...$this->absolute(...$files)]);
    }

    /** The explicit statement that this project has no PHP entry-point scripts outside src/ and tests/. */
    public function withoutDeadCodeEntryPoints(): self
    {
        return $this->with(deadCodeEntryPoints: []);
    }

    /**
     * The changelog lane: CHANGELOG.md's `## Unreleased` section is valid, and
     * every change to a watched path is recorded there (or carries a
     * `Changelog: none — <reason>` trailer). Off by default; enabling it also
     * requires withChangelogWatchedPaths(), because a lane watching nothing
     * would pass every change unexamined.
     */
    public function withChangelogCheck(bool $enabled): self
    {
        return $this->with(useChangelogCheck: $enabled);
    }

    /** Project-relative paths a consuming project can notice: `dir/` for a tree, else a file or an fnmatch glob. */
    public function withChangelogWatchedPaths(string ...$paths): self
    {
        return $this->with(changelogWatchedPaths: [...$this->changelogWatchedPaths, ...array_values($paths)]);
    }

    /**
     * A project-relative directory or file whose PHP is deliberately not
     * analysed, and why. The analysedPaths lane fails on PHP that is neither
     * under a checked path nor declared here, so this is how a project says
     * "not analysed, on purpose". The reason is required, of at least two
     * words, and printed beside the path on every run: it is the record of
     * the decision. Prefer withCheckedPaths() for code the project maintains.
     *
     * The declaration excludes the path from style and static analysis only:
     * the phpLint lane still checks that its PHP parses. A file that does not
     * parse belongs under withIgnoredPaths().
     */
    public function withUnanalysedPath(string $path, string $reason): self
    {
        $normalised = $this->projectRelative($path);
        $call       = \sprintf("withUnanalysedPath('%s', ...)", $path);
        if (null === $normalised) {
            throw new LogicException($call . ' must name a directory or file inside the project: the project root, or a path leaving it, would excuse PHP nobody has looked at.');
        }

        if (\count(\Safe\preg_split('/\s+/', trim($reason), -1, PREG_SPLIT_NO_EMPTY)) < self::MIN_REASON_WORDS) {
            throw new LogicException($call . ' needs a reason of at least two words: it is printed beside the path on every run, and is the only record of why this PHP is not analysed.');
        }

        if (isset($this->unanalysedPaths[$normalised])) {
            throw new LogicException(\sprintf("withUnanalysedPath('%s', ...): the path is declared unanalysed twice; keep one declaration and one reason.", $normalised));
        }

        $declared              = $this->unanalysedPaths;
        $declared[$normalised] = trim($reason);

        return $this->with(unanalysedPaths: $declared);
    }

    /**
     * Whether the composerChecks cooldown findings (Composer older than 2.11,
     * no `config.policy.cooldown.period`, the cooldown switched off, an
     * internal vendor not exempted, a malformed or expired security override)
     * fail the lane. Off by default: they are printed and the exit status is
     * unchanged. `enforceComposerCooldown=1` does the same for one run.
     */
    public function withComposerCooldownEnforced(bool $enforced): self
    {
        return $this->with(enforceComposerCooldown: $enforced);
    }

    /**
     * Vendors besides the root package's own whose packages the project
     * releases itself: each must be exempted from the cooldown by a
     * `<vendor>/*` entry in `config.policy.cooldown.ignore`, with a reason.
     */
    public function withComposerCooldownInternalVendors(string ...$vendors): self
    {
        foreach ($vendors as $vendor) {
            if (1 !== \Safe\preg_match('/^[a-z0-9](?:[_.-]?[a-z0-9]+)*$/', $vendor)) {
                throw new LogicException(\sprintf("withComposerCooldownInternalVendors('%s'): a vendor is the part of a package name before the slash, lower case (acme, acme-tools): no slash, no glob.", $vendor));
            }
        }

        return $this->with(composerCooldownInternalVendors: [...$this->composerCooldownInternalVendors, ...array_values($vendors)]);
    }

    /**
     * Opt out of the composerChecks cooldown assertion for this project. The
     * reason is required and printed on every run, so the owner sees the
     * decision stay in force.
     */
    public function withoutComposerCooldownCheck(string $reason): self
    {
        if ('' === trim($reason)) {
            throw new LogicException('withoutComposerCooldownCheck() needs a non-empty reason: it is printed on every run, and is the only record of why this project is not held to the Composer cooldown.');
        }

        return $this->with(composerCooldownOptOutReason: trim($reason));
    }

    /**
     * How bin/changelog-release numbers releases, and so which tags the
     * changelog lane counts as releases. Semantic versioning unless set;
     * ReleaseVersionPolicy::lockedMajor() and lockedMajorFromPhpRequirement()
     * keep the major fixed, so a breaking change moves the minor.
     */
    public function withReleaseVersionPolicy(ReleaseVersionPolicy $policy): self
    {
        return $this->with(releaseVersionPolicy: $policy);
    }

    /**
     * The one switch that says this project builds without network access. A step that needs the
     * network then skips with a `SKIPPED <lane> (<identifier>): ...` line: it never passes in
     * silence and never fails for want of a download. Off by default, and set only here, never
     * by an environment variable: it is a fact about the project, not about one host.
     * docs/configuration.md lists the steps that honour it.
     */
    public function withOfflineBuild(bool $offline): self
    {
        return $this->with(offlineBuild: $offline);
    }

    public function build(): QaConfigDto
    {
        if ($this->useDeadCode && null === $this->deadCodeEntryPoints) {
            throw new LogicException('withDeadCodeDetection(true) needs withDeadCodeEntryPoints(...) listing the PHP scripts under bin/ (or wherever they live), or withoutDeadCodeEntryPoints() to state there are none: an entry point the detector never sees has everything it calls reported dead.');
        }

        if ($this->useChangelogCheck && [] === $this->changelogWatchedPaths) {
            throw new LogicException('withChangelogCheck(true) (or useChangelogCheck=1) needs withChangelogWatchedPaths(...) naming the paths a consuming project can notice (src/, bin/, composer.json, ...): a changelog lane watching nothing would pass every change unexamined.');
        }

        $diffCoveredMsi = $this->infectionDiffCoveredMsi ?? $this->minCoveredMsi;
        foreach (['mutationScoreIndicator / withInfectionFloors(msi)' => $this->minMsi, 'coveredCodeMSI / withInfectionFloors(coveredMsi)' => $this->minCoveredMsi, 'infectionDiffCoveredMsi / withInfectionDiffBase(ref, coveredMsi)' => $diffCoveredMsi] as $setting => $floor) {
            if ($floor >= self::MSI_CEILING) {
                throw new LogicException(\sprintf('%s is %d; an MSI floor must be below %d. Real code has equivalent mutants no test can kill, so a 100%% floor can only be met by suppressing mutants or contorting code. 90 to 95 is a healthy gate.', $setting, $floor, self::MSI_CEILING));
            }
        }

        $coverage  = $this->phpUnitCoverage && $this->coverageDriver->generatesCoverage();
        $infection = $this->useInfection    && $coverage;

        return new QaConfigDto(
            paths: $this->paths,
            platform: $this->platform,
            ci: $this->ci,
            readOnly: $this->readOnly,
            aggregate: $this->aggregate,
            jsonOutput: $this->jsonOutput,
            agentMode: $this->agentMode,
            singleTool: $this->singleTool,
            specifiedPath: $this->specifiedPath,
            pathsToCheck: $this->pathsToCheck,
            pathsToIgnore: $this->pathsToIgnore,
            phpBinPath: $this->phpBinPath,
            memoryLimit: $this->memoryLimit,
            coverageDriver: $this->coverageDriver,
            quickTests: $this->quickTests,
            halfCpuThreads: $this->halfCpuThreads,
            phpUnit: new PhpUnitOptionsDto(
                coverage: $coverage,
                quickTests: $this->phpUnitQuickTests,
                iterativeMode: $this->phpUnitIterativeMode,
            ),
            infection: new InfectionOptionsDto(
                enabled: $infection,
                threads: $this->infectionThreads,
                onlyCovered: $this->infectionOnlyCovered,
                minMsi: $this->minMsi,
                minCoveredMsi: $this->minCoveredMsi,
                diffBase: $this->infectionDiffBase,
                diffCoveredMsi: $diffCoveredMsi,
                diffMode: $this->infectionDiffMode,
                floorsUnenforceable: $this->infectionFloorsSet && $this->useInfection && $this->phpUnitCoverage && !$this->coverageDriver->generatesCoverage(),
            ),
            useComposerAudit: $this->useComposerAudit,
            typeCoverage: $this->typeCoverage,
            useArkitect: $this->useArkitect,
            arkitectExcludePaths: $this->arkitectExcludePaths,
            useSensitiveParameterCheck: $this->useSensitiveParameterCheck,
            twigDirectories: $this->twigDirectories,
            yamlDirectories: $this->yamlDirectories,
            shellCheckGlobs: $this->shellCheckGlobs,
            deadCode: new DeadCodeOptionsDto(enabled: $this->useDeadCode, entryPoints: $this->deadCodeEntryPoints ?? []),
            useChangelogCheck: $this->useChangelogCheck,
            changelogWatchedPaths: $this->changelogWatchedPaths,
            unanalysedPaths: $this->unanalysedPaths,
            releaseVersionPolicy: $this->releaseVersionPolicy,
            markdownFormatPaths: $this->markdownFormatPaths,
            markdownLinksPaths: $this->markdownLinksPaths,
            dependencyFreshnessPatterns: $this->dependencyFreshnessPatterns,
            enforceComposerCooldown: $this->enforceComposerCooldown,
            composerCooldownInternalVendors: $this->composerCooldownInternalVendors,
            composerCooldownOptOutReason: $this->composerCooldownOptOutReason,
            useFirstPartyConstraintFreshness: $this->useFirstPartyConstraintFreshness,
            offlineBuild: $this->offlineBuild,
        );
    }

    /**
     * $path without a leading `./` or `/` or a trailing `/`, or null when it
     * names the project root or steps outside it.
     */
    private function projectRelative(string $path): ?string
    {
        $normalised = trim(trim($path), '/');
        while (str_starts_with($normalised, './')) {
            $normalised = ltrim(substr($normalised, 2), '/');
        }

        $segments = explode('/', $normalised);
        if ('' === $normalised || '.' === $normalised || \in_array('..', $segments, true)) {
            return null;
        }

        return $normalised;
    }

    /** @return list<string> */
    private function absolute(string ...$directories): array
    {
        return array_map(
            fn (string $directory): string => str_starts_with($directory, '/')
                ? $directory
                : $this->paths->projectRoot . '/' . $directory,
            array_values($directories),
        );
    }

    /**
     * @param list<string>|null             $pathsToCheck
     * @param list<string>|null             $pathsToIgnore
     * @param list<string>|null             $arkitectExcludePaths
     * @param list<string>|null             $twigDirectories
     * @param list<string>|null             $yamlDirectories
     * @param list<string>|null             $shellCheckGlobs
     * @param list<string>|null             $deadCodeEntryPoints
     * @param list<string>|null             $changelogWatchedPaths
     * @param array<array-key, string>|null $unanalysedPaths
     * @param list<string>|null             $markdownFormatPaths
     * @param list<string>|null             $markdownLinksPaths
     * @param list<string>|null             $dependencyFreshnessPatterns
     * @param list<string>|null             $composerCooldownInternalVendors
     */
    private function with(
        ?array $pathsToCheck = null,
        ?array $pathsToIgnore = null,
        ?string $memoryLimit = null,
        ?bool $phpUnitCoverage = null,
        ?bool $phpUnitIterativeMode = null,
        ?bool $useInfection = null,
        ?int $infectionThreads = null,
        ?int $minMsi = null,
        ?int $minCoveredMsi = null,
        ?InfectionDiffModeEnum $infectionDiffMode = null,
        ?string $infectionDiffBase = null,
        ?int $infectionDiffCoveredMsi = null,
        ?bool $useComposerAudit = null,
        ?TypeCoverageOptionsDto $typeCoverage = null,
        ?bool $useArkitect = null,
        ?array $arkitectExcludePaths = null,
        ?bool $useSensitiveParameterCheck = null,
        ?array $twigDirectories = null,
        ?array $yamlDirectories = null,
        ?array $shellCheckGlobs = null,
        ?bool $useDeadCode = null,
        ?array $deadCodeEntryPoints = null,
        ?bool $useChangelogCheck = null,
        ?array $changelogWatchedPaths = null,
        ?array $unanalysedPaths = null,
        ?ReleaseVersionPolicy $releaseVersionPolicy = null,
        ?array $markdownFormatPaths = null,
        ?array $markdownLinksPaths = null,
        ?array $dependencyFreshnessPatterns = null,
        ?bool $enforceComposerCooldown = null,
        ?array $composerCooldownInternalVendors = null,
        ?string $composerCooldownOptOutReason = null,
        ?bool $useFirstPartyConstraintFreshness = null,
        ?bool $offlineBuild = null,
        ?bool $infectionFloorsSet = null,
    ): self {
        return new self(
            paths: $this->paths,
            platform: $this->platform,
            ci: $this->ci,
            readOnly: $this->readOnly,
            aggregate: $this->aggregate,
            jsonOutput: $this->jsonOutput,
            agentMode: $this->agentMode,
            singleTool: $this->singleTool,
            specifiedPath: $this->specifiedPath,
            pathsToCheck: $pathsToCheck   ?? $this->pathsToCheck,
            pathsToIgnore: $pathsToIgnore ?? $this->pathsToIgnore,
            phpBinPath: $this->phpBinPath,
            memoryLimit: $memoryLimit ?? $this->memoryLimit,
            coverageDriver: $this->coverageDriver,
            quickTests: $this->quickTests,
            halfCpuThreads: $this->halfCpuThreads,
            phpUnitCoverage: $phpUnitCoverage ?? $this->phpUnitCoverage,
            phpUnitQuickTests: $this->phpUnitQuickTests,
            phpUnitIterativeMode: $phpUnitIterativeMode ?? $this->phpUnitIterativeMode,
            useInfection: $useInfection                 ?? $this->useInfection,
            infectionThreads: $infectionThreads         ?? $this->infectionThreads,
            infectionOnlyCovered: $this->infectionOnlyCovered,
            minMsi: $minMsi                                         ?? $this->minMsi,
            minCoveredMsi: $minCoveredMsi                           ?? $this->minCoveredMsi,
            infectionDiffMode: $infectionDiffMode                   ?? $this->infectionDiffMode,
            // A new mode brings its own base: null for Auto and Full, the ref for Ref.
            infectionDiffBase: $infectionDiffMode instanceof InfectionDiffModeEnum ? $infectionDiffBase : $this->infectionDiffBase,
            infectionDiffCoveredMsi: $infectionDiffCoveredMsi                   ?? $this->infectionDiffCoveredMsi,
            useComposerAudit: $useComposerAudit                                 ?? $this->useComposerAudit,
            typeCoverage: $typeCoverage                                         ?? $this->typeCoverage,
            useArkitect: $useArkitect                                           ?? $this->useArkitect,
            arkitectExcludePaths: $arkitectExcludePaths                         ?? $this->arkitectExcludePaths,
            useSensitiveParameterCheck: $useSensitiveParameterCheck             ?? $this->useSensitiveParameterCheck,
            twigDirectories: $twigDirectories                                   ?? $this->twigDirectories,
            yamlDirectories: $yamlDirectories                                   ?? $this->yamlDirectories,
            shellCheckGlobs: $shellCheckGlobs                                   ?? $this->shellCheckGlobs,
            useDeadCode: $useDeadCode                                           ?? $this->useDeadCode,
            deadCodeEntryPoints: $deadCodeEntryPoints                           ?? $this->deadCodeEntryPoints,
            useChangelogCheck: $useChangelogCheck                               ?? $this->useChangelogCheck,
            changelogWatchedPaths: $changelogWatchedPaths                       ?? $this->changelogWatchedPaths,
            releaseVersionPolicy: $releaseVersionPolicy                         ?? $this->releaseVersionPolicy,
            unanalysedPaths: $unanalysedPaths                                   ?? $this->unanalysedPaths,
            markdownFormatPaths: $markdownFormatPaths                           ?? $this->markdownFormatPaths,
            markdownLinksPaths: $markdownLinksPaths                             ?? $this->markdownLinksPaths,
            dependencyFreshnessPatterns: $dependencyFreshnessPatterns           ?? $this->dependencyFreshnessPatterns,
            enforceComposerCooldown: $enforceComposerCooldown                   ?? $this->enforceComposerCooldown,
            composerCooldownInternalVendors: $composerCooldownInternalVendors   ?? $this->composerCooldownInternalVendors,
            composerCooldownOptOutReason: $composerCooldownOptOutReason         ?? $this->composerCooldownOptOutReason,
            useFirstPartyConstraintFreshness: $useFirstPartyConstraintFreshness ?? $this->useFirstPartyConstraintFreshness,
            offlineBuild: $offlineBuild                                         ?? $this->offlineBuild,
            infectionFloorsSet: $infectionFloorsSet                             ?? $this->infectionFloorsSet,
        );
    }
}
