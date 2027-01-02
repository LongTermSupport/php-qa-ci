<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/**
 * Collects, for ForbidCacheKeyReservedCharacterVariableRule, the lines each closure spans and the
 * lines of the statements each branch, loop or try holds, which may not run before what follows.
 *
 * @internal
 *
 * @implements Collector<Node, array{bool, int, int}>
 */
final readonly class CacheKeyBlockCollector implements Collector
{
    public function getNodeType(): string
    {
        return Node::class;
    }

    /**
     * @return array{bool, int, int}|null whether it is a closure, its first and its last line
     */
    public function processNode(Node $node, Scope $scope): ?array
    {
        if ($node instanceof Closure || $node instanceof ArrowFunction) {
            return [true, $node->getStartLine(), $node->getEndLine()];
        }

        $statements = match (true) {
            $node instanceof Stmt\If_,
            $node instanceof Stmt\ElseIf_,
            $node instanceof Stmt\Else_,
            $node instanceof Stmt\For_,
            $node instanceof Stmt\Foreach_,
            $node instanceof Stmt\While_,
            $node instanceof Stmt\Do_,
            $node instanceof Stmt\Case_,
            $node instanceof Stmt\TryCatch,
            $node instanceof Stmt\Catch_ => array_values($node->stmts),
            default                      => [],
        };

        if ([] === $statements) {
            return null;
        }

        return [false, $statements[0]->getStartLine(), $statements[\count($statements) - 1]->getEndLine()];
    }
}
