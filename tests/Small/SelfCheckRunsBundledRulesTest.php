<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small;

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

    public function testTheSelfCheckIncludesEveryBundledRuleSet(): void
    {
        $config = \Safe\file_get_contents(self::SELF_CHECK_CONFIG);

        // Every rule set a consumer can receive, taken from the files shipped, so
        // that a new one cannot be left out of the self-check unnoticed.
        $ruleSets = array_map(basename(...), \Safe\glob(__DIR__ . '/../../rules-*.neon'));
        self::assertNotSame([], $ruleSets);

        $missing = [];
        foreach ($ruleSets as $ruleSet) {
            if (!str_contains($config, '../' . $ruleSet)) {
                $missing[] = $ruleSet;
            }
        }

        self::assertSame(
            [],
            $missing,
            'qaConfig/phpstan.neon must include every bundled rule set, otherwise php-qa-ci is the one '
            . 'project in which its own rules never run. Add each missing file under includes:.',
        );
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
}
