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
 * @implements Collector<Node, array{bool, list<array{int, int}>}>
 */
final readonly class CacheKeyBlockCollector implements Collector
{
    public function getNodeType(): string
    {
        return Node::class;
    }

    /**
     * @return array{bool, list<array{int, int}>}|null whether they are a closure's, and each span's
     *                                                 first and last line
     */
    public function processNode(Node $node, Scope $scope): ?array
    {
        if ($node instanceof Closure || $node instanceof ArrowFunction) {
            return [true, [[$node->getStartLine(), $node->getEndLine()]]];
        }

        // PHPStan hands a collector the switch, not its cases.
        $spans = [];
        foreach ($node instanceof Stmt\Switch_ ? $node->cases : [$node] as $branch) {
            $statements = $this->statements($branch);
            if ([] !== $statements) {
                $spans[] = [$statements[0]->getStartLine(), $statements[\count($statements) - 1]->getEndLine()];
            }
        }

        return [] === $spans ? null : [false, $spans];
    }

    /** @return list<Stmt> what the node holds that may not run before what follows it */
    private function statements(Node $node): array
    {
        return match (true) {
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
    }
}
