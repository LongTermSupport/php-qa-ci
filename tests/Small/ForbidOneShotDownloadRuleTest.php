<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small;

use LTS\PHPQA\Tests\Support\ForbidOneShotDownloadRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\Attributes\Test;

/**
 * @internal
 *
 * @extends RuleTestCase<ForbidOneShotDownloadRule>
 */
#[CoversNothing]
#[Medium]
final class ForbidOneShotDownloadRuleTest extends RuleTestCase
{
    #[Test]
    public function aRequestOutsideTheRetryingFetchIsReported(): void
    {
        $this->analyse(
            [__DIR__ . '/../assets/PHPStan/OneShotDownload/Fixture.php'],
            [
                [ForbidOneShotDownloadRule::MESSAGE, 12],
                [ForbidOneShotDownloadRule::MESSAGE, 17],
            ],
        );
    }

    protected function getRule(): Rule
    {
        return new ForbidOneShotDownloadRule();
    }
}
