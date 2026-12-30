<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small;

use LTS\PHPQA\PHPStan\ProjectRecord\Dto\NeonRecordFileDto;
use LTS\PHPQA\PHPStan\ProjectRecord\NeonIncludeChain;
use LTS\PHPQA\PHPStan\Rules\RequireExplicitDIAttributeRule;
use Nette\Neon\Neon;
use PHPUnit\Framework\TestCase;

/**
 * Defence for the class "a toolchain that does not run its own defences on itself":
 * neither by leaving its rule sets out, nor by silencing what they find.
 *
 * The bundled rules reach every consuming project through the PHPStan extension
 * installer, which reads extra.phpstan.includes from each INSTALLED package. It
 * never reads the root package, so when php-qa-ci analyses its own source that
 * mechanism delivers nothing, and the self-check runs none of the rules this
 * package exists to ship. A defect in a rule's own code is then unseen by every
 * rule built to see it, and a clean self-check is believed because nobody expects
 * a clean run to have run nothing. That is how ForbidMockingFinalClassRule's
 * unanchored vendor/ check lived in a rule file undetected.
 *
 * The self-check configuration must therefore include the bundled rule sets
 * explicitly. This guard reads the configuration rather than running PHPStan so
 * it stays a small test; the pipeline's own phpstan lane proves the rules fire.
 *
 * @internal
 */
#[\PHPUnit\Framework\Attributes\CoversNothing]
#[\PHPUnit\Framework\Attributes\Small]
final class SelfCheckRunsBundledRulesTest extends TestCase
{
    private const string SELF_CHECK_CONFIG = __DIR__ . '/../../qaConfig/phpstan.neon';

    /** @var array<class-string, string> each rule the self-check leaves out, by the name its gap gives it */
    private const array DECLARED_GAPS = [
        RequireExplicitDIAttributeRule::class => 'requireExplicitDIAttribute',
    ];

    public function testTheSelfCheckRegistersEveryBundledRule(): void
    {
        $root  = \Safe\realpath(__DIR__ . '/../..');
        $chain = new NeonIncludeChain()->resolve(self::SELF_CHECK_CONFIG, $root);
        self::assertSame([], $chain->problems);

        // Every rule a consumer can receive, taken from the files shipped, so
        // that a new one cannot be left out of the self-check unnoticed.
        $ruleSets = \Safe\glob($root . '/rules-*.neon');
        self::assertNotSame([], $ruleSets);

        $shipped = [];
        foreach ($ruleSets as $ruleSet) {
            self::assertIsString($ruleSet);
            // What a set includes is part of it, wherever the included file lives.
            foreach (new NeonIncludeChain()->resolve($ruleSet, $root)->files as $file) {
                $shipped = [...$shipped, ...$this->registeredRules($file->neon)];
            }
        }

        $active = array_merge(...array_map(
            fn (NeonRecordFileDto $file): array => $this->registeredRules($file->neon),
            $chain->files,
        ));

        self::assertSame(
            array_keys(self::DECLARED_GAPS),
            array_values(array_unique(array_diff($shipped, $active))),
            'qaConfig/phpstan.neon must register every bundled rule, otherwise php-qa-ci is the one project in '
            . 'which that rule never runs. Only a gap declared in composer.json may be missing.',
        );
    }

    /** A rule left out is a claim the package makes about itself, so it is in the declaration. */
    public function testEveryRuleLeftOutIsADeclaredGap(): void
    {
        $manifest = \Safe\file_get_contents(__DIR__ . '/../../composer.json');

        foreach (self::DECLARED_GAPS as $name) {
            self::assertStringContainsString('"toolchain 8.2: open — ' . $name . ' ', $manifest);
        }
    }

    public function testTheSelfCheckAppliesEveryBundledArchitectureTier(): void
    {
        // Read without its comments, so that a tier commented out counts as missing.
        $config = php_strip_whitespace(__DIR__ . '/../../qaConfig/phparkitect.php');

        $tiers = \Safe\glob(__DIR__ . '/../../configDefaults/generic/phparkitect-rules-*.php');
        self::assertNotSame([], $tiers);

        $missing = [];
        foreach ($tiers as $tier) {
            // phparkitect-rules-optional-symfony.php -> ..._RULES_OPTIONAL_SYMFONY
            $name     = strtoupper(str_replace('-', '_', substr(basename($tier, '.php'), \strlen('phparkitect-'))));
            $variable = 'PHPQACI_ARKITECT_' . $name;
            if (!str_contains($config, \sprintf("...require \$read('%s')", $variable))) {
                $missing[] = basename($tier);
            }
        }

        self::assertSame([], $missing, 'qaConfig/phparkitect.php must apply every bundled rule tier.');
    }

    /**
     * The self-check is the project that defends every other project, so a
     * finding in its own code is fixed, never silenced: an ignoreErrors entry
     * here is a Baseline, which this repository does not keep.
     */
    public function testTheSelfCheckSilencesNoFinding(): void
    {
        $config = Neon::decodeFile(self::SELF_CHECK_CONFIG);
        self::assertIsArray($config);
        $parameters = $config['parameters'] ?? [];
        self::assertIsArray($parameters);

        self::assertArrayNotHasKey(
            'ignoreErrors',
            $parameters,
            'qaConfig/phpstan.neon must not ignore any PHPStan error: fix the finding instead.',
        );
    }

    /**
     * The rules a NEON file registers itself, by `rules:` or as a tagged service.
     *
     * @return list<string>
     */
    private function registeredRules(string $neon): array
    {
        $config = Neon::decode($neon);
        self::assertIsArray($config);

        $listed = $config['rules'] ?? [];
        self::assertIsArray($listed);
        $rules = array_values(array_filter($listed, is_string(...)));

        $services = $config['services'] ?? [];
        self::assertIsArray($services);
        foreach ($services as $service) {
            if (!\is_array($service)) {
                continue;
            }

            $tags  = $service['tags']  ?? [];
            $class = $service['class'] ?? null;
            if (\is_array($tags) && \in_array('phpstan.rules.rule', $tags, true) && \is_string($class)) {
                $rules[] = $class;
            }
        }

        return $rules;
    }
}
