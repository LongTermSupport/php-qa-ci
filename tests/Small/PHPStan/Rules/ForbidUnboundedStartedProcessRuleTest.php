<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\ForbidUnboundedStartedProcessRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;

/**
 * The rule reads the syntax of a class alone, so it is pinned by analysing one fixture that seeds
 * every spelling it reports and every shape it leaves alone.
 *
 * @internal
 *
 * @extends RuleTestCase<ForbidUnboundedStartedProcessRule>
 */
#[CoversClass(ForbidUnboundedStartedProcessRule::class)]
#[Small]
final class ForbidUnboundedStartedProcessRuleTest extends RuleTestCase
{
    /** Every case, bounded and unbounded, started in the background. */
    private const string FIXTURE = __DIR__ . '/../../../assets/PHPStan/UnboundedStartedProcess/StartedProcesses.php';

    #[Test]
    public function aStartedProcessWithNoTimeoutLeaderIsReportedAndNothingElseIs(): void
    {
        $this->analyse(
            [self::FIXTURE],
            [
                [$this->message('unboundedServer'), 21],
                [$this->message('unboundedFromAVariable'), 29],
                [$this->message('timeoutOfZeroIsNoBound'), 60],
                [$this->message('shellLineWithNoBound'), 66],
                [$this->message('buildsAnUnboundedServerForAnotherMethod'), 78],
                [$this->message('aShellWrapperIsNotShownToBeBounded'), 111],
                [$this->message('noBoundGivenByNameIsReported'), 123],
                [$this->message('aChainedStartIsReported'), 129],
                [$this->message('startsInATrait'), 137],
                [$this->message('aSignalNameIsNotTheDuration'), 159],
            ],
        );
    }

    protected function getRule(): Rule
    {
        return new ForbidUnboundedStartedProcessRule();
    }

    /** The message a finding carries, for the method that builds the process. */
    private function message(string $method): string
    {
        return \sprintf(ForbidUnboundedStartedProcessRule::MESSAGE, $method);
    }
}
