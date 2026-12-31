<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Lane\Infection;

use JsonException;
use LTS\PHPQA\Pipeline\Lane\Infection\MutantListing;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(MutantListing::class)]
#[Small]
final class MutantListingTest extends TestCase
{
    #[Test]
    public function everyListedMutantIsReadFromEveryOutcome(): void
    {
        $log = '{"stats": {"totalMutantsCount": 5, "skippedCount": 1}, "escaped": [{"id": "d"}], "killed": [{"id": "b"}, {"id": "a"}], "uncovered": [{"id": "c"}]}';

        self::assertSame(['a', 'b', 'c', 'd'], new MutantListing()->ids($log));
    }

    /** A mutant the log does not list would be given to no shard, so nobody would judge it. */
    #[Test]
    #[DataProvider('incompleteLogs')]
    public function aLogThatDoesNotListEveryMutantIsRefused(string $log): void
    {
        $this->expectException(JsonException::class);

        new MutantListing()->ids($log);
    }

    /** @return iterable<string, array{string}> */
    public static function incompleteLogs(): iterable
    {
        yield 'no stats' => ['{"killed": []}'];
        yield 'fewer listed than counted' => ['{"stats": {"totalMutantsCount": 2, "skippedCount": 0}, "killed": [{"id": "a"}]}'];
        yield 'an entry with no id' => ['{"stats": {"totalMutantsCount": 1, "skippedCount": 0}, "killed": [{}]}'];
        yield 'not an object' => ['[]'];
    }
}
