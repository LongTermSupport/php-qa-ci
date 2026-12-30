<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\VersionPins;

use LTS\PHPQA\Pipeline\Tool\Dto\PhaseDto;
use LTS\PHPQA\Pipeline\Tool\PhaseEnum;
use LTS\PHPQA\VersionPins\PhpUnitConfigDetector;
use LTS\PHPQA\VersionPins\SafeScanFilesDetector;
use LTS\PHPQA\VersionPins\VersionPinsCheck;
use LTS\PHPQA\VersionPins\WorkflowBaseGateDetector;
use LTS\PHPQA\VersionPins\WorkflowPhaseGroupsDetector;
use LTS\PHPQA\VersionPins\WorkflowPhpVersionDetector;
use LTS\PHPQA\VersionPins\WorkflowTriggerReader;
use LTS\PHPQA\VersionPins\WorkflowYamlText;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use PHPUnit\Runner\Version;

/**
 * @internal
 */
#[CoversClass(VersionPinsCheck::class)]
#[UsesClass(PhpUnitConfigDetector::class)]
#[UsesClass(SafeScanFilesDetector::class)]
#[UsesClass(WorkflowPhpVersionDetector::class)]
#[UsesClass(WorkflowBaseGateDetector::class)]
#[UsesClass(WorkflowTriggerReader::class)]
#[UsesClass(WorkflowYamlText::class)]
#[UsesClass(WorkflowPhaseGroupsDetector::class)]
#[UsesClass(PhaseEnum::class)]
#[UsesClass(PhaseDto::class)]
#[Small]
final class VersionPinsCheckTest extends TestCase
{
    private const string PROJECTS = __DIR__ . '/../../assets/versionPins/project';

    private const string CURRENT = self::PROJECTS . '/current';

    private const string STALE = self::PROJECTS . '/stale';

    private const string GROUPS = self::PROJECTS . '/groups';

    private const string YAML = self::PROJECTS . '/yaml';

    private const string BOTH = self::PROJECTS . '/both';

    private const string TARGET = self::PROJECTS . '/target';

    private const string PHPUNIT_XML = '/qaConfig/phpunit.xml';

    private const string CRC_JSON = '/qaConfig/composerRequireChecker.json';

    #[Test]
    public function itReturnsZeroAndPrintsTheExactOkMessageWhenEveryPinAgrees(): void
    {
        self::expectOutputString('Version pins agree with the toolchain in use (PHPUnit 13.3.2, PHP 8.5) and pull request workflows gate on an up-to-date base: phpunit.xml, safe scan-files, GitHub Actions workflows — OK.' . \PHP_EOL);
        self::assertSame(0, $this->check()->run(self::CURRENT, self::CURRENT . self::PHPUNIT_XML, self::CURRENT . self::CRC_JSON));
    }

    #[Test]
    public function itReturnsOneAndPrintsEveryStalePinFromAllThreeSourcesInOneBlock(): void
    {
        $phpunit = self::STALE . self::PHPUNIT_XML;
        $crc     = self::STALE . self::CRC_JSON;

        $expected = \PHP_EOL . 'ERROR — the QA configuration does not match the toolchain in use, or a pull request workflow has no up-to-date-base gate' . \PHP_EOL
            . '------------------------------------------------------------------------------------------------------------------' . \PHP_EOL
            . 'Installed: PHPUnit 13.3.2, PHP 8.5' . \PHP_EOL . \PHP_EOL
            . '  - phpunit.xml (' . $phpunit . '): xsi:noNamespaceSchemaLocation points at the PHPUnit 10 schema but PHPUnit 13.3.2 is installed; set it to https://schema.phpunit.de/13.3/phpunit.xsd' . \PHP_EOL
            . '  - phpunit.xml (' . $phpunit . '): SYMFONY_PHPUNIT_VERSION pins PHPUnit 10 but PHPUnit 13.3.2 is installed; set the pin to 13.3 or remove it' . \PHP_EOL
            . '  - composerRequireChecker.json (' . $crc . '): "vendor/thecodingmachine/safe/generated/8.2/array.php": on PHP 8.5 safe loads generated/8.4/array.php, not the 8.2 one; replace the entry with "vendor/thecodingmachine/safe/generated/8.4/array.php"' . \PHP_EOL
            . '  - composerRequireChecker.json (' . $crc . '): "vendor/thecodingmachine/safe/generated/8.4/exec.php": on PHP 8.5 safe loads generated/8.2/exec.php, not the 8.4 one; replace the entry with "vendor/thecodingmachine/safe/generated/8.2/exec.php"' . \PHP_EOL
            . '  - .github/workflows/pr.yml: runs on pull_request but has no up-to-date-with-base gate: add a step that fails when `git merge-base --is-ancestor "origin/${BASE_REF}" "${HEAD_SHA}"` is false, with BASE_REF set from github.event.pull_request.base.ref' . \PHP_EOL
            . '  - templates/github-actions/autofix.yml: the PHP version detection list [8.4, 8.3] cannot select PHP 8.5, which composer.json requires; add 8.5 to the list' . \PHP_EOL
            . '  - templates/github-actions/autofix.yml: the fallback PHP version is 8.3 but composer.json requires 8.5; set the default to 8.5' . \PHP_EOL
            . '  - templates/github-actions/php-qa-ci.yml differs from .github/workflows/qa.yml; the shipped consumer template must stay identical to the workflow this repository runs' . \PHP_EOL
            . \PHP_EOL . '🪪  ' . VersionPinsCheck::IDENTIFIER . '  (vendor/bin/rule-doc ' . VersionPinsCheck::IDENTIFIER . ')' . \PHP_EOL;

        self::expectOutputString($expected);
        self::assertSame(1, $this->check()->run(self::STALE, $phpunit, $crc));
    }

    #[Test]
    public function aShippedTemplateThatSelectsPhaseGroupsMustRunEachOrSayWhyNot(): void
    {
        $expected = \PHP_EOL . 'ERROR — the QA configuration does not match the toolchain in use, or a pull request workflow has no up-to-date-base gate' . \PHP_EOL
            . '------------------------------------------------------------------------------------------------------------------' . \PHP_EOL
            . 'Installed: PHPUnit 13.3.2, PHP 8.5' . \PHP_EOL . \PHP_EOL
            . '  - templates/github-actions/gate.yml: runs qa phase groups but not allLints: add a step that runs `qa -t allLints`, or say why it is left out with a comment line `# qa-phase-deferred: allLints - <reason>`' . \PHP_EOL
            . '  - templates/github-actions/gate.yml: runs qa phase groups but not allTests: add a step that runs `qa -t allTests`, or say why it is left out with a comment line `# qa-phase-deferred: allTests - <reason>`' . \PHP_EOL
            . \PHP_EOL . '🪪  ' . VersionPinsCheck::IDENTIFIER . '  (vendor/bin/rule-doc ' . VersionPinsCheck::IDENTIFIER . ')' . \PHP_EOL;

        self::expectOutputString($expected);
        self::assertSame(1, $this->check()->run(self::GROUPS, self::CURRENT . self::PHPUNIT_XML, self::CURRENT . self::CRC_JSON));
    }

    #[Test]
    public function aProjectsOwnWorkflowMayRunOnlySomeOfThePhaseGroups(): void
    {
        $this->expectOutputRegex('#^(?!.*own\.yml)#s');
        self::assertSame(1, $this->check()->run(self::GROUPS, self::CURRENT . self::PHPUNIT_XML, self::CURRENT . self::CRC_JSON));
    }

    #[Test]
    public function aWorkflowAndATemplateWrittenAsYamlAreJudgedAsMuchAsOnesWrittenAsYml(): void
    {
        $this->expectOutputRegex('#\.github/workflows/pr\.yaml: runs on pull_request but has no up-to-date-with-base gate.*templates/github-actions/autofix\.yaml: the PHP version detection list \[8\.4, 8\.3\] cannot select PHP 8\.5#s');
        self::assertSame(1, $this->check()->run(self::YAML, self::CURRENT . self::PHPUNIT_XML, self::CURRENT . self::CRC_JSON));
    }

    #[Test]
    public function ymlAndYamlWorkflowsAreReportedTogetherInNameOrderAndNeitherAnotherSuffixNorASubdirectoryIsRead(): void
    {
        $this->expectOutputRegex('#^(?!.*(?:old\.yaml\.html|off\.yml\.xml|nested\.yaml))(?=.*workflows/a-first\.yml: runs.*workflows/b-second\.yaml: runs.*workflows/c-third\.yml: runs.*workflows/same\.yaml: runs.*workflows/same\.yml: runs)#s');
        self::assertSame(1, $this->check()->run(self::BOTH, self::CURRENT . self::PHPUNIT_XML, self::CURRENT . self::CRC_JSON));
    }

    #[Test]
    public function aPullRequestTargetWorkflowThatInstallsIsAskedForTheGateAndOneThatOnlyLabelsIsNot(): void
    {
        $this->expectOutputRegex('#^(?!.*label\.yml)(?=.*workflows/target\.yml: runs on pull_request_target and installs or runs code but has no up-to-date-with-base gate)#s');
        self::assertSame(1, $this->check()->run(self::TARGET, self::CURRENT . self::PHPUNIT_XML, self::CURRENT . self::CRC_JSON));
    }

    #[Test]
    public function aMissingConfigFileIsReportedAsAPinProblemNotACrash(): void
    {
        $this->expectOutputRegex('#phpunit\.xml: config path does not exist: .*nope\.xml.*composerRequireChecker\.json: config path does not exist: .*nope\.json#s');
        self::assertSame(1, $this->check()->run(self::CURRENT, self::CURRENT . '/nope.xml', self::CURRENT . '/nope.json'));
    }

    #[Test]
    public function invalidJsonAndANonListScanFilesAreReported(): void
    {
        $this->expectOutputRegex('#not valid JSON \(Syntax error near location 1:3\)#');
        self::assertSame(1, $this->check()->run(self::CURRENT, self::CURRENT . self::PHPUNIT_XML, self::STALE . '/qaConfig/invalid.json'));
    }

    #[Test]
    public function aNonListScanFilesIsReported(): void
    {
        $this->expectOutputRegex('#"scan-files" is not a list#');
        self::assertSame(1, $this->check()->run(self::CURRENT, self::CURRENT . self::PHPUNIT_XML, self::STALE . '/qaConfig/not-a-list.json'));
    }

    #[Test]
    public function mainJudgesThisRepositoryAgainstTheInstalledToolchainAndItPasses(): void
    {
        $root = __DIR__ . '/../../..';

        $this->expectOutputRegex('#Version pins agree with the toolchain in use \(PHPUnit ' . preg_quote(Version::id(), '#') . ', PHP \d+\.\d+\)#');
        self::assertSame(0, VersionPinsCheck::main($root, $root . self::PHPUNIT_XML, $root . self::CRC_JSON));
    }

    private function check(): VersionPinsCheck
    {
        return new VersionPinsCheck('13.3.2', '8.5');
    }
}
