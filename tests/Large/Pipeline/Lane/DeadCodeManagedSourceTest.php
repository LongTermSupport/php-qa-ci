<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Large\Pipeline\Lane;

use LTS\PHPQA\ManagedSource\ManagedSourceGenerator;
use LTS\PHPQA\Pipeline\Lane\DeadCodeTool;
use LTS\PHPQA\Pipeline\Tool\ToolOutcomeEnum;
use LTS\PHPQA\Tests\Support\RealLaneContext;
use LTS\PHPQA\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * #540: the real detector over a project holding only the generated managed source. The
 * generated attribute is used by reflection, so the project must not be told it is dead,
 * and the file must still be analysed.
 *
 * @internal
 */
#[CoversNothing]
#[Large]
final class DeadCodeManagedSourceTest extends TestCase
{
    /** The generated attribute, inside the project. */
    private const string GENERATED = 'src/PhpQaCi/FactorySealedBy.php';

    private TempDir $project;

    protected function setUp(): void
    {
        $this->project = TempDir::create('phpqa-deadcode-managed');
        $this->project->write('composer.json', '{"name": "probe/probe", "type": "project", "autoload": {"psr-4": {"Acme\\\App\\\": "src/"}}}');
        $this->project->write('tests/.gitkeep', '');
        new ManagedSourceGenerator()->generate($this->project->path);
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    #[Test]
    public function theGeneratedAttributeIsNotReportedAsDead(): void
    {
        $output = new BufferedOutput();
        $result = new DeadCodeTool()->run(RealLaneContext::over($this->project->path, true, $output, deadCode: true));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome, $output->fetch());
    }

    #[Test]
    public function anUnusedMemberInTheGeneratedFileIsStillReported(): void
    {
        $marker = "final readonly class FactorySealedBy\n{\n";
        $source = $this->project->read(self::GENERATED);
        self::assertStringContainsString($marker, $source);
        $this->project->write(self::GENERATED, str_replace($marker, $marker . "    public function neverCalled(): void\n    {\n    }\n\n", $source));

        $output = new BufferedOutput();
        $result = new DeadCodeTool()->run(RealLaneContext::over($this->project->path, true, $output, deadCode: true));
        $shown  = $output->fetch();

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome, $shown);
        self::assertStringContainsString('neverCalled', $shown);
    }
}
