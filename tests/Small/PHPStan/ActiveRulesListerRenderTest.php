<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan;

use LTS\PHPQA\PHPStan\ActiveRulesLister;
use LTS\PHPQA\PHPStan\Dto\ActiveDefencesListingDto;
use LTS\PHPQA\PHPStan\Dto\ActiveRuleEntryDto;
use LTS\PHPQA\PHPStan\Dto\PipelineLaneDto;
use LTS\PHPQA\PHPStan\Dto\ProjectRecordEntryDto;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Exact-output coverage for ActiveRulesLister::renderText()/renderJson(),
 * driving them directly with hand-built DTOs (bypassing the filesystem/
 * registry entirely) so every branch — every null-coalesce, every
 * null-check-gated concatenation, every array_map key — can be pinned with
 * full string/array equality rather than the "contains"/"not empty" style
 * assertions ActiveRulesListerTest uses for its end-to-end fixture.
 *
 * @internal
 */
#[\PHPUnit\Framework\Attributes\CoversClass(ActiveRulesLister::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(ActiveDefencesListingDto::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(ActiveRuleEntryDto::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(PipelineLaneDto::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(ProjectRecordEntryDto::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\PHPStan\RuleDocResolver::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Arkitect\Dto\ActiveArkitectRulesDto::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Arkitect\Dto\ActiveArkitectRuleDto::class)]
#[\PHPUnit\Framework\Attributes\Small]
final class ActiveRulesListerRenderTest extends TestCase
{
    private const string QA_CI_ROOT = __DIR__ . '/../../..';

    private const string CONFIG_PATH = '/fixture/qaConfig/phpstan.neon';

    private const string DOC_PATH = '/docs/example.md';

    private const string PACKAGE = 'vendor/rules';

    public function testRenderTextProducesTheExactExpectedString(): void
    {
        $lister  = new ActiveRulesLister(self::QA_CI_ROOT, new NullOutput());
        $listing = $this->listing();

        $expected = <<<'TEXT'
            Active defences (from /fixture/qaConfig/phpstan.neon)

            PHPStan rules:
              - My\Rule\WithEverything
                  identifier: phpqaci.example
                  summary:    An example summary.
                  doc:        /docs/example.md
              - My\Rule\Bare
                  identifier: not declared
                  summary:    no summary (no identifier constant found)
                  doc:        no documentation page
              - Vendor\Rule\Delivered
                  from:       vendor/rules (phpstan/extension-installer)
                  identifier: not declared
                  summary:    no summary (no identifier constant found)
                  doc:        documented by vendor/rules; its findings carry PHPStan identifiers, which bin/rule-doc routes

            PHPArkitect rules:
              (none)

            Pipeline lanes (every lane bin/qa registers, minus phpstan — covered above):
              - laneWithPhaseAndOptIn [staticAnalysis]: Lane summary one.
                  identifier: phpqaci.laneWithPhaseAndOptIn
                  doc:        /docs/example.md
                  opt-in:     gated on useLaneOne
              - laneWithNothing [no phase recorded]: Lane summary two.

            Project record (ignoreErrors):
              - identifier: class.notFound path: some/path.php count: 3
                  justification: Justification one.
              - message: a message raw: raw text
                  justification: (none recorded)

            TEXT;

        self::assertSame($expected, $lister->renderText($listing));
    }

    public function testAnUnindexedIdentifierSaysWhereItsSummaryWouldComeFrom(): void
    {
        $text = new ActiveRulesLister(self::QA_CI_ROOT, new NullOutput())->renderText(new ActiveDefencesListingDto(
            self::CONFIG_PATH,
            [
                new ActiveRuleEntryDto('My\Rule\Unindexed', 'acme.unindexed', null, null),
                new ActiveRuleEntryDto('Vendor\Rule\Named', 'vendor.named', null, null, self::PACKAGE),
            ],
            [],
            [],
        ));

        self::assertStringContainsString('summary:    no summary (the identifier is in no index; a project lists its own in qaConfig/rule-docs.json)', $text);
        self::assertStringContainsString('summary:    no summary (vendor/rules documents its own identifiers)', $text);
    }

    public function testRenderTextEmptyListingsShowNoneMarkers(): void
    {
        $lister  = new ActiveRulesLister(self::QA_CI_ROOT, new NullOutput());
        $listing = new ActiveDefencesListingDto(self::CONFIG_PATH, [], [], []);

        $expected = <<<'TEXT'
            Active defences (from /fixture/qaConfig/phpstan.neon)

            PHPStan rules:
              (none)

            PHPArkitect rules:
              (none)

            Pipeline lanes (every lane bin/qa registers, minus phpstan — covered above):

            Project record (ignoreErrors):
              (none)

            TEXT;

        self::assertSame($expected, $lister->renderText($listing));
    }

    public function testRenderJsonProducesTheExactExpectedStructureAndPreservesSlashesUnescaped(): void
    {
        $lister  = new ActiveRulesLister(self::QA_CI_ROOT, new NullOutput());
        $listing = $this->listing();

        $json = $lister->renderJson($listing);

        // The BitwiseOr JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES flag combination:
        // if JSON_UNESCAPED_SLASHES were dropped, docPath's "/" would be escaped
        // to "\/" in the raw JSON text.
        self::assertStringNotContainsString('\/', $json);
        self::assertStringContainsString(self::DOC_PATH, $json);

        $decoded = \Safe\json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(
            [
                'configPath'    => self::CONFIG_PATH,
                'rules'         => [
                    [
                        'ruleClass'  => 'My\Rule\WithEverything',
                        'identifier' => 'phpqaci.example',
                        'summary'    => 'An example summary.',
                        'docPath'    => self::DOC_PATH,
                        'package'    => null,
                    ],
                    [
                        'ruleClass'  => 'My\Rule\Bare',
                        'identifier' => null,
                        'summary'    => null,
                        'docPath'    => null,
                        'package'    => null,
                    ],
                    [
                        'ruleClass'  => 'Vendor\Rule\Delivered',
                        'identifier' => null,
                        'summary'    => null,
                        'docPath'    => null,
                        'package'    => self::PACKAGE,
                    ],
                ],
                'arkitect'      => [
                    'configPath' => null,
                    'note'       => null,
                    'rules'      => [],
                ],
                'pipelineLanes' => [
                    [
                        'name'          => 'laneWithPhaseAndOptIn',
                        'identifier'    => 'phpqaci.laneWithPhaseAndOptIn',
                        'summary'       => 'Lane summary one.',
                        'phase'         => 'staticAnalysis',
                        'optInVariable' => 'useLaneOne',
                        'docPath'       => self::DOC_PATH,
                    ],
                    [
                        'name'          => 'laneWithNothing',
                        'identifier'    => null,
                        'summary'       => 'Lane summary two.',
                        'phase'         => null,
                        'optInVariable' => null,
                        'docPath'       => null,
                    ],
                ],
                'projectRecord' => [
                    [
                        'identifier'    => 'class.notFound',
                        'message'       => null,
                        'path'          => 'some/path.php',
                        'count'         => 3,
                        'raw'           => null,
                        'justification' => 'Justification one.',
                    ],
                    [
                        'identifier'    => null,
                        'message'       => 'a message',
                        'path'          => null,
                        'count'         => null,
                        'raw'           => 'raw text',
                        'justification' => null,
                    ],
                ],
            ],
            $decoded,
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function arkitectRulesAreRenderedInTextAndJson(): void
    {
        $why     = 'why one [phpqaci.enumSuffix]';
        $config  = '/fixture/phparkitect.php';
        $lister  = new ActiveRulesLister(self::QA_CI_ROOT, new NullOutput());
        $listing = new ActiveDefencesListingDto(self::CONFIG_PATH, [], [], [], new \LTS\PHPQA\Arkitect\Dto\ActiveArkitectRulesDto($config, null, [
            new \LTS\PHPQA\Arkitect\Dto\ActiveArkitectRuleDto('phpqaci.enumSuffix', 'summary one', $why, self::DOC_PATH, ['IsEnum', 'IsFinal'], ['A', 'B']),
            new \LTS\PHPQA\Arkitect\Dto\ActiveArkitectRuleDto(null, 'summary two', null, null, [], []),
        ]));

        self::assertStringContainsString(
            "\nPHPArkitect rules (from /fixture/phparkitect.php):\n"
            . "  - why one [phpqaci.enumSuffix]\n"
            . "      identifier: phpqaci.enumSuffix\n"
            . "      that:       IsEnum and IsFinal\n"
            . "      should:     A and B\n"
            . '      doc:        ' . self::DOC_PATH . "\n"
            . "  - summary two\n"
            . "      identifier: not declared\n"
            . "      that:       \n"
            . "      should:     \n"
            . "      doc:        no documentation page\n"
            . "\nPipeline lanes",
            $lister->renderText($listing),
        );

        $decoded = \Safe\json_decode($lister->renderJson($listing), true);
        self::assertIsArray($decoded);
        self::assertSame(
            [
                'configPath' => $config,
                'note'       => null,
                'rules'      => [
                    [
                        'identifier' => 'phpqaci.enumSuffix',
                        'summary'    => 'summary one',
                        'because'    => $why,
                        'docPath'    => self::DOC_PATH,
                        'that'       => ['IsEnum', 'IsFinal'],
                        'should'     => ['A', 'B'],
                    ],
                    [
                        'identifier' => null,
                        'summary'    => 'summary two',
                        'because'    => null,
                        'docPath'    => null,
                        'that'       => [],
                        'should'     => [],
                    ],
                ],
            ],
            $decoded['arkitect'],
        );
    }

    private function listing(): ActiveDefencesListingDto
    {
        return new ActiveDefencesListingDto(
            self::CONFIG_PATH,
            [
                new ActiveRuleEntryDto('My\Rule\WithEverything', 'phpqaci.example', 'An example summary.', self::DOC_PATH),
                new ActiveRuleEntryDto('My\Rule\Bare', null, null, null),
                new ActiveRuleEntryDto('Vendor\Rule\Delivered', null, null, null, self::PACKAGE),
            ],
            [
                new PipelineLaneDto('laneWithPhaseAndOptIn', 'phpqaci.laneWithPhaseAndOptIn', 'Lane summary one.', 'staticAnalysis', 'useLaneOne', self::DOC_PATH),
                new PipelineLaneDto('laneWithNothing', null, 'Lane summary two.', null, null),
            ],
            [
                new ProjectRecordEntryDto('class.notFound', null, 'some/path.php', 3, null, 'Justification one.'),
                new ProjectRecordEntryDto(null, 'a message', null, null, 'raw text', null),
            ],
        );
    }
}
