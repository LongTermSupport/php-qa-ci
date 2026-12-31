<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Lane\ComposerChecks\Dto;

use LTS\PHPQA\Pipeline\Lane\ComposerChecks\Dto\AuditIgnoreReportDto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(AuditIgnoreReportDto::class)]
#[Small]
final class AuditIgnoreReportDtoTest extends TestCase
{
    #[Test]
    public function itHoldsWhatFailsAndWhatIsOnlySaid(): void
    {
        $report = new AuditIgnoreReportDto(['expired'], ['expiring']);

        self::assertSame(['expired'], $report->problems);
        self::assertSame(['expiring'], $report->warnings);
    }
}
