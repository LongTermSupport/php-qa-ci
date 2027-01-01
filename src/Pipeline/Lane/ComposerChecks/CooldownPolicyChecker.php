<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane\ComposerChecks;

/**
 * Whether a project's composer.json gets the protection of Composer 2.11's
 * `config.policy.cooldown`: a Composer that applies it, a non-zero period, the
 * cooldown not switched off, and the project's own vendor exempt with a reason
 * (its own releases must not wait out a cooldown meant for strangers').
 *
 * Decidable from the manifest, what its composer.lock ties together and the
 * installed Composer's version. A
 * shape this check does not recognise is a finding by name, never a guess.
 *
 * @internal
 */
final readonly class CooldownPolicyChecker
{
    private const string MINIMUM_COMPOSER = '2.11';

    private const string WILDCARD = '*';

    private const string COOLDOWN_PATH = 'config.policy.cooldown';

    private const string PERIOD_PATTERN = '/^(\d+\s*(second|minute|hour|day|week)s?|\d+)?$/';

    private const string CORRECT_BLOCK = '"config": {"policy": {"cooldown": {"period": "7 days", "ignore": {"<vendor>/*": "<why>"}}}}';

    private const string PERIOD_FIX = 'TO FIX: set "period": "7 days" (or any positive duration) under config.policy.cooldown.';

    private const string UNRECOGNISED = ' has a shape this check does not recognise; the correct construction is: ';

    private const string OVERRIDE_PATTERN = '~^SECURITY (?:dependency of ([^\s;:]+) )?(CVE-\d{4}-\d{4,}|GHSA(?:-[a-z0-9]{4}){3}|PKSA(?:-[a-z0-9]{4}){3}): fixed in (v?\d[0-9A-Za-z.+_-]*); PR (https?://[^\s;]+); remove after (\d{4}-\d{2}-\d{2})$~D';

    private const string OVERRIDE_FIX = 'an override is one exact package with the reason "SECURITY <advisory id>: fixed in <version>; PR <url>; remove after <YYYY-MM-DD>", for example "thirdparty/lib": "SECURITY CVE-2026-1234: fixed in 1.2.3; PR https://example.com/acme/app/pull/7; remove after 2026-11-20". A package that only has to move because an overridden one requires it says "SECURITY dependency of <that package> <its advisory id>: ..." instead.';

    private const string REASON = 'reason';

    private const string ON_BLOCK = 'on-block';

    /**
     * @param array<array-key, mixed> $composerJson
     * @param ?string                 $versionOutput      what `composer --version` printed; null when it could not be run
     * @param string                  $today              `Y-m-d`, the day a security override's remove-after date is judged against
     * @param LockedLinks             $links              what the manifest's composer.lock ties together
     * @param string                  ...$internalVendors vendors besides the root package's own that must be exempted by a glob
     */
    public function check(array $composerJson, ?string $versionOutput, string $today, LockedLinks $links, string ...$internalVendors): CooldownReport
    {
        return $this->versionReport($versionOutput)->merge($this->checkPolicy($composerJson, $today, $links, ...$internalVendors));
    }

    /**
     * What one manifest says, without the installed Composer's version: that is one fact about the
     * host, judged once with the root manifest, not once per Composer project in the repository.
     *
     * @param array<array-key, mixed> $composerJson
     * @param string                  $today              `Y-m-d`, the day a security override's remove-after date is judged against
     * @param LockedLinks             $links              what the manifest's composer.lock ties together
     * @param string                  ...$internalVendors vendors besides the manifest's own that must be exempted by a glob
     */
    public function checkPolicy(array $composerJson, string $today, LockedLinks $links, string ...$internalVendors): CooldownReport
    {
        $own     = $this->ownVendor($composerJson);
        $vendors = array_values(array_unique(null === $own ? $internalVendors : [$own, ...$internalVendors]));

        return $this->policyReport($composerJson, $today, $links, ...$vendors);
    }

    private function versionReport(?string $versionOutput): CooldownReport
    {
        if (null === $versionOutput || 0 === \Safe\preg_match('/Composer version (\d+\.\d+(?:\.\d+)?)/', $versionOutput, $matches) || !isset($matches[1])) {
            return new CooldownReport(['could not read the installed Composer version from `composer --version`, so it is not known whether the cooldown is applied. TO FIX: make `composer --version` run, and use Composer ' . self::MINIMUM_COMPOSER . ' or newer.']);
        }

        $version = $matches[1];
        if (version_compare($version, self::MINIMUM_COMPOSER, '<')) {
            return new CooldownReport([\sprintf('Composer %s is older than %s, the first release that applies config.policy.cooldown: an older Composer ignores it silently. TO FIX: upgrade Composer to %s or newer wherever dependencies are resolved.', $version, self::MINIMUM_COMPOSER, self::MINIMUM_COMPOSER)]);
        }

        return new CooldownReport();
    }

    /**
     * @param array<array-key, mixed> $composerJson
     */
    private function policyReport(array $composerJson, string $today, LockedLinks $links, string ...$vendors): CooldownReport
    {
        $config = $composerJson['config'] ?? null;
        if (null === $config) {
            return $this->noCooldown();
        }

        if (!\is_array($config)) {
            return $this->unrecognised('config');
        }

        $policy = $config['policy'] ?? null;
        if (null === $policy || true === $policy) {
            return $this->noCooldown();
        }

        if (false === $policy) {
            return $this->switchedOff('config.policy is false');
        }

        if (!\is_array($policy)) {
            return $this->unrecognised('config.policy');
        }

        $cooldown = $policy['cooldown'] ?? null;
        if (null === $cooldown) {
            return $this->noCooldown();
        }

        if (false === $cooldown) {
            return $this->switchedOff(self::COOLDOWN_PATH . ' is false');
        }

        if (true === $cooldown) {
            return new CooldownReport([self::COOLDOWN_PATH . ' is true but its period is not set, so nothing is withheld. ' . self::PERIOD_FIX]);
        }

        if (!\is_array($cooldown)) {
            return $this->unrecognised(self::COOLDOWN_PATH);
        }

        return $this->cooldownReport($cooldown, $today, $links, ...$vendors);
    }

    /**
     * @param array<array-key, mixed> $cooldown
     */
    private function cooldownReport(array $cooldown, string $today, LockedLinks $links, string ...$vendors): CooldownReport
    {
        $report = new CooldownReport();
        if (false === ($cooldown['block'] ?? null)) {
            $report = $this->switchedOff(self::COOLDOWN_PATH . '.block is false');
        }

        return $report->merge($this->periodReport($cooldown['period'] ?? null))->merge($this->ignoreReport($cooldown['ignore'] ?? null, $today, $links, ...$vendors));
    }

    private function periodReport(mixed $period): CooldownReport
    {
        $path = self::COOLDOWN_PATH . '.period';
        if (null === $period || '' === $period) {
            return new CooldownReport([$path . ' is not set, so nothing is withheld. ' . self::PERIOD_FIX]);
        }

        if (\is_string($period)) {
            $period = trim($period);
            if (0 === \Safe\preg_match(self::PERIOD_PATTERN, $period)) {
                return $this->malformedPeriod($path);
            }

            $period = (int)$period;
        }

        if (!\is_int($period) || $period < 0) {
            return $this->malformedPeriod($path);
        }

        return 0 === $period
            ? new CooldownReport([$path . ' is zero, so nothing is withheld. ' . self::PERIOD_FIX])
            : new CooldownReport();
    }

    private function malformedPeriod(string $path): CooldownReport
    {
        return new CooldownReport([$path . ' is not a form Composer accepts (a string such as "7 days" or "1 week", or a non-negative integer of seconds). ' . self::PERIOD_FIX]);
    }

    /**
     * @param string ...$vendors internal vendors, each exempted by a `<vendor>/*` glob; every other entry is a security override
     */
    private function ignoreReport(mixed $ignore, string $today, LockedLinks $links, string ...$vendors): CooldownReport
    {
        $path = self::COOLDOWN_PATH . '.ignore';
        if (null !== $ignore && !\is_array($ignore)) {
            return $this->unrecognised($path);
        }

        $globs  = array_map(static fn (string $vendor): string => $vendor . '/' . self::WILDCARD, $vendors);
        $direct = $this->directOverrides($ignore ?? []);
        $report = new CooldownReport();
        $seen   = [];
        foreach ($ignore ?? [] as $key => $value) {
            [$pattern, $entry] = \is_int($key) ? [$value, null] : [$key, $value];
            if (!\is_string($pattern)) {
                $report = $report->merge(new CooldownReport(['an ' . $path . ' entry' . self::UNRECOGNISED . '"ignore": {"<pattern>": "<why>"}']));

                continue;
            }

            if (\in_array($pattern, $globs, true)) {
                $seen[]  = $pattern;
                $problem = $this->ownEntryProblem($pattern, $entry);
                $report  = null === $problem ? $report : $report->merge(new CooldownReport([$problem]));

                continue;
            }

            $report = $report->merge($this->overrideReport($pattern, $entry, $today, $links, ...$direct));
        }

        foreach (array_diff($globs, $seen) as $missing) {
            $report = $report->merge(new CooldownReport([\sprintf('%s has no "%s" entry: that vendor\'s own releases would wait out the cooldown too. TO FIX: add "ignore": {"%s": "<why>"} under config.policy.cooldown.', $path, $missing, $missing)]));
        }

        return $report;
    }

    /**
     * The overrides a dependency entry may point at: those citing an advisory of their own.
     *
     * @param array<array-key, mixed> $ignore
     *
     * @return list<string> "<package> <advisory id>"
     */
    private function directOverrides(array $ignore): array
    {
        $direct = [];
        foreach ($ignore as $package => $entry) {
            $reason = $this->overrideReason($this->chosenOverrideRule($entry));
            $parts  = $this->overrideParts(\is_string($reason) ? $reason : null);
            if (\is_string($package) && !str_contains($package, self::WILDCARD) && null !== $parts && '' === $parts[0]) {
                $direct[] = $package . ' ' . $parts[1];
            }
        }

        return $direct;
    }

    /**
     * An ignore entry outside the internal vendors is a security override:
     * one exact package, with a reason in the one form a reviewer can audit.
     * It is listed whatever its verdict.
     */
    private function overrideReport(string $package, mixed $entry, string $today, LockedLinks $links, string ...$direct): CooldownReport
    {
        $quoted = \sprintf('the ignore entry "%s"', $package);
        $rule   = $this->chosenOverrideRule($entry);
        $reason = $this->overrideReason($rule);
        if (false === $reason) {
            return new CooldownReport([$quoted . ' has a shape this check does not recognise; ' . self::OVERRIDE_FIX], [$package . ': (shape not recognised)']);
        }

        $problems = [];
        if (str_contains($package, self::WILDCARD)) {
            $problems[] = $quoted . ' is a glob, and only an internal vendor may be exempted by a glob. TO FIX: name the one package exactly; ' . self::OVERRIDE_FIX;
        }

        $exemption = $this->exemptionProblem($rule);
        if (null !== $exemption) {
            $problems[] = \sprintf('%s %s. TO FIX: a security override must be a plain exact-name entry, with no version constraint and on-block left on; %s', $quoted, $exemption, self::OVERRIDE_FIX);
        }

        $parts = $this->overrideParts($reason);
        if (null === $parts) {
            $problems[] = $quoted . ' is an override outside the internal vendors and its reason is not in the required form. TO FIX: ' . self::OVERRIDE_FIX;

            return new CooldownReport($problems, [\sprintf('%s: (reason not in the required form) %s', $package, $reason ?? 'no reason')]);
        }

        [$parent, $advisory, $fixedIn, $removeAfter] = $parts;
        if ('' !== $parent) {
            if (!\in_array($parent . ' ' . $advisory, $direct, true)) {
                $problems[] = \sprintf('%s says it moves for %s %s, but no entry here overrides %s for that advisory itself. TO FIX: add that override, or remove this entry.', $quoted, $parent, $advisory, $parent);
            } elseif (null !== $links->unavailable) {
                $problems[] = \sprintf('%s says it moves for %s, but that cannot be checked: %s. TO FIX: keep a readable composer.lock beside composer.json, or remove this entry.', $quoted, $parent, $links->unavailable);
            } elseif (!$links->connects($parent, $package)) {
                $problems[] = \sprintf('%s says it moves for %s, but composer.lock does not show that: neither %s nor anything it requires names %s in require or conflict. TO FIX: lock the fixed release of %s, or remove this entry.', $quoted, $parent, $parent, $package, $parent);
            }

            $advisory = 'dependency of ' . $parent . ' ' . $advisory;
        }

        $listing = \sprintf('%s: %s, fixed in %s, remove after %s', $package, $advisory, $fixedIn, $removeAfter);

        return new CooldownReport([...$problems, ...$this->dateProblems($quoted, $removeAfter, $today)], [$listing]);
    }

    /** @return ?array{string, string, string, string} the package it moves for ('' for none), the advisory, the fixed version and the remove-after date */
    private function overrideParts(?string $reason): ?array
    {
        if (null === $reason || 0 === \Safe\preg_match(self::OVERRIDE_PATTERN, $reason, $matches) || !isset($matches[1], $matches[2], $matches[3], $matches[5])) {
            return null;
        }

        return [$matches[1], $matches[2], $matches[3], $matches[5]];
    }

    /** The rule an override is judged by: as for an internal vendor, a list of rules needs one that exempts. */
    private function chosenOverrideRule(mixed $entry): mixed
    {
        $rules = \is_array($entry) && array_is_list($entry) && [] !== $entry ? $entry : [$entry];
        foreach ($rules as $rule) {
            $reason = $this->overrideReason($rule);
            if (\is_string($reason) && '' !== trim($reason) && null === $this->exemptionProblem($rule)) {
                return $rule;
            }
        }

        foreach ($rules as $rule) {
            if (false !== $this->overrideReason($rule)) {
                return $rule;
            }
        }

        return $rules[0];
    }

    /** @return list<string> */
    private function dateProblems(string $quoted, string $removeAfter, string $today): array
    {
        [$year, $month, $day] = array_map(intval(...), explode('-', $removeAfter));
        if (!checkdate($month, $day, $year)) {
            return [\sprintf('%s: the remove-after date %s is not a valid calendar date. TO FIX: use a real date, YYYY-MM-DD.', $quoted, $removeAfter)];
        }

        if ($removeAfter < $today) {
            return [\sprintf('%s: the remove-after date %s has passed. TO FIX: remove the entry (the fixed release is old enough to install), or, if the override is still needed, record why with a new date in the same form.', $quoted, $removeAfter)];
        }

        return [];
    }

    /** The reason text of an override entry: null for none, false for a shape nobody recognises. */
    private function overrideReason(mixed $entry): string|false|null
    {
        if (null === $entry || \is_string($entry)) {
            return $entry;
        }

        if (\is_array($entry) && !array_is_list($entry)) {
            $reason = $entry[self::REASON] ?? null;

            return \is_string($reason) ? $reason : null;
        }

        return false;
    }

    private function ownEntryProblem(string $pattern, mixed $entry): ?string
    {
        $rules = \is_array($entry) && array_is_list($entry) && [] !== $entry ? $entry : [$entry];
        $first = null;
        foreach ($rules as $rule) {
            $diagnosis = $this->ruleDiagnosis($rule);
            if (null === $diagnosis) {
                return null;
            }

            $first ??= $diagnosis;
        }

        return \sprintf('the ignore entry "%s" %s. TO FIX: "ignore": {"%s": "<why>"} with a non-empty reason, no version constraint, and on-block left on.', $pattern, $first, $pattern);
    }

    /** What is wrong with one ignore rule, or null when it exempts with a reason. */
    private function ruleDiagnosis(mixed $rule): ?string
    {
        if (null === $rule || \is_string($rule)) {
            return '' === trim((string)$rule) ? 'has no reason' : null;
        }

        if (!\is_array($rule)) {
            return 'has a shape this check does not recognise';
        }

        $reason = $rule[self::REASON] ?? null;
        if (!\is_string($reason) || '' === trim($reason)) {
            return 'has no reason';
        }

        return $this->exemptionProblem($rule);
    }

    /** Why a rule does not exempt every version while versions are blocked, or null when it does. */
    private function exemptionProblem(mixed $rule): ?string
    {
        if (!\is_array($rule)) {
            return null;
        }

        if (false === ($rule[self::ON_BLOCK] ?? null)) {
            return 'does not apply when versions are blocked (on-block is false)';
        }

        return isset($rule['constraint']) ? 'is limited to a version constraint, so other versions still wait out the cooldown' : null;
    }

    /**
     * @param array<array-key, mixed> $composerJson
     */
    private function ownVendor(array $composerJson): ?string
    {
        $name = $composerJson['name'] ?? null;
        if (!\is_string($name)) {
            return null;
        }

        $segments = explode('/', $name);
        if (2 !== \count($segments) || '' === $segments[0] || '' === $segments[1]) {
            return null;
        }

        return $segments[0];
    }

    private function noCooldown(): CooldownReport
    {
        return new CooldownReport(['no cooldown configured: dependencies are installed the moment they are published. TO FIX: ' . self::CORRECT_BLOCK]);
    }

    private function switchedOff(string $what): CooldownReport
    {
        return new CooldownReport([$what . ', which switches the cooldown off. TO FIX: remove that setting and use ' . self::CORRECT_BLOCK]);
    }

    private function unrecognised(string $path): CooldownReport
    {
        return new CooldownReport([$path . self::UNRECOGNISED . self::CORRECT_BLOCK]);
    }
}
