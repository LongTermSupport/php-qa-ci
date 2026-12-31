<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\ForbidUnparsableReadAsEmptyRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\Attributes\Test;

/**
 * @internal
 *
 * @extends RuleTestCase<ForbidUnparsableReadAsEmptyRule>
 */
#[CoversClass(ForbidUnparsableReadAsEmptyRule::class)]
#[Medium]
final class ForbidUnparsableReadAsEmptyRuleTest extends RuleTestCase
{
    private const string FIXTURES = __DIR__ . '/../../../assets/PHPStan/UnparsableReadAsEmpty';

    private const string MESSAGE = 'A document that is not valid JSON is answered here as an empty one, so whoever '
        . 'wrote it is never told. Say what is wrong, throw, or return null. '
        . 'See docs/phpstan-rules/forbid-unparsable-read-as-empty.md';

    #[Test]
    public function anUnparsableDocumentAnsweredAsAnEmptyArrayIsReported(): void
    {
        $this->analyse(
            [self::FIXTURES . '/Reportable.php'],
            [
                [self::MESSAGE, 13],
                [self::MESSAGE, 23],
                [self::MESSAGE, 33],
                [self::MESSAGE, 39],
                [self::MESSAGE, 45],
            ],
        );
    }

    #[Test]
    public function anAnswerThatDiffersFromAnEmptyDocumentIsNotReported(): void
    {
        $this->analyse([self::FIXTURES . '/NotReportable.php'], []);
    }

    protected function getRule(): Rule
    {
        return new ForbidUnparsableReadAsEmptyRule();
    }
}
