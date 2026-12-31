<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Large;

use LTS\PHPQA\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * A project's custom rule sits outside the analysed paths, where the scaffold puts it. PHPStan
 * 2.2.3 exited 1 under "[OK] No errors" after any edit to such a rule, until the result cache was
 * cleared (#453); this holds the shipped phar to passing, so an update that brings that back is a
 * red update rather than a consumer's first rule edit.
 *
 * @internal
 */
#[CoversNothing]
#[Large]
final class PhpstanCustomRuleResultCacheTest extends TestCase
{
    private const string RULE = 'qaConfig/PHPStan/Rules/FooRule.php';

    private TempDir $project;

    protected function setUp(): void
    {
        $this->project = TempDir::create('phpqa-custom-rule-cache');
        $this->project->write('src/A.php', "<?php\n\ndeclare(strict_types=1);\n\nfinal class A\n{\n}\n");
        $this->project->write(self::RULE, <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace QaConfig\PHPStan\Rules;

            use PhpParser\Node;
            use PHPStan\Analyser\Scope;
            use PHPStan\Rules\Rule;

            /** @implements Rule<Node\Stmt\Echo_> */
            final class FooRule implements Rule
            {
                public function getNodeType(): string
                {
                    return Node\Stmt\Echo_::class;
                }

                public function processNode(Node $node, Scope $scope): array
                {
                    return [];
                }
            }

            PHP);
        $this->project->write('autoload.php', "<?php\n\nspl_autoload_register(static function (string \$class): void {\n    if ('QaConfig\\\\PHPStan\\\\Rules\\\\FooRule' === \$class) {\n        require __DIR__ . '/" . self::RULE . "';\n    }\n});\n");
        $this->project->write('phpstan.neon', "parameters:\n    level: 5\n    tmpDir: cache\n    paths:\n        - src\nrules:\n    - QaConfig\\PHPStan\\Rules\\FooRule\n");
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    #[Test]
    public function editingACustomRuleOutsideTheAnalysedPathsStillPasses(): void
    {
        $this->assertPasses('the run that warms the result cache');

        $rule = $this->project->path . '/' . self::RULE;
        \Safe\file_put_contents($rule, \Safe\file_get_contents($rule) . "// edited\n");

        $this->assertPasses('the run after the edit');
        $this->assertPasses('the run after that, where 2.2.3 kept failing');
    }

    private function assertPasses(string $which): void
    {
        $process = new Process(
            [\PHP_BINARY, '-d', 'display_errors=stderr', \dirname(__DIR__, 2) . '/vendor-phar/phpstan.phar', 'analyse', '-c', 'phpstan.neon', '--autoload-file', 'autoload.php', '--no-progress'],
            $this->project->path,
            ['XDEBUG_MODE' => 'off'],
            timeout: 240.0,
        );
        $process->run();

        self::assertSame(0, $process->getExitCode(), $which . ":\n" . $process->getOutput() . $process->getErrorOutput());
    }
}
