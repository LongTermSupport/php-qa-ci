<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Changelog;

use LTS\PHPQA\Changelog\DefaultRuleChanges;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** @internal */
#[CoversClass(DefaultRuleChanges::class)]
#[Small]
final class DefaultRuleChangesTest extends TestCase
{
    /** A rules file with one rule and one service that is not a rule. */
    private const string BASE = "rules:\n    - App\\Rules\\OldRule\n\nservices:\n    - App\\Rules\\Finder\n";

    #[Test]
    public function aRuleNewlyListedIsReported(): void
    {
        $head = str_replace("OldRule\n", "OldRule\n    # why\n    - App\\Rules\\NewRule\r\n    - App\\Rules\\OtherRule\n", self::BASE);

        self::assertSame(['App\Rules\NewRule', 'App\Rules\OtherRule'], new DefaultRuleChanges()->added(self::BASE, $head));
    }

    #[Test]
    #[DataProvider('otherForms')]
    public function aRuleListedInAnyFormIsReported(string $entry): void
    {
        self::assertSame(['App\Rules\NewRule'], new DefaultRuleChanges()->added(self::BASE, self::BASE . $entry));
    }

    /** @return iterable<string, array{string}> */
    public static function otherForms(): iterable
    {
        yield 'a tagged service' => ["    -\n        class: App\\Rules\\NewRule\n        tags:\n            - phpstan.rules.rule\n"];

        yield 'a service on one line' => ["    - class: App\\Rules\\NewRule\n"];

        yield 'with a trailing comment' => ["    - App\\Rules\\NewRule # why\n"];
    }

    #[Test]
    #[DataProvider('unchanged')]
    public function noRuleIsNewOtherwise(?string $base, ?string $head): void
    {
        self::assertSame([], new DefaultRuleChanges()->added($base, $head));
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function unchanged(): iterable
    {
        yield 'the same file' => [self::BASE, self::BASE];

        yield 'a rule moved to the service form' => [self::BASE, "services:\n    -\n        class: App\\Rules\\OldRule\n"];

        yield 'a rule removed' => [self::BASE, "rules:\n"];

        yield 'a new service that is not a rule' => [self::BASE, self::BASE . "    - App\\Rules\\Collector\n"];

        yield 'a commented-out rule' => [self::BASE, self::BASE . "    # - App\\Rules\\LaterRule\n"];

        yield 'no file at the base' => [null, self::BASE];

        yield 'no file now' => [self::BASE, null];
    }
}
