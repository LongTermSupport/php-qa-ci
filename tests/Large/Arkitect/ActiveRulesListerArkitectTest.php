<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Large\Arkitect;

use LTS\PHPQA\AgentContext\ActiveDefencesSummary;
use LTS\PHPQA\PHPStan\ActiveRulesLister;
use LTS\PHPQA\PHPStan\Dto\ActiveDefencesListingDto;
use LTS\PHPQA\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Defence for the class "a lane that runs rules is listed, and its rules are
 * not": the listing behind `bin/rules` names each PHPArkitect rule of the
 * project's resolved entry config, against the real phar.
 *
 * @internal
 */
#[CoversNothing]
#[Large]
final class ActiveRulesListerArkitectTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    private const string ENTRY_CONFIG = 'qaConfig/phparkitect.php';

    private const string BUNDLED = 'phpqaci.interfaceSuffix';

    private const string OWN_BECAUSE = 'controllers are found by their suffix';

    private const string PROJECT_CONFIG = <<<'PHP'
        <?php

        declare(strict_types=1);

        use Arkitect\ClassSet;
        use Arkitect\CLI\Config;
        use Arkitect\Expression\ForClasses\HaveNameMatching;
        use Arkitect\Expression\ForClasses\ResideInOneOfTheseNamespaces;
        use Arkitect\Rules\Rule;

        return static function (Config $config): void {
            echo "a config may print\n";
            $config->add(
                ClassSet::fromDir(__DIR__ . '/../nowhere'),
                ...require getenv('PHPQACI_ARKITECT_RULES_DEFAULT'),
                ...[Rule::allClasses()
                    ->that(new ResideInOneOfTheseNamespaces('App\Controller'))
                    ->should(new HaveNameMatching('*Controller'))
                    ->because('controllers are found by their suffix')],
            );
        };

        PHP;

    private TempDir $project;

    protected function setUp(): void
    {
        $this->project = TempDir::create('phpqa-arklist');
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    #[Test]
    public function everyRuleOfTheProjectsEntryConfigIsListedInEveryForm(): void
    {
        $this->project->write(self::ENTRY_CONFIG, self::PROJECT_CONFIG);
        $lister  = new ActiveRulesLister(\Safe\realpath(self::ROOT), new NullOutput());
        $listing = $lister->list($this->project->path);
        $summary = new ActiveDefencesSummary()->render($listing, $this->project->path);

        foreach ([$lister->renderText($listing), $lister->renderJson($listing), $summary] as $form) {
            self::assertStringContainsString(self::BUNDLED, $form);
            self::assertStringContainsString('phpqaci.dtoReadonly', $form);
            self::assertStringContainsString(self::OWN_BECAUSE, $form);
        }

        self::assertStringContainsString('HaveNameMatching("*Controller")', $lister->renderText($listing));
    }

    #[Test]
    public function aDisabledLaneListsNoRuleAndSaysSo(): void
    {
        $this->project->write(self::ENTRY_CONFIG, self::PROJECT_CONFIG);
        $this->project->write('composer.json', '{}');
        $this->project->write(
            'qaConfig/qa.php',
            "<?php\n\nuse LTS\\PHPQA\\Pipeline\\Config\\QaConfigBuilder;\n\n"
            . "return static fn (QaConfigBuilder \$qa): QaConfigBuilder => \$qa->withArkitect(false);\n",
        );

        $text = $this->text($this->listing());

        self::assertStringNotContainsString(self::BUNDLED, $text);
        self::assertStringContainsString('disabled', $text);
    }

    #[Test]
    public function aConfigThatCannotBeLoadedFailsLoudly(): void
    {
        $this->project->write(self::ENTRY_CONFIG, "<?php\n\nthrow new RuntimeException('broken entry config');\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('broken entry config');

        $this->listing();
    }

    private function listing(): ActiveDefencesListingDto
    {
        return new ActiveRulesLister(\Safe\realpath(self::ROOT), new NullOutput())->list($this->project->path);
    }

    private function text(ActiveDefencesListingDto $listing): string
    {
        return new ActiveRulesLister(\Safe\realpath(self::ROOT), new NullOutput())->renderText($listing);
    }
}
