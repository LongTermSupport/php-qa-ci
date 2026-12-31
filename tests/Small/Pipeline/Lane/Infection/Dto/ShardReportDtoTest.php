<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Lane\Infection\Dto;

use JsonException;
use LTS\PHPQA\Pipeline\Lane\Infection\Dto\ShardReportDto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ShardReportDto::class)]
#[Small]
final class ShardReportDtoTest extends TestCase
{
    #[Test]
    public function aReportReadsBackAsItWasWritten(): void
    {
        $report = new ShardReportDto(2, 3, 'digest', 30, 10, 9, 8, 7, 9, 1, 82, 83, true);

        self::assertEquals($report, ShardReportDto::fromJson($report->toJson()));
    }

    #[Test]
    public function aReportMissingACountIsRefused(): void
    {
        $this->expectException(JsonException::class);

        ShardReportDto::fromJson('{"index": 1, "count": 1}');
    }
}
