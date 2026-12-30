<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small;

use LTS\PHPQA\PHPStan\ProjectRecord\Dto\NeonRecordFileDto;
use LTS\PHPQA\PHPStan\ProjectRecord\NeonIncludeChain;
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
 * explicitly. What the Symfony set and tier add is for Symfony applications, which
 * this package is not, so those are not run here.
 *
 * This guard reads the configuration rather than running PHPStan so it stays a
 * small test; the pipeline's own phpstan lane proves the rules fire.
 *
 * @internal
 */
#[\PHPUnit\Framework\Attributes\CoversNothing]
#[\PHPUnit\Framework\Attributes\Small]
final class SelfCheckRunsBundledRulesTest extends TestCase
{
    /** The configuration php-qa-ci analyses its own source with. */
    private const string SELF_CHECK_CONFIG = __DIR__ . '/../../qaConfig/phpstan.neon';

    /** The one rule set for a kind of application this package is not. */
    private const string SYMFONY_SET = 'rules-optional-symfony.neon';

    public function testTheSelfCheckRegistersEveryFrameworkNeutralRule(): void
    {
        $root  = \Safe\realpath(__DIR__ . '/../..');
        $chain = new NeonIncludeChain()->resolve(self::SELF_CHECK_CONFIG, $root);
        self::assertSame([], $chain->problems);

        // Every rule set shipped but the Symfony one, so that a new set cannot be
        // left out of the self-check unnoticed.
        $ruleSets = array_values(array_filter(\Safe\glob($root . '/rules-*.neon'), is_string(...)));
        self::assertContains($root . '/' . self::SYMFONY_SET, $ruleSets);

        $shipped = [];
        foreach (array_diff($ruleSets, [$root . '/' . self::SYMFONY_SET]) as $ruleSet) {
            // What a set includes is part of it, wherever the included file lives.
            foreach (new NeonIncludeChain()->resolve($ruleSet, $root)->files as $file) {
                $shipped = [...$shipped, ...$this->registeredRules($file->neon)];
            }
        }

        self::assertNotSame([], $shipped);

        $active = array_merge(...array_map(
            fn (NeonRecordFileDto $file): array => $this->registeredRules($file->neon),
            $chain->files,
        ));

        self::assertSame([], array_values(array_diff($shipped, $active)), 'Rules this package ships and does not run.');
        self::assertSame(
            [],
            array_values(array_intersect(
                $this->registeredRules(\Safe\file_get_contents($root . '/' . self::SYMFONY_SET)),
                $active,
            )),
            'Rules for Symfony applications, which this package is not.',
        );
    }

    public function testTheSelfCheckAppliesEveryFrameworkNeutralArchitectureTier(): void
    {
        // Read without its comments, so that a tier commented out counts as missing.
        $config = php_strip_whitespace(__DIR__ . '/../../qaConfig/phparkitect.php');

        $tiers = \Safe\glob(__DIR__ . '/../../configDefaults/generic/phparkitect-rules-*.php');
        self::assertNotSame([], $tiers);

        $applied = [];
        $neutral = [];
        foreach ($tiers as $tier) {
            self::assertIsString($tier);
            // phparkitect-rules-optional-symfony.php -> ..._RULES_OPTIONAL_SYMFONY
            $name     = strtoupper(str_replace('-', '_', substr(basename($tier, '.php'), \strlen('phparkitect-'))));
            $variable = 'PHPQACI_ARKITECT_' . $name;
            if (!str_ends_with($name, '_SYMFONY')) {
                $neutral[] = $variable;
            }

            if (str_contains($config, \sprintf("...require \$read('%s')", $variable))) {
                $applied[] = $variable;
            }
        }

        self::assertSame($neutral, $applied, 'qaConfig/phparkitect.php must apply each tier but the Symfony one.');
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
