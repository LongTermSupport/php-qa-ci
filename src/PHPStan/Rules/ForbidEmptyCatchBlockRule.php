<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\Nop;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Bans catch blocks with empty bodies.
 *
 * Empty catch blocks silently swallow exceptions, hiding errors.
 * At minimum, log the exception or rethrow it.
 * Comments alone are not sufficient.
 *
 * See: docs/phpstan-rules/forbid-empty-catch-block.md for fix documentation.
 *
 * @implements Rule<Catch_>
 */
final readonly class ForbidEmptyCatchBlockRule implements Rule
{
    public const string IDENTIFIER = RuleIdentifierInterface::PREFIX . '.emptyCatchBlock';

    public function getNodeType(): string
    {
        return Catch_::class;
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        // A comment with no statement parses as a Nop, which handles nothing.
        foreach ($node->stmts as $stmt) {
            if (!$stmt instanceof Nop) {
                return [];
            }
        }

        return [
            RuleErrorBuilder::message(
                'Empty catch block detected — exceptions must be handled (log, rethrow, or return). '
                . 'A comment alone is not sufficient handling.',
            )->identifier(self::IDENTIFIER)->build(),
        ];
    }
}
