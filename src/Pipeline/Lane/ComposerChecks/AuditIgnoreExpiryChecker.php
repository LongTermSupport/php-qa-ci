<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane\ComposerChecks;

use DateInterval;
use DateTimeImmutable;
use LTS\PHPQA\Pipeline\Lane\ComposerChecks\Dto\AuditIgnoreReportDto;

/**
 * Holds every entry that makes Composer pass over a security advisory to an
 * expiry: its reason starts `expires:YYYY-MM-DD;`, so an exception meant to be
 * temporary cannot quietly become permanent. Covers `config.audit` and the
 * `config.policy.advisories` keys that replace it. A list entry carries no
 * reason, so it fails.
 *
 * @internal
 */
final readonly class AuditIgnoreExpiryChecker
{
    /** How far ahead of its date an exception is mentioned. */
    private const string NOTICE = 'P14D';

    /** The `config` paths whose entries are advisory exceptions. */
    private const array SECTIONS = [
        ['audit', 'ignore'],
        ['audit', 'ignore-severity'],
        ['policy', 'advisories', 'ignore-id'],
        ['policy', 'advisories', 'ignore'],
        ['policy', 'advisories', 'ignore-severity'],
    ];

    /** The key that holds the reason where an entry is an object. */
    private const string REASON = 'reason';

    /** The older `config` key for the audit, and the name `policy` gives it. */
    private const string AUDIT = 'audit';

    /** The setting that lets an audit pass when its source does not answer. */
    private const string UNREACHABLE = 'ignore-unreachable';

    /** A date, a semicolon and something after it. */
    private const string EXPIRY = '/^expires:(\d{4})-(\d{2})-(\d{2});\s*\S/';

    /**
     * @param array<int|string, mixed> $composerJson
     * @param string                   $today        `YYYY-MM-DD`
     */
    public function check(array $composerJson, string $today): AuditIgnoreReportDto
    {
        $soon     = new DateTimeImmutable($today)->add(new DateInterval(self::NOTICE))->format('Y-m-d');
        $problems = [];
        $warnings = [];
        foreach (self::SECTIONS as $path) {
            foreach ($this->entries($composerJson, ...$path) as $key => $value) {
                $named = 'config.' . implode('.', $path) . ': ' . (\is_int($key) && \is_string($value) ? $value : $key);
                foreach ($this->reasons($value, \is_int($key)) as $reason) {
                    $date = $this->expiry($reason);
                    if (null === $date) {
                        $problems[] = $named . ': the reason must be "expires:YYYY-MM-DD; why"';
                    } elseif ($date < $today) {
                        $problems[] = $named . ': the exception expired on ' . $date . '; fix the dependency, or renew the date deliberately';
                    } elseif ($date <= $soon) {
                        $warnings[] = $named . ': the exception expires on ' . $date;
                    }
                }
            }
        }

        return new AuditIgnoreReportDto($problems, $warnings);
    }

    /**
     * The settings that make `composer audit` pass over every advisory, or pass
     * when it could not ask for them. None carries a reason, so none can be held
     * to a date.
     *
     * @param array<int|string, mixed> $composerJson
     *
     * @return list<string> each naming its `config` path
     */
    public function switchedOff(array $composerJson): array
    {
        $config     = $composerJson['config']                           ?? null;
        $policy     = \is_array($config) ? $config['policy']            ?? null : null;
        $advisories = \is_array($policy) ? $policy['advisories']        ?? null : null;
        $audit      = \is_array($advisories) ? $advisories[self::AUDIT] ?? null : null;

        $off = match (true) {
            false    === $policy                        => ['config.policy is false'],
            false    === $advisories                    => ['config.policy.advisories is false'],
            'ignore' === $audit, 'report' === $audit    => ['config.policy.advisories.audit is "' . $audit . '"'],
            default                                     => [],
        };

        // Composer reads the older `audit` key only where `policy` leaves this one unset.
        $unreachable = \is_array($policy) ? $policy[self::UNREACHABLE] ?? null : null;
        if (null !== $unreachable) {
            if (\is_array($unreachable) ? \in_array(self::AUDIT, $unreachable, true) : (bool)$unreachable) {
                $off[] = 'config.policy.ignore-unreachable covers the audit';
            }
        } elseif ((bool)($this->entries($composerJson, self::AUDIT)[self::UNREACHABLE] ?? null)) {
            $off[] = 'config.audit.ignore-unreachable is on';
        }

        return $off;
    }

    /**
     * Whether Composer has nowhere to ask for advisories: packagist.org is
     * switched off and no repository of type "composer" stands in for it, so an
     * audit finds nothing whatever is locked.
     *
     * @param array<int|string, mixed> ...$configs every config Composer merges
     */
    public function hasNoAdvisorySource(array ...$configs): bool
    {
        $disabled = false;
        foreach ($configs as $config) {
            $repositories = $config['repositories'] ?? null;
            foreach (\is_array($repositories) ? $repositories : [] as $name => $repository) {
                if (\is_array($repository) && 'composer' === ($repository['type'] ?? null)) {
                    return false;
                }

                $named    = \is_array($repository) ? $repository : [$name => $repository];
                $disabled = $disabled
                    || false === ($named['packagist.org'] ?? null)
                    || false === ($named['packagist'] ?? null);
            }
        }

        return $disabled;
    }

    /**
     * @param array<int|string, mixed> $composerJson
     *
     * @return array<int|string, mixed> what the manifest holds under `config` at the path, or nothing
     */
    private function entries(array $composerJson, string ...$path): array
    {
        $found = $composerJson['config'] ?? null;
        foreach ($path as $key) {
            $found = \is_array($found) ? $found[$key] ?? null : null;
        }

        return \is_array($found) ? $found : [];
    }

    /**
     * The reason of each rule an entry holds: a string, an object with a reason,
     * or a list of such objects for one package. A list entry has none.
     *
     * @return list<mixed>
     */
    private function reasons(mixed $value, bool $listed): array
    {
        if ($listed) {
            return [null];
        }

        if (!\is_array($value)) {
            return [$value];
        }

        $rules = array_is_list($value) ? $value : [$value];
        // Composer ignores an entry whose value is empty, and it states no reason.
        if ([] === $rules) {
            return [null];
        }

        return array_map(static fn (mixed $rule): mixed => \is_array($rule) ? $rule[self::REASON] ?? null : null, $rules);
    }

    /** The date a reason expires on, or null when it states no real date followed by a reason. */
    private function expiry(mixed $reason): ?string
    {
        if (!\is_string($reason) || 1 !== \Safe\preg_match(self::EXPIRY, $reason, $matches) || null === $matches) {
            return null;
        }

        [, $year, $month, $day] = $matches;

        return checkdate((int)$month, (int)$day, (int)$year) ? $year . '-' . $month . '-' . $day : null;
    }
}
