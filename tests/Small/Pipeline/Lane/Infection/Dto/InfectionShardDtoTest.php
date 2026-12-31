<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Lane\Infection\Dto;

use InvalidArgumentException;
use LTS\PHPQA\Pipeline\Lane\Infection\Dto\InfectionShardDto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(InfectionShardDto::class)]
#[Small]
final class InfectionShardDtoTest extends TestCase
{
    #[Test]
    public function aShardIsReadAsItsNumberAndTheNumberOfShards(): void
    {
        $shard = InfectionShardDto::fromString('2/4');

        self::assertSame(2, $shard->index);
        self::assertSame(4, $shard->count);
        self::assertSame('2/4', $shard->label());
        self::assertSame('shard-2-of-4.json', $shard->reportName());
    }

    /** A misread value would leave mutants no job judges, so none is guessed at. */
    #[Test]
    #[DataProvider('notShards')]
    public function anythingElseIsRefused(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('infectionShard');

        InfectionShardDto::fromString($value);
    }

    /** @return iterable<string, array{string}> */
    public static function notShards(): iterable
    {
        yield 'zero' => ['0/4'];
        yield 'past the count' => ['5/4'];
        yield 'no count' => ['2'];
        yield 'no shards' => ['1/0'];
        yield 'words' => ['one/two'];
        yield 'trailing text' => ['1/4x'];
    }
}
