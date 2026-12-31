<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Nop;
use PhpParser\Node\Stmt\Return_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Forbids answering a document that is not valid JSON as an empty array.
 *
 * Reported: an `if` that does nothing but `return []` when json_validate()
 * fails, alone or as one side of `||`, and a ternary on json_validate() whose
 * failing branch is `[]`.
 *
 * See: docs/phpstan-rules/forbid-unparsable-read-as-empty.md
 *
 * @implements Rule<Node>
 */
final readonly class ForbidUnparsableReadAsEmptyRule implements Rule
{
    public const string IDENTIFIER = RuleIdentifierInterface::PREFIX . '.unparsableReadAsEmpty';

    private const string MESSAGE = 'A document that is not valid JSON is answered here as an empty one, so whoever '
        . 'wrote it is never told. Say what is wrong, throw, or return null. '
        . 'See docs/phpstan-rules/forbid-unparsable-read-as-empty.md';

    public function getNodeType(): string
    {
        return Node::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $answersEmpty = match (true) {
            $node instanceof If_     => $this->failsOnInvalid($node->cond) && $this->onlyReturnsEmpty($node),
            $node instanceof Ternary => $this->ternaryAnswersEmpty($node),
            default                  => false,
        };

        return $answersEmpty
            ? [RuleErrorBuilder::message(self::MESSAGE)->identifier(self::IDENTIFIER)->build()]
            : [];
    }

    /** Whether the condition holds because json_validate() failed. */
    private function failsOnInvalid(Expr $condition): bool
    {
        if ($condition instanceof BooleanOr) {
            return $this->failsOnInvalid($condition->left) || $this->failsOnInvalid($condition->right);
        }

        return $condition instanceof BooleanNot && $this->isValidation($condition->expr);
    }

    private function isValidation(Expr $expr): bool
    {
        return $expr instanceof FuncCall && $expr->name instanceof Name && 'json_validate' === $expr->name->toLowerString();
    }

    private function onlyReturnsEmpty(If_ $if): bool
    {
        // A comment after the last statement is a Nop, which does nothing.
        $statements = array_values(array_filter($if->stmts, static fn (Stmt $statement): bool => !$statement instanceof Nop));
        $only       = 1 === \count($statements) ? $statements[0] : null;

        return $only instanceof Return_ && $this->isEmptyArray($only->expr);
    }

    private function ternaryAnswersEmpty(Ternary $ternary): bool
    {
        if ($this->isValidation($ternary->cond)) {
            return $this->isEmptyArray($ternary->else);
        }

        return $this->failsOnInvalid($ternary->cond) && $this->isEmptyArray($ternary->if);
    }

    private function isEmptyArray(?Expr $expr): bool
    {
        return $expr instanceof Array_ && [] === $expr->items;
    }
}
