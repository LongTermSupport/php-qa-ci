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
 * Collects, for ForbidCacheKeyReservedCharacterVariableRule, what each write of a local variable
 * puts into it. A plain assignment is collected even when it writes nothing reserved, since it
 * replaces what was there; such an append changes nothing and is not.
 *
 * @internal
 *
 * @implements Collector<Expr, array{string, string, int, string}>
 */
final readonly class CacheKeyVariableWriteCollector implements Collector
{
    public function getNodeType(): string
    {
        return Expr::class;
    }

    /**
     * @return array{string, string, int, string}|null function, variable, line, reserved characters
     */
    public function processNode(Node $node, Scope $scope): ?array
    {
        if (!$node instanceof Assign && !$node instanceof AppendAssign) {
            return null;
        }

        if (!$node->var instanceof Variable || !\is_string($node->var->name)) {
            return null;
        }

        $found = new CacheKeyReader()->reservedIn($node->expr, $scope);
        if ($node instanceof AppendAssign && '' === $found) {
            return null;
        }

        return [ClassNameVariableWriteCollector::functionKey($scope), $node->var->name, $node->getStartLine(), $found];
    }
}
