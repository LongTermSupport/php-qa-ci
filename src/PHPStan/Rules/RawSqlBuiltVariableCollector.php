<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp\Concat as AppendAssign;
use PhpParser\Node\Expr\Variable;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/**
 * Collects, for ForbidRawSqlBuiltVariableRule, each local variable given a string built
 * from parts: appended to, or assigned an expression ForbidRawSqlRule reads as built.
 *
 * @internal
 *
 * @implements Collector<Expr, array{string, string, int}>
 */
final readonly class RawSqlBuiltVariableCollector implements Collector
{
    public function getNodeType(): string
    {
        return Expr::class;
    }

    /**
     * @return array{string, string, int}|null function, variable, line
     */
    public function processNode(Node $node, Scope $scope): ?array
    {
        if (!$node instanceof Assign && !$node instanceof AppendAssign) {
            return null;
        }

        if ($node instanceof Assign && !ForbidRawSqlRule::buildsSql($node->expr)) {
            return null;
        }

        if (!$node->var instanceof Variable || !\is_string($node->var->name)) {
            return null;
        }

        return [ClassNameVariableWriteCollector::functionKey($scope), $node->var->name, $node->getStartLine()];
    }
}
