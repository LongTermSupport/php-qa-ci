<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\ForbidServerOnlyEnvVarInTestRule;
use LTS\PHPQA\PHPStan\Rules\TestCodeDetector;
use LTS\PHPQA\Tests\Support\TempDir;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * Each case is one method body of a class analysed as a test file or as production code.
 *
 * @internal
 *
 * @extends RuleTestCase<ForbidServerOnlyEnvVarInTestRule>
 */
#[CoversClass(ForbidServerOnlyEnvVarInTestRule::class)]
#[UsesClass(TestCodeDetector::class)]
#[Medium]
final class ForbidServerOnlyEnvVarInTestRuleTest extends RuleTestCase
{
    /** A file of the analysed project's tests. */
    private const string TEST_FILE = 'tests/KernelTest.php';

    /** The class every case sits in; the method body replaces the placeholder, on line 13. */
    private const string SOURCE = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace App;

        use PhpQaCiFixture\ServerOnlyEnvVar\EnvNames;

        final class SomeKernel
        {
            public function boot(string $url, string $key): void
            {
                BODY
            }
        }
        PHP;

    /** The class whose constant a case uses as its key, loaded so PHPStan can read it. */
    private const string NAMES_FIXTURE = __DIR__ . '/../../../assets/PHPStan/ServerOnlyEnvVar/EnvNames.php';

    /** The one statement most cases are a variation of. */
    private const string SERVER_ONLY = '$_SERVER[\'DATABASE_URL\'] = $url;';

    /** A scratch directory holding the analysed project. */
    private TempDir $project;

    protected function setUp(): void
    {
        parent::setUp();
        require_once self::NAMES_FIXTURE;
        $this->project = TempDir::create('phpqaci-server-only-env');
    }

    protected function tearDown(): void
    {
        $this->project->remove();
        parent::tearDown();
    }

    #[Test]
    #[DataProvider('serverOnlyWrites')]
    public function aTestWritingOnlyTheServerArrayIsReported(string $body): void
    {
        $this->analyse(
            [$this->source(self::TEST_FILE, $body)],
            [[\sprintf(ForbidServerOnlyEnvVarInTestRule::MESSAGE, 'DATABASE_URL'), 13]],
        );
    }

    /** @return iterable<string, array{string}> */
    public static function serverOnlyWrites(): iterable
    {
        yield 'a literal key' => [self::SERVER_ONLY];

        yield 'a class constant key' => ['$_SERVER[EnvNames::DATABASE] = $url;'];

        yield 'another name in the env array' => [self::SERVER_ONLY . ' $_ENV[\'APP_ENV\'] = $url;'];

        yield 'putenv, which leaves the env array as it was' => [self::SERVER_ONLY . " putenv('DATABASE_URL=sqlite');"];

        yield 'another name unset from the env array' => [self::SERVER_ONLY . ' unset($_ENV[\'APP_ENV\']);'];

        yield 'inside a closure, reported once' => ['(static function () use ($url): void { ' . self::SERVER_ONLY . ' })();'];

        yield 'after a write that is passed over' => ['$_SERVER[\'HTTP_HOST\'] = $url; ' . self::SERVER_ONLY];
    }

    /** Every name left unsettled is its own finding. */
    #[Test]
    #[DataProvider('twoUnsettledNames')]
    public function eachUnsettledNameIsReported(string $body): void
    {
        $this->analyse(
            [$this->source(self::TEST_FILE, $body)],
            [
                [\sprintf(ForbidServerOnlyEnvVarInTestRule::MESSAGE, 'CACHE_URL'), 13],
                [\sprintf(ForbidServerOnlyEnvVarInTestRule::MESSAGE, 'DATABASE_URL'), 13],
            ],
        );
    }

    /** @return iterable<string, array{string}> */
    public static function twoUnsettledNames(): iterable
    {
        yield 'two writes' => ['$_SERVER[\'CACHE_URL\'] = $url; ' . self::SERVER_ONLY];

        yield 'one write whose key is either name' => ['$_SERVER[$url === \'\' ? \'CACHE_URL\' : \'DATABASE_URL\'] = $url;'];
    }

    #[Test]
    #[DataProvider('harmlessWrites')]
    public function aWriteTheEnvironmentCannotOverrideIsNotReported(string $body): void
    {
        $this->analyse([$this->source(self::TEST_FILE, $body)], []);
    }

    /** @return iterable<string, array{string}> */
    public static function harmlessWrites(): iterable
    {
        yield 'both arrays' => [self::SERVER_ONLY . ' $_ENV[\'DATABASE_URL\'] = $url;'];

        yield 'chained' => ['$_ENV[EnvNames::DATABASE] = $_SERVER[EnvNames::DATABASE] = $url;'];

        yield 'unset from the env array' => ['unset($_ENV[EnvNames::DATABASE]); ' . self::SERVER_ONLY];

        yield 'several names settled by writes and unsets' => [
            '$_ENV[\'CACHE_URL\'] = $url; $_ENV[\'MAIL_URL\'] = $url; unset($_ENV[\'QUEUE_URL\'], $_ENV[\'LOCK_URL\']); unset($_ENV[\'DATABASE_URL\']); '
                . '$_SERVER[\'CACHE_URL\'] = $_SERVER[\'MAIL_URL\'] = $_SERVER[\'QUEUE_URL\'] = $_SERVER[\'LOCK_URL\'] = $url; ' . self::SERVER_ONLY,
        ];

        yield 'one write settling either of two names' => [
            '$_ENV[$url === \'\' ? \'CACHE_URL\' : \'DATABASE_URL\'] = $url; $_SERVER[\'CACHE_URL\'] = $url; ' . self::SERVER_ONLY,
        ];

        yield 'an assignment to a plain variable' => ['$copy = $url;'];

        yield 'a request header' => ['$_SERVER[\'HTTP_HOST\'] = $url;'];

        yield 'a request variable' => ['$_SERVER[\'REQUEST_METHOD\'] = $url;'];

        yield 'not an environment variable name' => ['$_SERVER[\'argv\'] = [$url];'];

        yield 'a key known only at run time' => ['$_SERVER[$key] = $url;'];

        yield 'another array' => ['$server[\'DATABASE_URL\'] = $url;'];
    }

    #[Test]
    public function productionCodeIsNotReported(): void
    {
        $this->analyse([$this->source('src/SomeKernel.php', self::SERVER_ONLY)], []);
    }

    protected function getRule(): Rule
    {
        return new ForbidServerOnlyEnvVarInTestRule(new TestCodeDetector($this->project->path));
    }

    private function source(string $file, string $body): string
    {
        return $this->project->write($file, str_replace('BODY', $body, self::SOURCE));
    }
}
