<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Lane\ComposerChecks;

use LTS\PHPQA\Pipeline\Lane\ComposerChecks\AuditIgnoreExpiryChecker;
use LTS\PHPQA\Pipeline\Lane\ComposerChecks\Dto\AuditIgnoreReportDto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(AuditIgnoreExpiryChecker::class)]
#[UsesClass(AuditIgnoreReportDto::class)]
#[Small]
final class AuditIgnoreExpiryCheckerTest extends TestCase
{
    private const string TODAY = '2030-06-15';

    private const string ID = 'GHSA-aaaa-bbbb-cccc';

    private const string LATER = 'expires:2030-12-31; waits for a major upgrade';

    private const string CONFIG = 'config';

    private const string AUDIT = 'audit';

    private const string IGNORE = 'ignore';

    private const string POLICY = 'policy';

    private const string ADVISORIES = 'advisories';

    private const string IGNORE_ID = 'ignore-id';

    private const string REASON = 'reason';

    private const string UNREACHABLE = 'ignore-unreachable';

    private const string NAMED = 'config.audit.ignore: ' . self::ID;

    private const string NO_EXPIRY = self::NAMED . ': the reason must be "expires:YYYY-MM-DD; why"';

    /** @param array<string, mixed> $config */
    #[Test]
    #[DataProvider('switches')]
    public function aSettingThatSwitchesAuditingOffIsNamed(array $config, string $named): void
    {
        self::assertSame([$named], new AuditIgnoreExpiryChecker()->switchedOff([self::CONFIG => $config]));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function switches(): iterable
    {
        yield 'no policy' => [[self::POLICY => false], 'config.policy is false'];
        yield 'no advisory policy' => [[self::POLICY => [self::ADVISORIES => false]], 'config.policy.advisories is false'];
        yield 'advisories ignored' => [[self::POLICY => [self::ADVISORIES => [self::AUDIT => self::IGNORE]]], 'config.policy.advisories.audit is "ignore"'];
        yield 'advisories only reported' => [[self::POLICY => [self::ADVISORIES => [self::AUDIT => 'report']]], 'config.policy.advisories.audit is "report"'];
        yield 'any unreachable source ignored' => [[self::POLICY => [self::UNREACHABLE => true]], 'config.policy.ignore-unreachable covers the audit'];
        yield 'unreachable audit source ignored' => [[self::POLICY => [self::UNREACHABLE => ['install', self::AUDIT]]], 'config.policy.ignore-unreachable covers the audit'];
        yield 'unreachable ignored the old way' => [[self::AUDIT => [self::UNREACHABLE => true]], 'config.audit.ignore-unreachable is on'];
    }

    #[Test]
    public function aPolicyThatStillFailsOnAdvisoriesSwitchesNothingOff(): void
    {
        $checker = new AuditIgnoreExpiryChecker();

        self::assertSame([], $checker->switchedOff([]));
        self::assertSame([], $checker->switchedOff([self::CONFIG => [self::POLICY => [self::UNREACHABLE => ['install']]]]));
        self::assertSame([], $checker->switchedOff([self::CONFIG => [self::POLICY => [self::UNREACHABLE => false], self::AUDIT => [self::UNREACHABLE => true]]]));
        self::assertSame([], $checker->switchedOff([self::CONFIG => [self::POLICY => [self::ADVISORIES => [self::AUDIT => 'fail']]]]));
    }

    #[Test]
    public function aManifestThatIgnoresNothingHasNothingToSay(): void
    {
        $report = new AuditIgnoreExpiryChecker()->check([self::CONFIG => ['sort-packages' => true]], self::TODAY);

        self::assertSame([], $report->problems);
        self::assertSame([], $report->warnings);
    }

    /**
     * @param array<string, mixed> $manifest
     * @param array<string, mixed> $global
     */
    #[Test]
    #[DataProvider('repositorySettings')]
    public function packagistSwitchedOffWithNoStandInLeavesNoAdvisorySource(array $manifest, array $global, bool $none): void
    {
        self::assertSame($none, new AuditIgnoreExpiryChecker()->hasNoAdvisorySource($manifest, $global));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, bool}> */
    public static function repositorySettings(): iterable
    {
        $mirror = ['type' => 'composer', 'url' => 'https://example.test'];
        $path   = ['type' => 'path', 'url' => '../lib'];

        yield 'nothing said' => [[], [], false];
        yield 'off in an object' => [['repositories' => ['packagist.org' => false]], [], true];
        yield 'off in a list' => [['repositories' => [['packagist.org' => false], $path]], [], true];
        yield 'off under the short name' => [[], ['repositories' => ['packagist' => false]], true];
        yield 'off, with a mirror in the project' => [['repositories' => [$mirror]], ['repositories' => ['packagist.org' => false]], false];
        yield 'off, with a mirror globally' => [['repositories' => ['packagist.org' => false]], ['repositories' => ['mirror' => $mirror]], false];
    }

    #[Test]
    public function aManifestWithoutConfigHasNothingToSay(): void
    {
        self::assertSame([], new AuditIgnoreExpiryChecker()->check([], self::TODAY)->problems);
    }

    #[Test]
    #[DataProvider('reasonsWithoutAUsableExpiry')]
    public function aReasonWithoutAUsableExpiryIsNamed(string $reason): void
    {
        self::assertSame([self::NO_EXPIRY], $this->audit([self::ID => $reason])->problems);
    }

    /** @return iterable<string, array{string}> */
    public static function reasonsWithoutAUsableExpiry(): iterable
    {
        yield 'no date' => ['waits for a major upgrade'];

        yield 'date not first' => ['see expires:2030-12-31; waits'];

        yield 'no separator' => ['expires:2030-12-31 waits'];

        yield 'nothing after the date' => ['expires:2030-12-31;   '];

        yield 'no such day' => ['expires:2030-02-30; waits'];

        yield 'short date' => ['expires:2030-6-1; waits'];
    }

    #[Test]
    public function anEmptyObjectOrListGivesNoReason(): void
    {
        self::assertSame([self::NO_EXPIRY], $this->audit([self::ID => []])->problems);
    }

    #[Test]
    public function theListFormGivesNoReasonSoEveryEntryIsNamed(): void
    {
        self::assertSame(
            [self::NO_EXPIRY, 'config.audit.ignore: CVE-2030-1: the reason must be "expires:YYYY-MM-DD; why"'],
            $this->audit([self::ID, 'CVE-2030-1'])->problems,
        );
    }

    #[Test]
    public function aDateBeforeTodayHasExpired(): void
    {
        self::assertSame(
            [self::NAMED . ': the exception expired on 2030-06-14; fix the dependency, or renew the date deliberately'],
            $this->audit([self::ID => 'expires:2030-06-14; waits'])->problems,
        );
    }

    #[Test]
    #[DataProvider('datesStillInForce')]
    public function aDateStillInForcePassesAndOneWithinAFortnightIsSaid(string $date, int $warnings): void
    {
        $report = $this->audit([self::ID => 'expires:' . $date . '; waits']);

        self::assertSame([], $report->problems);
        self::assertCount($warnings, $report->warnings);
    }

    /** @return iterable<string, array{string, int}> */
    public static function datesStillInForce(): iterable
    {
        yield 'today' => ['2030-06-15', 1];

        yield 'fourteen days ahead' => ['2030-06-29', 1];

        yield 'fifteen days ahead' => ['2030-06-30', 0];
    }

    #[Test]
    public function theWarningNamesTheEntryAndItsDate(): void
    {
        self::assertSame(
            [self::NAMED . ': the exception expires on 2030-06-20'],
            $this->audit([self::ID => 'expires:2030-06-20; waits'])->warnings,
        );
    }

    #[Test]
    public function theReasonMayBeInAnObjectOrInEachOfAListOfObjects(): void
    {
        $report = $this->policy(self::IGNORE, [
            'acme/one'   => ['on-block' => false, self::REASON => self::LATER],
            'acme/two'   => [['constraint' => '^1.0', self::REASON => self::LATER], ['constraint' => '^2.0']],
            'acme/three' => ['constraint' => '^3.0'],
        ]);

        self::assertSame(
            [
                'config.policy.advisories.ignore: acme/two: the reason must be "expires:YYYY-MM-DD; why"',
                'config.policy.advisories.ignore: acme/three: the reason must be "expires:YYYY-MM-DD; why"',
            ],
            $report->problems,
        );
    }

    /** @param array<string, mixed> $config */
    #[Test]
    #[DataProvider('everyPlaceAnAdvisoryCanBeIgnored')]
    public function everyPlaceAnAdvisoryCanBeIgnoredIsHeldToTheSameRule(array $config, string $named): void
    {
        self::assertSame(
            [$named . ': the reason must be "expires:YYYY-MM-DD; why"'],
            new AuditIgnoreExpiryChecker()->check([self::CONFIG => $config], self::TODAY)->problems,
        );
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function everyPlaceAnAdvisoryCanBeIgnored(): iterable
    {
        yield 'audit severity' => [[self::AUDIT => ['ignore-severity' => ['low']]], 'config.audit.ignore-severity: low'];

        yield 'policy ids' => [[self::POLICY => [self::ADVISORIES => [self::IGNORE_ID => [self::ID]]]], 'config.policy.advisories.ignore-id: ' . self::ID];

        yield 'policy packages' => [[self::POLICY => [self::ADVISORIES => [self::IGNORE => ['acme/one']]]], 'config.policy.advisories.ignore: acme/one'];

        yield 'policy severity' => [[self::POLICY => [self::ADVISORIES => ['ignore-severity' => ['low']]]], 'config.policy.advisories.ignore-severity: low'];
    }

    /** @param array<int|string, mixed> $ignore */
    private function audit(array $ignore): AuditIgnoreReportDto
    {
        return new AuditIgnoreExpiryChecker()->check([self::CONFIG => [self::AUDIT => [self::IGNORE => $ignore]]], self::TODAY);
    }

    /** @param array<int|string, mixed> $ignore */
    private function policy(string $key, array $ignore): AuditIgnoreReportDto
    {
        return new AuditIgnoreExpiryChecker()->check([self::CONFIG => [self::POLICY => [self::ADVISORIES => [$key => $ignore]]]], self::TODAY);
    }
}
