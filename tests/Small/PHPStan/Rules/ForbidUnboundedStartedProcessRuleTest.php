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
 * The rule reads the syntax of a class alone, so it is pinned by analysing fixtures that seed every
 * spelling it reports and every shape it leaves alone.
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

    /** The shapes that sit close to a finding. */
    private const string NEAR_MISSES = __DIR__ . '/../../../assets/PHPStan/UnboundedStartedProcess/NearMisses.php';

    /** The ways a construction does, or does not, reach a start(). */
    private const string REACHING_STARTS = __DIR__ . '/../../../assets/PHPStan/UnboundedStartedProcess/ReachingStarts.php';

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

    #[Test]
    public function onlyTheHandleThatIsStartedAndNotShownToBeBoundedIsReported(): void
    {
        $this->analyse(
            [self::NEAR_MISSES],
            [
                [$this->message('callsSomethingElseBeforeStarting'), 87],
                [$this->message('chainsTwoStarts'), 94],
                [$this->message('chainsTwoStarts'), 95],
                [$this->message('chainsThenStartsAVariable'), 100],
                [$this->message('givesTheConstructorAShellLine'), 107],
                [$this->message('givesAShellLineFromAVariable'), 113],
                [$this->message('givesNoCommand'), 119],
                [$this->message('givesAnEmptyCommand'), 125],
                [$this->message('shellKillAfterBeforeNoLimit'), 137],
                [$this->message('shellLineThatGoesOnAfterTheBound'), 155],
                [$this->message('shellLineWithASecondCommand'), 161],
                [$this->message('shellLinePipedOn'), 167],
                [$this->message('shellLineWithASecondLine'), 173],
                [$this->message('shellDurationFromTheEnvironment'), 193],
                [$this->message('shellDurationEndingInAVariable'), 199],
                [$this->message('shellDurationStartingWithAVariable'), 205],
                [$this->message('shellDurationThatIsQuotedZero'), 211],
                [$this->message('shellTimeoutAlone'), 217],
                [$this->message('shellCommandSubstitution'), 223],
                [$this->message('shellBackticks'), 229],
                [$this->message('shellProcessSubstitutionIn'), 235],
                [$this->message('shellProcessSubstitutionOut'), 241],
                [$this->message('shellArithmeticIsReadAsASubstitution'), 247],
                [$this->message('shellAmpersandBeforeARedirect'), 253],
            ],
        );
    }

    #[Test]
    public function aConstructionIsReportedOnceWhereverItReachesAStart(): void
    {
        $this->analyse(
            [self::REACHING_STARTS],
            [
                [$this->message('chainedOnTheConstruction'), 21],
                [$this->message('chainedOnAVariable'), 26],
                [$this->message('chainedOnAProperty'), 32],
                [$this->message('assignedFromAChain'), 38],
                [$this->message('reassignedToItsOwnChain'), 44],
                [$this->message('coalescedOntoAProperty'), 52],
                [$this->message('coalescedOntoAVariable'), 58],
                [$this->message('coalescedKeepsTheEarlierOne'), 64],
                [$this->message('coalescedAndStartedAtOnce'), 71],
                [$this->message('assignedAndStartedAtOnce'), 76],
                [$this->message('assignedTwiceAtOnce'), 81],
                [$this->message('startInAnyCase'), 87],
                [$this->message('startInAnyCase'), 89],
                [$this->message('capturedByAClosure'), 153],
                [$this->message('replacedInOneBranchOnly'), 162],
                [$this->message('builtInEitherBranch'), 172],
                [$this->message('replacedInTheOtherBranch'), 181],
                [$this->message('replacedInATernary'), 191],
                [$this->message('rebuiltLaterInTheSameLoop'), 214],
                [$this->message('integerZeroDuration'), 252],
                [$this->message('floatZeroDuration'), 258],
                [$this->message('fractionOnlyZero'), 270],
                [$this->message('trailingPointZero'), 276],
                [$this->message('abbreviatedKillAfter'), 288],
                [$this->message('abbreviatedSignal'), 294],
                [$this->message('bundledKillAfter'), 300],
                [$this->message('endOfOptions'), 306],
                [$this->message('replacedInOneIfAndStartedInAnother'), 318],
                [$this->message('aLongOptionThatTakesNoValue'), 336],
                [$this->message('serve'), 374],
                [$this->message('homebrewNameWithNoLimit'), 382],
                [$this->message('replacedInBothBranches'), 388],
                [$this->message('sameNameInAnEarlierClosure'), 401],
                [$this->message('reassignedInABranchThatReturns'), 411],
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
