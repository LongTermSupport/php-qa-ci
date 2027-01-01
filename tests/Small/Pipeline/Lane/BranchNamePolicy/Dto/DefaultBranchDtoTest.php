<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Lane\BranchNamePolicy\Dto;

use LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\Dto\DefaultBranchDto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** @internal */
#[CoversClass(DefaultBranchDto::class)]
#[Small]
final class DefaultBranchDtoTest extends TestCase
{
    #[Test]
    public function itCarriesTheBranchAndWhatAnswered(): void
    {
        $answer = new DefaultBranchDto('main', 'origin');

        self::assertSame('main', $answer->name);
        self::assertSame('origin', $answer->answeredBy);
    }
}
