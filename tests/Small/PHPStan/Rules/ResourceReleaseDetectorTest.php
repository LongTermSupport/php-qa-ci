<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\ResourceReleaseDetector;
use LTS\PHPQA\PHPStan\Rules\TestCodeDetector;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The pure decisions of RequireTeardownForCreatedResourceRule: which code is judged, and
 * whether one creation is released on every exit. Each creation is judged by its own
 * line: an exit (a releasing finally's last line, or a registrar call) counts only at or
 * after it, and a class teardown hook counts only for a creation in a setup hook.
 *
 * @internal
 */
#[CoversClass(ResourceReleaseDetector::class)]
#[UsesClass(TestCodeDetector::class)]
#[Small]
final class ResourceReleaseDetectorTest extends TestCase
{
    private const string TEST_METHOD = 'testUsesADatabase';

    private const string PROJECT = '/project';

    private const string SET_UP = 'setUp';

    private ResourceReleaseDetector $detector;

    protected function setUp(): void
    {
        $this->detector = new ResourceReleaseDetector(new TestCodeDetector(self::PROJECT));
    }

    public function testACreationWithNoExitIsNotReleased(): void
    {
        self::assertFalse($this->detector->isReleased(10, self::TEST_METHOD, false));
    }

    public function testAnExitOnTheCreationLineReleasesIt(): void
    {
        self::assertTrue($this->detector->isReleased(10, self::TEST_METHOD, false, 10));
    }

    public function testAnExitAfterTheCreationReleasesIt(): void
    {
        self::assertTrue($this->detector->isReleased(10, self::TEST_METHOD, false, 4, 14));
    }

    public function testAnExitBeforeTheCreationDoesNotReleaseIt(): void
    {
        self::assertFalse($this->detector->isReleased(10, self::TEST_METHOD, false, 4, 9));
    }

    public function testATeardownHookReleasesACreationInSetUp(): void
    {
        self::assertTrue($this->detector->isReleased(10, self::SET_UP, true));
    }

    public function testATeardownHookReleasesACreationInSetUpBeforeClass(): void
    {
        self::assertTrue($this->detector->isReleased(10, 'SETUPBEFORECLASS', true));
    }

    public function testATeardownHookDoesNotReleaseACreationInATestMethod(): void
    {
        self::assertFalse($this->detector->isReleased(10, self::TEST_METHOD, true));
    }

    public function testACreationInSetUpWithNoReleasingTeardownHookIsNotReleased(): void
    {
        self::assertFalse($this->detector->isReleased(10, self::SET_UP, false));
    }

    public function testTheSetupHooksAreConfigurable(): void
    {
        $detector = new ResourceReleaseDetector(new TestCodeDetector(self::PROJECT), ['prepareFixture']);

        self::assertTrue($detector->isReleased(10, 'prepareFixture', true));
        self::assertFalse($detector->isReleased(10, self::SET_UP, true));
    }

    public function testAFileUnderTheProjectsTestsIsJudged(): void
    {
        self::assertTrue($this->detector->isJudged('/project/tests/DatabaseTest.php', 'Acme\App\DatabaseTest'));
    }

    public function testAClassInATestsNamespaceIsJudgedWhereverItsFileIs(): void
    {
        self::assertTrue($this->detector->isJudged('/project/packages/foo/tests/DatabaseTest.php', 'Vendor\Pkg\Tests\DatabaseTest'));
    }

    public function testProductionCodeIsNotJudged(): void
    {
        self::assertFalse($this->detector->isJudged('/project/src/Provisioner.php', 'Acme\App\Provisioner'));
    }

    public function testTheTestNamespaceMarkersAreConfigurable(): void
    {
        $detector = new ResourceReleaseDetector(new TestCodeDetector(self::PROJECT), testNamespaceMarkers: ['Spec']);

        self::assertTrue($detector->isJudged('/project/spec/DatabaseSpec.php', 'Acme\App\Spec\DatabaseSpec'));
        self::assertFalse($detector->isJudged('/project/packages/foo/tests/DatabaseTest.php', 'Vendor\Pkg\Tests\DatabaseTest'));
    }

    public function testTheProjectsTestsDirectoryIsJudgedWhateverTheMarkers(): void
    {
        $detector = new ResourceReleaseDetector(new TestCodeDetector(self::PROJECT), testNamespaceMarkers: ['Spec']);

        self::assertTrue($detector->isJudged('/project/tests/DatabaseTest.php', 'Acme\App\DatabaseCheck'));
    }
}
