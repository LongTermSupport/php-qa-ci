<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Support;

use PhpParser\Node;
use PhpParser\Node\Stmt\Static_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * This repository's own rule: no `static` variable. One holds its value for as
 * long as the process lives, so a second run in it answers from the first.
 *
 * @internal
 *
 * @implements Rule<Static_>
 */
final readonly class ForbidFunctionStaticRule implements Rule
{
    public const string IDENTIFIER = 'phpqaciRepo.functionStatic';

    public const string MESSAGE = 'A static variable outlives the run that filled it. Hold the state in a local '
        . 'and pass it on. See CLAUDE/function-static.md';

    public function getNodeType(): string
    {
        return Static_::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        return [RuleErrorBuilder::message(self::MESSAGE)->identifier(self::IDENTIFIER)->build()];
    }
}
