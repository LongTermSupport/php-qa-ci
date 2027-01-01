<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Lane\ComposerChecks;

use LTS\PHPQA\Pipeline\Lane\ComposerChecks\CooldownPolicyChecker;
use LTS\PHPQA\Pipeline\Lane\ComposerChecks\CooldownReport;
use LTS\PHPQA\Pipeline\Lane\ComposerChecks\LockedLinks;
use LTS\PHPQA\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(CooldownPolicyChecker::class)]
#[UsesClass(CooldownReport::class)]
#[UsesClass(LockedLinks::class)]
#[Small]
final class CooldownPolicyCheckerTest extends TestCase
{
    private const string MODERN = 'Composer version 2.11.1 2026-10-30 14:52:10';

    private const string LOCK = '{"packages": [{"name": "thirdparty/lib", "require": {"thirdparty/needed": "^1", "thirdparty/middle": "^1"}}]}';

    private const string STAR = '*';

    private const string OWN_VENDOR_PATTERN = 'acme/' . self::STAR;

    private const string REASON = 'our own packages are released by us, not by a stranger';

    private const string TODAY = '2026-11-02';

    private const string PERIOD = 'period';

    private const string SEVEN_DAYS = '7 days';

    private const string IGNORE = 'ignore';

    private const string NAME = 'name';

    private const string OWN_NAME = 'acme/app';

    private const string CONFIG = 'config';

    private const string POLICY = 'policy';

    private const string COOLDOWN = 'cooldown';

    private const string NOT_IN_FORM = 'not in the required form';

    private const string PERIOD_UNSET = 'period is not set';

    private const string NO_REASON = 'no reason';

    private const string INTERNAL_VENDOR = 'internal';

    private const string OVERRIDE_PACKAGE = 'thirdparty/lib';

    private const string DEPENDENCY_PACKAGE = 'thirdparty/needed';

    private const string ADVISORY = 'CVE-2026-1234';

    private const string OVERRIDE_LISTING = ': CVE-2026-1234, fixed in 1.2.3, remove after 2026-11-20';

    private const string OVERRIDE_REASON = 'SECURITY CVE-2026-1234: fixed in 1.2.3; PR https://example.com/acme/app/pull/7; remove after 2026-11-20';

    #[Test]
    public function aCorrectCooldownProducesNoFindings(): void
    {
        $report = $this->inspect($this->compliant());

        self::assertSame([], $report->problems);
        self::assertSame([], $report->overrides);
    }

    #[Test]
    public function anOlderComposerIsReportedAsNotApplyingTheCooldown(): void
    {
        $report = $this->inspect($this->compliant(), 'Composer version 2.9.5 2026-01-01 00:00:00');

        self::assertCount(1, $report->problems);
        self::assertStringContainsString('Composer 2.9.5 is older than 2.11', $report->problems[0]);
        self::assertStringContainsString('upgrade Composer to 2.11 or newer', $report->problems[0]);
    }

    #[Test]
    public function composerTwoElevenExactlyIsAccepted(): void
    {
        self::assertSame([], $this->inspect($this->compliant(), 'Composer version 2.11.0 2026-10-01 00:00:00')->problems);
    }

    #[Test]
    public function aVersionNobodyCanReadIsAFindingByName(): void
    {
        foreach ([$this->inspect($this->compliant(), 'something else entirely'), $this->inspect($this->compliant(), null)] as $report) {
            self::assertCount(1, $report->problems);
            self::assertStringContainsString('could not read the installed Composer version', $report->problems[0]);
        }
    }

    #[Test]
    public function noPolicyAtAllIsReportedAsNoCooldownConfigured(): void
    {
        $report = $this->inspect([self::NAME => self::OWN_NAME]);

        self::assertCount(1, $report->problems);
        self::assertStringContainsString('no cooldown configured', $report->problems[0]);
        self::assertStringContainsString('"cooldown": {"period": "7 days"', $report->problems[0]);
    }

    /**
     * @param array<string, mixed> $json
     */
    #[Test]
    #[DataProvider('periodNotSet')]
    public function anUnsetOrZeroPeriodIsReported(array $json, string $expected): void
    {
        $joined = implode("\n", $this->inspect($json)->problems);

        self::assertStringContainsString($expected, $joined);
        self::assertStringContainsString('"period": "7 days"', $joined);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function periodNotSet(): iterable
    {
        $ignore = [self::OWN_VENDOR_PATTERN => self::REASON];

        yield 'period missing' => [self::withCooldown([self::IGNORE => $ignore]), self::PERIOD_UNSET];

        yield 'period null' => [self::withCooldown([self::PERIOD => null, self::IGNORE => $ignore]), self::PERIOD_UNSET];

        yield 'period empty string' => [self::withCooldown([self::PERIOD => '', self::IGNORE => $ignore]), self::PERIOD_UNSET];

        yield 'period integer zero' => [self::withCooldown([self::PERIOD => 0, self::IGNORE => $ignore]), 'period is zero'];

        yield 'period zero days' => [self::withCooldown([self::PERIOD => '0 days', self::IGNORE => $ignore]), 'period is zero'];

        yield 'cooldown true without period' => [[self::NAME => self::OWN_NAME, self::CONFIG => [self::POLICY => [self::COOLDOWN => true]]], self::PERIOD_UNSET];
    }

    #[Test]
    public function aPositivePeriodInAnyAcceptedFormIsFine(): void
    {
        foreach (['7 days', '1 week', '24 hours', '3', 604800] as $period) {
            $report = $this->inspect(self::withCooldown([self::PERIOD => $period, self::IGNORE => [self::OWN_VENDOR_PATTERN => self::REASON]]));

            self::assertSame([], $report->problems, 'period ' . var_export($period, true));
        }
    }

    #[Test]
    #[DataProvider('malformedPeriods')]
    public function aPeriodComposerDoesNotAcceptIsAFindingByName(mixed $period): void
    {
        $report = $this->inspect(self::withCooldown([self::PERIOD => $period, self::IGNORE => [self::OWN_VENDOR_PATTERN => self::REASON]]));

        self::assertCount(1, $report->problems);
        self::assertStringContainsString('period is not a form Composer accepts', $report->problems[0]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function malformedPeriods(): iterable
    {
        yield 'array' => [['7 days']];

        yield 'float' => [7.5];

        yield 'boolean' => [true];

        yield 'negative integer' => [-1];

        yield 'relative phrase' => ['tomorrow'];
    }

    /**
     * @param array<string, mixed> $json
     */
    #[Test]
    #[DataProvider('switchedOff')]
    public function aCooldownSwitchedOffInTheFileIsReported(array $json, string $expected): void
    {
        $report = $this->inspect($json);

        self::assertCount(1, $report->problems);
        self::assertStringContainsString($expected, $report->problems[0]);
        self::assertStringContainsString('switches the cooldown off', $report->problems[0]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function switchedOff(): iterable
    {
        yield 'policy false' => [[self::NAME => self::OWN_NAME, self::CONFIG => [self::POLICY => false]], 'config.policy is false'];

        yield 'cooldown false' => [[self::NAME => self::OWN_NAME, self::CONFIG => [self::POLICY => [self::COOLDOWN => false]]], 'config.policy.cooldown is false'];

        yield 'block false' => [
            self::withCooldown([self::PERIOD => self::SEVEN_DAYS, 'block' => false, self::IGNORE => [self::OWN_VENDOR_PATTERN => self::REASON]]),
            'config.policy.cooldown.block is false',
        ];
    }

    #[Test]
    public function aMissingOwnVendorIgnoreIsReportedWithTheCorrectEntry(): void
    {
        $report = $this->inspect(self::withCooldown([self::PERIOD => self::SEVEN_DAYS]));

        self::assertCount(1, $report->problems);
        self::assertStringContainsString('"acme/' . self::STAR . '"', $report->problems[0]);
        self::assertStringContainsString('"ignore": {"acme/' . self::STAR . '": "<why>"}', $report->problems[0]);
    }

    #[Test]
    public function aRootWithoutANameSkipsTheOwnVendorCheck(): void
    {
        $json = self::withCooldown([self::PERIOD => self::SEVEN_DAYS]);
        unset($json[self::NAME]);

        self::assertSame([], $this->inspect($json)->problems);
    }

    #[Test]
    public function aNonStringNameIsTreatedAsNoName(): void
    {
        $json             = self::withCooldown([self::PERIOD => self::SEVEN_DAYS]);
        $json[self::NAME] = [self::OWN_NAME];

        self::assertSame([], $this->inspect($json)->problems);
    }

    #[Test]
    public function anOwnVendorEntryWithoutAReasonIsReported(): void
    {
        foreach ([[self::OWN_VENDOR_PATTERN], [self::OWN_VENDOR_PATTERN => null], [self::OWN_VENDOR_PATTERN => '  ']] as $ignore) {
            $report = $this->withIgnore($ignore);

            self::assertCount(1, $report->problems);
            self::assertStringContainsString(self::NO_REASON, $report->problems[0]);
            self::assertStringContainsString('"acme/' . self::STAR . '"', $report->problems[0]);
        }
    }

    #[Test]
    public function anOwnVendorEntryAsAnObjectNeedsAReasonAndMustApplyToBlocking(): void
    {
        $entry = fn (array $rule): CooldownReport => $this->withIgnore([self::OWN_VENDOR_PATTERN => $rule]);

        $good        = $entry(['reason' => self::REASON]);
        $rules       = $entry([['reason' => self::REASON]]);
        $noReason    = $entry(['constraint' => '^1.0']);
        $auditOnly   = $entry(['reason' => self::REASON, 'on-block' => false]);
        $constrained = $entry(['reason' => self::REASON, 'constraint' => '^1.0']);

        self::assertSame([], $good->problems);
        self::assertSame([], $rules->problems);
        self::assertCount(1, $noReason->problems);
        self::assertCount(1, $auditOnly->problems);
        self::assertCount(1, $constrained->problems);
        self::assertStringContainsString(self::NO_REASON, $noReason->problems[0]);
        self::assertStringContainsString('does not apply when versions are blocked', $auditOnly->problems[0]);
        self::assertStringContainsString('limited to a version constraint', $constrained->problems[0]);
    }

    #[Test]
    public function anIgnoreShapeNobodyRecognisesIsAFindingByName(): void
    {
        foreach (['a string', 5, true] as $ignore) {
            $report = $this->inspect(self::withCooldown([self::PERIOD => self::SEVEN_DAYS, self::IGNORE => $ignore]));

            self::assertCount(1, $report->problems);
            self::assertStringContainsString('ignore has a shape this check does not recognise', $report->problems[0]);
        }

        $entry = $this->withIgnore([self::OWN_VENDOR_PATTERN => 5]);
        self::assertCount(1, $entry->problems);
        self::assertStringContainsString('shape this check does not recognise', $entry->problems[0]);
    }

    #[Test]
    public function aValidSecurityOverrideIsListedAndPasses(): void
    {
        $report = $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON, self::OVERRIDE_PACKAGE => self::OVERRIDE_REASON]);

        self::assertSame([], $report->problems);
        self::assertSame([self::OVERRIDE_PACKAGE . self::OVERRIDE_LISTING], $report->overrides);
    }

    #[Test]
    public function aSecurityOverrideGivenAsAnObjectWithAReasonIsAccepted(): void
    {
        $report = $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON, self::OVERRIDE_PACKAGE => ['reason' => self::OVERRIDE_REASON]]);

        self::assertSame([], $report->problems);
        self::assertCount(1, $report->overrides);
    }

    #[Test]
    public function everyAdvisoryIdFormIsAccepted(): void
    {
        foreach (['CVE-2026-1234', 'GHSA-abcd-1234-wxyz', 'PKSA-ab12-cd34-ef56'] as $advisory) {
            $reason = 'SECURITY ' . $advisory . ': fixed in v2.0.1-rc1; PR http://example.com/p/1; remove after 2026-12-31';

            self::assertSame([], $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON, self::OVERRIDE_PACKAGE => $reason])->problems, $advisory);
        }
    }

    #[Test]
    #[DataProvider('malformedReasons')]
    public function anOverrideWhoseReasonIsNotInTheRequiredFormIsReportedAndStillListed(mixed $reason): void
    {
        $report = $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON, self::OVERRIDE_PACKAGE => $reason]);

        self::assertCount(1, $report->problems);
        self::assertStringContainsString(self::NOT_IN_FORM, $report->problems[0]);
        self::assertStringContainsString('SECURITY <advisory id>: fixed in <version>; PR <url>; remove after <YYYY-MM-DD>', $report->problems[0]);
        self::assertCount(1, $report->overrides);
        self::assertStringContainsString(self::OVERRIDE_PACKAGE, $report->overrides[0]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function malformedReasons(): iterable
    {
        yield 'free text' => ['needed urgently'];

        yield 'no security prefix' => ['CVE-2026-1234: fixed in 1.2.3; PR https://example.com/p/1; remove after 2026-11-20'];

        yield 'bad advisory id' => ['SECURITY BUG-1: fixed in 1.2.3; PR https://example.com/p/1; remove after 2026-11-20'];

        yield 'no version' => ['SECURITY CVE-2026-1234: fixed in ; PR https://example.com/p/1; remove after 2026-11-20'];

        yield 'pr not a url' => ['SECURITY CVE-2026-1234: fixed in 1.2.3; PR #7; remove after 2026-11-20'];

        yield 'no date' => ['SECURITY CVE-2026-1234: fixed in 1.2.3; PR https://example.com/p/1'];

        yield 'trailing text' => ['SECURITY CVE-2026-1234: fixed in 1.2.3; PR https://example.com/p/1; remove after 2026-11-20 maybe'];

        yield 'null' => [null];

        yield 'empty' => [''];
    }

    #[Test]
    public function anOverrideInTheListFormHasNoReasonAndIsReported(): void
    {
        $report = $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON, self::OVERRIDE_PACKAGE]);

        self::assertCount(1, $report->problems);
        self::assertStringContainsString(self::NOT_IN_FORM, $report->problems[0]);
    }

    #[Test]
    public function anOverrideNamingAGlobIsReportedEvenWithAValidReason(): void
    {
        $report = $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON, 'thirdparty/' . self::STAR => self::OVERRIDE_REASON]);

        self::assertCount(1, $report->problems);
        self::assertStringContainsString('is a glob', $report->problems[0]);
        self::assertStringContainsString('only an internal vendor may be exempted by a glob', $report->problems[0]);
        self::assertCount(1, $report->overrides);
    }

    #[Test]
    public function anExpiredOverrideIsReported(): void
    {
        $report = $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON, self::OVERRIDE_PACKAGE => self::OVERRIDE_REASON], '2026-11-21');

        self::assertCount(1, $report->problems);
        self::assertStringContainsString('2026-11-20 has passed', $report->problems[0]);
        self::assertStringContainsString('remove the entry', $report->problems[0]);
        self::assertCount(1, $report->overrides);
    }

    #[Test]
    public function anOverrideWhoseDateIsTodayIsNotExpired(): void
    {
        $report = $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON, self::OVERRIDE_PACKAGE => self::OVERRIDE_REASON], '2026-11-20');

        self::assertSame([], $report->problems);
    }

    #[Test]
    public function anInvalidCalendarDateIsReported(): void
    {
        $reason = 'SECURITY CVE-2026-1234: fixed in 1.2.3; PR https://example.com/p/1; remove after 2026-02-30';

        $report = $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON, self::OVERRIDE_PACKAGE => $reason]);

        self::assertCount(1, $report->problems);
        self::assertStringContainsString('2026-02-30 is not a valid calendar date', $report->problems[0]);
    }

    #[Test]
    public function anInternalVendorGlobNeedsNoSecurityForm(): void
    {
        $report = $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON], self::TODAY);

        self::assertSame([], $report->problems);
        self::assertSame([], $report->overrides);
    }

    #[Test]
    public function aConfiguredInternalVendorMustAlsoBeExemptedWithAReason(): void
    {
        $missing = $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON], self::TODAY, self::INTERNAL_VENDOR);

        self::assertCount(1, $missing->problems);
        self::assertStringContainsString('"' . self::INTERNAL_VENDOR . '/' . self::STAR . '"', $missing->problems[0]);

        $present = $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON, self::INTERNAL_VENDOR . '/' . self::STAR => self::REASON], self::TODAY, self::INTERNAL_VENDOR);
        self::assertSame([], $present->problems);
        self::assertSame([], $present->overrides);

        $noReason = $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON, self::INTERNAL_VENDOR . '/' . self::STAR => ''], self::TODAY, self::INTERNAL_VENDOR);
        self::assertCount(1, $noReason->problems);
        self::assertStringContainsString(self::NO_REASON, $noReason->problems[0]);
    }

    #[Test]
    public function aConfiguredInternalVendorIsCheckedWithoutARootName(): void
    {
        $json = self::withCooldown([self::PERIOD => self::SEVEN_DAYS]);
        unset($json[self::NAME]);

        $report = $this->inspect($json, self::MODERN, self::TODAY, self::INTERNAL_VENDOR);

        self::assertCount(1, $report->problems);
        self::assertStringContainsString('"' . self::INTERNAL_VENDOR . '/' . self::STAR . '"', $report->problems[0]);
    }

    #[Test]
    public function theRootVendorListedAsInternalIsNotCheckedTwice(): void
    {
        $report = $this->withIgnore([], self::TODAY, 'acme');

        self::assertCount(1, $report->problems);
    }

    #[Test]
    public function anIgnoreEntryOfAnUnrecognisedShapeIsAnOverrideFindingByName(): void
    {
        foreach ([5, true, [[self::OVERRIDE_REASON]]] as $entry) {
            $report = $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON, self::OVERRIDE_PACKAGE => $entry]);

            self::assertCount(1, $report->problems);
            self::assertStringContainsString('shape this check does not recognise', $report->problems[0]);
            self::assertSame([self::OVERRIDE_PACKAGE . ': (shape not recognised)'], $report->overrides);
        }
    }

    #[Test]
    public function anOverrideGivenAsAListOfRuleObjectsIsJudgedLikeAnInternalVendorEntry(): void
    {
        $report = $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON, self::OVERRIDE_PACKAGE => [['reason' => self::OVERRIDE_REASON]]]);

        self::assertSame([], $report->problems);
        self::assertSame([self::OVERRIDE_PACKAGE . self::OVERRIDE_LISTING], $report->overrides);
    }

    #[Test]
    public function anOverrideListWhoseOnlyRuleHasNoUsableReasonIsReportedAsNotInTheRequiredForm(): void
    {
        $report = $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON, self::OVERRIDE_PACKAGE => [['reason' => 'needed urgently']]]);

        self::assertCount(1, $report->problems);
        self::assertStringContainsString(self::NOT_IN_FORM, $report->problems[0]);
    }

    #[Test]
    public function anOverrideThatDoesNotApplyWhenVersionsAreBlockedIsReportedAndStillListed(): void
    {
        $report = $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON, self::OVERRIDE_PACKAGE => ['reason' => self::OVERRIDE_REASON, 'on-block' => false]]);

        self::assertCount(1, $report->problems);
        self::assertStringContainsString('does not apply when versions are blocked', $report->problems[0]);
        self::assertStringContainsString(self::OVERRIDE_PACKAGE, $report->problems[0]);
        self::assertCount(1, $report->overrides);
    }

    #[Test]
    public function anOverrideNarrowedByAConstraintIsReportedAsNotAPlainExactNameEntry(): void
    {
        $report = $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON, self::OVERRIDE_PACKAGE => ['reason' => self::OVERRIDE_REASON, 'constraint' => '^1.2']]);

        self::assertCount(1, $report->problems);
        self::assertStringContainsString('limited to a version constraint', $report->problems[0]);
        self::assertStringContainsString('a security override must be a plain exact-name entry', $report->problems[0]);
        self::assertCount(1, $report->overrides);
    }

    #[Test]
    public function aValidRuleInAnOverrideListIsEnoughLikeForAnInternalVendor(): void
    {
        $report = $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON, self::OVERRIDE_PACKAGE => [['reason' => self::OVERRIDE_REASON, 'on-block' => false], ['reason' => self::OVERRIDE_REASON]]]);

        self::assertSame([], $report->problems);
    }

    #[Test]
    public function aLaterRuleWithAUsableReasonIsChosenOverAnEarlierRuleWithNone(): void
    {
        $report = $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON, self::OVERRIDE_PACKAGE => [['on-block' => true], ['reason' => self::OVERRIDE_REASON]]]);

        self::assertSame([], $report->problems);
        self::assertSame([self::OVERRIDE_PACKAGE . self::OVERRIDE_LISTING], $report->overrides);
    }

    #[Test]
    public function anOverrideListOfOnlyReasonlessRulesIsAFindingByName(): void
    {
        $report = $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON, self::OVERRIDE_PACKAGE => [['on-block' => true], ['reason' => '']]]);

        self::assertCount(1, $report->problems);
        self::assertStringContainsString(self::NOT_IN_FORM, $report->problems[0]);
        self::assertCount(1, $report->overrides);
    }

    #[Test]
    #[DataProvider('malformedPackageNames')]
    public function aMalformedPackageNameInTheRootIsNotReportedAsAVendorThatDoesNotExist(string $name): void
    {
        $json             = self::withCooldown([self::PERIOD => self::SEVEN_DAYS]);
        $json[self::NAME] = $name;

        $report = $this->inspect($json);

        self::assertSame([], $report->problems);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedPackageNames(): iterable
    {
        yield 'empty vendor' => ['/x'];

        yield 'empty package' => ['x/'];

        yield 'only a slash' => ['/'];
    }

    #[Test]
    public function theSecurityKeywordIsMatchedExactlyAndTheReasonEndsWhereTheDateEnds(): void
    {
        foreach ([
            'security CVE-2026-1234: fixed in 1.2.3; PR https://example.com/p/1; remove after 2026-11-20',
            'SECURITY cve-2026-1234: fixed in 1.2.3; PR https://example.com/p/1; remove after 2026-11-20',
            'SECURITY CVE-2026-1234: Fixed in 1.2.3; PR https://example.com/p/1; remove after 2026-11-20',
            self::OVERRIDE_REASON . "\n",
        ] as $reason) {
            $report = $this->withIgnore([self::OWN_VENDOR_PATTERN => self::REASON, self::OVERRIDE_PACKAGE => $reason]);

            self::assertCount(1, $report->problems, $reason);
            self::assertStringContainsString(self::NOT_IN_FORM, $report->problems[0]);
        }
    }

    /**
     * @param array<string, mixed> $json
     */
    #[Test]
    #[DataProvider('malformedShapes')]
    public function aMalformedConfigShapeIsAFindingByNameAndNeverAnError(array $json): void
    {
        $report = $this->inspect($json);

        self::assertCount(1, $report->problems);
        self::assertStringContainsString('has a shape this check does not recognise', $report->problems[0]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function malformedShapes(): iterable
    {
        yield 'config a string' => [[self::NAME => self::OWN_NAME, self::CONFIG => 'nope']];

        yield 'config an integer' => [[self::NAME => self::OWN_NAME, self::CONFIG => 5]];

        yield 'policy a string' => [[self::NAME => self::OWN_NAME, self::CONFIG => [self::POLICY => 'strict']]];

        yield 'cooldown a string' => [[self::NAME => self::OWN_NAME, self::CONFIG => [self::POLICY => [self::COOLDOWN => self::SEVEN_DAYS]]]];
    }

    #[Test]
    public function severalFindingsAreAllReportedTogether(): void
    {
        $report = $this->inspect(self::withCooldown(['block' => false]), 'Composer version 2.10.0 2026-01-01');

        self::assertCount(4, $report->problems);
    }

    /** The installed Composer is the first thing the report says: nothing in the file matters if the cooldown cannot apply. */
    #[Test]
    public function theComposerVersionFindingComesBeforeTheFindingsOfThePolicy(): void
    {
        $report = $this->inspect(self::withCooldown(['block' => false]), 'Composer version 2.10.0 2026-01-01');

        self::assertStringContainsString('Composer 2.10.0 is older than 2.11', $report->problems[0]);
        self::assertStringNotContainsString('Composer 2.10.0 is older than 2.11', $report->problems[1]);
    }

    #[Test]
    public function aPackageMovedByAnOverriddenOneSaysSoAndIsListed(): void
    {
        $report = $this->withIgnore([
            self::OWN_VENDOR_PATTERN => self::REASON,
            self::DEPENDENCY_PACKAGE => self::dependencyReason(self::OVERRIDE_PACKAGE, self::ADVISORY),
            self::OVERRIDE_PACKAGE   => self::OVERRIDE_REASON,
        ]);

        self::assertSame([], $report->problems);
        self::assertSame([
            self::DEPENDENCY_PACKAGE . ': dependency of ' . self::OVERRIDE_PACKAGE . ' CVE-2026-1234, fixed in 1.2.3, remove after 2026-11-20',
            self::OVERRIDE_PACKAGE . self::OVERRIDE_LISTING,
        ], $report->overrides);
    }

    /**
     * @param array<string, string> $others
     */
    #[Test]
    #[DataProvider('unjustifiedDependencies')]
    public function aDependencyReasonWithoutTheOverrideThatJustifiesItIsReported(array $others, string $parent, string $advisory): void
    {
        $report = $this->withIgnore([
            self::OWN_VENDOR_PATTERN => self::REASON,
            self::DEPENDENCY_PACKAGE => self::dependencyReason($parent, $advisory),
            ...$others,
        ]);

        self::assertSame([
            'the ignore entry "' . self::DEPENDENCY_PACKAGE . '" says it moves for ' . $parent . ' ' . $advisory
                . ', but no entry here overrides ' . $parent . ' for that advisory itself. TO FIX: add that override, or remove this entry.',
        ], $report->problems);
    }

    /**
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function unjustifiedDependencies(): iterable
    {
        yield 'no such entry' => [[], self::OVERRIDE_PACKAGE, self::ADVISORY];

        yield 'another advisory' => [[self::OVERRIDE_PACKAGE => self::OVERRIDE_REASON], self::OVERRIDE_PACKAGE, 'CVE-2026-9999'];

        yield 'itself' => [[], self::DEPENDENCY_PACKAGE, self::ADVISORY];

        yield 'the parent is an internal vendor glob' => [[self::OWN_VENDOR_PATTERN => self::OVERRIDE_REASON], self::OWN_VENDOR_PATTERN, self::ADVISORY];

        yield 'the parent is only a dependency' => [
            [
                'thirdparty/middle'      => self::dependencyReason(self::OVERRIDE_PACKAGE, self::ADVISORY),
                self::OVERRIDE_PACKAGE   => self::OVERRIDE_REASON,
            ],
            'thirdparty/middle',
            self::ADVISORY,
        ];
    }

    /** With nothing to show that the two packages are related, naming a real override must not excuse one. */
    #[Test]
    public function aDependencyReasonNothingShowsIsTrueIsReported(): void
    {
        $report = $this->withIgnore([
            self::OWN_VENDOR_PATTERN => self::REASON,
            'unrelated/package'      => self::dependencyReason(self::OVERRIDE_PACKAGE, self::ADVISORY),
            self::OVERRIDE_PACKAGE   => self::OVERRIDE_REASON,
        ]);

        self::assertSame([
            'the ignore entry "unrelated/package" says it moves for ' . self::OVERRIDE_PACKAGE
                . ', but composer.lock does not show that: neither ' . self::OVERRIDE_PACKAGE
                . ' nor anything it requires names unrelated/package in require or conflict. TO FIX: lock the fixed release of '
                . self::OVERRIDE_PACKAGE . ', or remove this entry.',
        ], $report->problems);
    }

    #[Test]
    public function aDependencyReasonCannotBeCheckedWithoutALockAndSoIsReported(): void
    {
        $report = new CooldownPolicyChecker()->check(
            self::withCooldown([self::PERIOD => self::SEVEN_DAYS, self::IGNORE => [
                self::OWN_VENDOR_PATTERN => self::REASON,
                self::DEPENDENCY_PACKAGE => self::dependencyReason(self::OVERRIDE_PACKAGE, self::ADVISORY),
                self::OVERRIDE_PACKAGE   => self::OVERRIDE_REASON,
            ]]),
            self::MODERN,
            self::TODAY,
            LockedLinks::fromLockFile(__DIR__ . '/no-such-directory/composer.lock'),
        );

        self::assertSame([
            'the ignore entry "' . self::DEPENDENCY_PACKAGE . '" says it moves for ' . self::OVERRIDE_PACKAGE
                . ', but that cannot be checked: there is no composer.lock. TO FIX: keep a readable composer.lock beside composer.json, or remove this entry.',
        ], $report->problems);
    }

    private static function dependencyReason(string $parent, string $advisory): string
    {
        return 'SECURITY dependency of ' . $parent . ' ' . $advisory . ': fixed in 1.2.3; PR https://example.com/acme/app/pull/7; remove after 2026-11-20';
    }

    /**
     * @return array<string, mixed>
     */
    private function compliant(): array
    {
        return self::withCooldown([
            self::PERIOD => self::SEVEN_DAYS,
            self::IGNORE => [self::OWN_VENDOR_PATTERN => self::REASON],
        ]);
    }

    /**
     * @param array<string, mixed> $cooldown
     *
     * @return array<string, mixed>
     */
    private static function withCooldown(array $cooldown): array
    {
        return [self::NAME => self::OWN_NAME, self::CONFIG => [self::POLICY => [self::COOLDOWN => $cooldown]]];
    }

    /**
     * @param array<array-key, mixed> $json
     */
    private function inspect(array $json, ?string $version = self::MODERN, string $today = self::TODAY, string ...$internalVendors): CooldownReport
    {
        return new CooldownPolicyChecker()->check($json, $version, $today, $this->locked(), ...$internalVendors);
    }

    /** A lock in which the overridden package requires the one a dependency reason is given for. */
    private function locked(): LockedLinks
    {
        $directory = TempDir::create('phpqaci-cooldown-lock');
        $links     = LockedLinks::fromLockFile($directory->write('composer.lock', self::LOCK));
        $directory->remove();

        return $links;
    }

    /**
     * @param array<array-key, mixed> $ignore
     */
    private function withIgnore(array $ignore, string $today = self::TODAY, string ...$internalVendors): CooldownReport
    {
        return $this->inspect(self::withCooldown([self::PERIOD => self::SEVEN_DAYS, self::IGNORE => $ignore]), self::MODERN, $today, ...$internalVendors);
    }
}
