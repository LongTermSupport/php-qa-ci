<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp\Concat as AppendAssign;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Foreach_;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\ObjectType;

/**
 * Collects, for ForbidCacheKeyReservedCharacterVariableRule, what each write of a local variable
 * puts into it, and the lines each closure spans. A write whose value cannot be read (a foreach,
 * a destructuring, a reference, a by-reference argument) is collected as holding nothing reserved,
 * since it replaces what was there. An append of nothing reserved changes nothing and is not.
 *
 * @internal
 *
 * @implements Collector<Node, array{string, list<string>, int, int, string|null}>
 */
final readonly class CacheKeyVariableWriteCollector implements Collector
{
    public function __construct(private ReflectionProvider $reflectionProvider)
    {
    }

    public function getNodeType(): string
    {
        return Node::class;
    }

    /**
     * @return array{string, list<string>, int, int, string|null}|null function, variables, first and
     *                                                                 last line, reserved characters
     *                                                                 (null for a closure)
     */
    public function processNode(Node $node, Scope $scope): ?array
    {
        $found = '';
        if ($node instanceof Closure || $node instanceof ArrowFunction) {
            $names = [];
            $found = null;
        } elseif ($node instanceof Assign) {
            $names = $this->names($node->var);
            $found = $node->var instanceof Variable ? new CacheKeyReader()->reservedIn($node->expr, $scope) : '';
        } elseif ($node instanceof AppendAssign) {
            $found = new CacheKeyReader()->reservedIn($node->expr, $scope);
            $names = '' === $found ? [] : $this->names($node->var);
        } else {
            $names = match (true) {
                $node instanceof AssignRef => [...$this->names($node->var), ...$this->names($node->expr)],
                $node instanceof Foreach_  => [
                    ...$this->names($node->valueVar),
                    ...($node->keyVar instanceof Expr ? $this->names($node->keyVar) : []),
                ],
                default                    => $this->passedByReference($node, $scope),
            };
        }

        if ([] === $names && null !== $found) {
            return null;
        }

        return [
            ClassNameVariableWriteCollector::functionKey($scope),
            $names,
            $node->getStartLine(),
            $node->getEndLine(),
            $found,
        ];
    }

    /** @return list<string> the local variables a write to the target replaces */
    private function names(Expr $target): array
    {
        if ($target instanceof Variable) {
            return \is_string($target->name) ? [$target->name] : [];
        }

        if ($target instanceof ArrayDimFetch) {
            return $this->names($target->var);
        }

        if (!$target instanceof List_) {
            return [];
        }

        $names = [];
        foreach ($target->items as $item) {
            if (null !== $item) {
                $names = [...$names, ...$this->names($item->value)];
            }
        }

        return $names;
    }

    /** @return list<string> the variables a call may overwrite through a reference parameter */
    private function passedByReference(Node $node, Scope $scope): array
    {
        if (!$node instanceof FuncCall && !$node instanceof MethodCall && !$node instanceof StaticCall) {
            return [];
        }

        if ($node->isFirstClassCallable()) {
            return [];
        }

        $variants = $this->variants($node, $scope);
        $names    = [];
        foreach ($node->getArgs() as $position => $argument) {
            if (!$argument->value instanceof Variable) {
                continue;
            }

            foreach ($variants as $variant) {
                if ($this->takesReference($variant, $position, $argument->name?->toString())) {
                    $names = [...$names, ...$this->names($argument->value)];

                    break;
                }
            }
        }

        return $names;
    }

    private function takesReference(ParametersAcceptor $variant, int $position, ?string $name): bool
    {
        foreach ($variant->getParameters() as $index => $parameter) {
            $matches = null             === $name
                ? $index                === $position || ($parameter->isVariadic() && $index < $position)
                : $parameter->getName() === $name;
            if ($matches) {
                return $parameter->passedByReference()->yes();
            }
        }

        return false;
    }

    /** @return list<ParametersAcceptor> */
    private function variants(FuncCall|MethodCall|StaticCall $call, Scope $scope): array
    {
        if ($call instanceof FuncCall) {
            return $call->name instanceof Name && $this->reflectionProvider->hasFunction($call->name, $scope)
                ? $this->reflectionProvider->getFunction($call->name, $scope)->getVariants()
                : [];
        }

        if (!$call->name instanceof Identifier) {
            return [];
        }

        if ($call instanceof MethodCall) {
            $type = $scope->getType($call->var);
        } elseif ($call->class instanceof Name) {
            $type = new ObjectType($scope->resolveName($call->class));
        } else {
            return [];
        }

        return $scope->getMethodReflection($type, $call->name->toString())?->getVariants() ?? [];
    }
}
