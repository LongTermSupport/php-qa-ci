<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/**
 * Collects, for ForbidRawSqlBuiltVariableRule, each SQL method call whose statement
 * is a local variable.
 *
 * @internal
 *
 * @implements Collector<MethodCall, array{string, string, int, string, string|null}>
 */
final readonly class RawSqlVariableCallCollector implements Collector
{
    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    /**
     * @return array{string, string, int, string, string|null}|null function, variable, line, method,
     *                                                              the trait's file when in one
     */
    public function processNode(Node $node, Scope $scope): ?array
    {
        if (!$node->name instanceof Identifier) {
            return null;
        }

        $sql = new ForbidRawSqlRule()->statementOf($node, $node->name->toString(), $scope);
        if (!$sql instanceof Arg || !$sql->value instanceof Variable || !\is_string($sql->value->name)) {
            return null;
        }

        return [
            ClassNameVariableWriteCollector::functionKey($scope),
            $sql->value->name,
            $node->getStartLine(),
            $node->name->toString(),
            $scope->isInTrait() ? $scope->getTraitReflection()->getFileName() : null,
        ];
    }
}
