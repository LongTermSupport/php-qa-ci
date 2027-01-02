<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/**
 * Collects, for ForbidCacheKeyReservedCharacterVariableRule, each cache call whose key is a
 * local variable.
 *
 * @internal
 *
 * @implements Collector<MethodCall, array{string, string, int, string, string|null}>
 */
final readonly class CacheKeyVariableCallCollector implements Collector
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

        $key = new CacheKeyReader()->keysOf($node, $scope)[0] ?? null;
        if (!$key instanceof Variable || !\is_string($key->name)) {
            return null;
        }

        return [
            ClassNameVariableWriteCollector::functionKey($scope),
            $key->name,
            $node->getStartLine(),
            $node->name->toString(),
            $scope->isInTrait() ? $scope->getTraitReflection()->getFileName() : null,
        ];
    }
}
