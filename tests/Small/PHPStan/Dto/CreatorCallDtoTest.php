<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Dto;

use LTS\PHPQA\PHPStan\Dto\CreatorCallDto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(CreatorCallDto::class)]
#[Small]
final class CreatorCallDtoTest extends TestCase
{
    public function testItNamesTheCalledMethodTheWayAMessageQuotesIt(): void
    {
        $call = new CreatorCallDto('Acme\App\Database', 'create', 10, 12);

        self::assertSame('Acme\App\Database::create()', $call->describe());
        self::assertSame(10, $call->startLine);
        self::assertSame(12, $call->endLine);
    }

    public function testItSpansTheLinesOfTheCall(): void
    {
        $call = new CreatorCallDto('Acme\App\Database', 'create', 10, 12);

        self::assertTrue($call->spans(10));
        self::assertTrue($call->spans(12));
        self::assertFalse($call->spans(9));
        self::assertFalse($call->spans(13));
    }

    public function testAConstructorIsQuotedAsANewExpression(): void
    {
        self::assertSame('new Acme\App\Process()', new CreatorCallDto('Acme\App\Process', '__construct', 3, 3)->describe());
    }
}
