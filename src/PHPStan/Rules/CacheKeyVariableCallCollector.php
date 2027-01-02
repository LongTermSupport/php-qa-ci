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
 * @implements Collector<MethodCall, array{string, list<string>, int, string, string|null}>
 */
final readonly class CacheKeyVariableCallCollector implements Collector
{
    private CacheKeyReader $reader;

    public function __construct()
    {
        // Loaded before the analysis starts: a class first loaded during one is not mutated by Infection.
        $this->reader = new CacheKeyReader();
    }

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    /**
     * @return array{string, list<string>, int, string, string|null}|null function, variables, line,
     *                                                                    method, the trait's file when
     *                                                                    in one
     */
    public function processNode(Node $node, Scope $scope): ?array
    {
        if (!$node->name instanceof Identifier) {
            return null;
        }

        $variables = [];
        foreach ($this->reader->keysOf($node, $scope) as $key) {
            // A value PHPStan knows is ForbidCacheKeyReservedCharacterRule's to report.
            if ($key instanceof Variable && \is_string($key->name) && [] === $scope->getType($key)->getConstantStrings()) {
                $variables[] = $key->name;
            }
        }

        if ([] === $variables) {
            return null;
        }

        return [
            ClassNameVariableWriteCollector::functionKey($scope),
            $variables,
            $node->getStartLine(),
            $node->name->toString(),
            $scope->isInTrait() ? $scope->getTraitReflection()->getFileName() : null,
        ];
    }
}
