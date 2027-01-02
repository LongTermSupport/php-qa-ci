<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp\Concat as AppendAssign;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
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
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

/**
 * Collects, for ForbidCacheKeyReservedCharacterVariableRule, what each write of a local variable
 * puts into it. A write whose value cannot be read (a foreach, a destructuring, a reference, a
 * by-reference argument or closure use) is collected as holding nothing reserved, since it
 * replaces what was there. An append of nothing reserved changes nothing and is not.
 *
 * @internal
 *
 * @implements Collector<Node, array{string, list<string>, int, string}>
 */
final readonly class CacheKeyVariableWriteCollector implements Collector
{
    private CacheKeyReader $reader;

    public function __construct(private ReflectionProvider $reflectionProvider)
    {
        // Loaded before the analysis starts: a class first loaded during one is not mutated by Infection.
        $this->reader = new CacheKeyReader();
    }

    public function getNodeType(): string
    {
        return Node::class;
    }

    /**
     * @return array{string, list<string>, int, string}|null function, variables, line, reserved
     *                                                       characters
     */
    public function processNode(Node $node, Scope $scope): ?array
    {
        $found = '';
        if ($node instanceof Assign) {
            $names = $this->names($node->var);
            $found = $node->var instanceof Variable ? $this->reader->reservedIn($node->expr, $scope) : '';
        } elseif ($node instanceof AppendAssign) {
            $found = $this->reader->reservedIn($node->expr, $scope);
            $names = '' === $found ? [] : $this->names($node->var);
        } else {
            $names = match (true) {
                $node instanceof AssignRef => [...$this->names($node->var), ...$this->names($node->expr)],
                $node instanceof Foreach_  => [
                    ...$this->names($node->valueVar),
                    ...($node->keyVar instanceof Expr ? $this->names($node->keyVar) : []),
                ],
                $node instanceof Closure   => $this->usedByReference($node),
                default                    => $this->passedByReference($node, $scope),
            };
        }

        if ([] === $names) {
            return null;
        }

        return [ClassNameVariableWriteCollector::functionKey($scope), $names, $node->getStartLine(), $found];
    }

    /** @return list<string> the variables a closure may overwrite, used by reference */
    private function usedByReference(Closure $closure): array
    {
        $names = [];
        foreach ($closure->uses as $use) {
            if ($use->byRef) {
                $names = [...$names, ...$this->names($use->var)];
            }
        }

        return $names;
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
        $isCall = $node instanceof FuncCall || $node instanceof MethodCall || $node instanceof StaticCall;
        if (!$isCall && !$node instanceof New_) {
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

            // A callee with no signature to read may take it by reference.
            if ([] === $variants) {
                $names = [...$names, ...$this->names($argument->value)];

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
    private function variants(FuncCall|MethodCall|StaticCall|New_ $call, Scope $scope): array
    {
        if ($call instanceof New_) {
            return $call->class instanceof Name
                ? $this->methodVariants(new ObjectType($scope->resolveName($call->class)), '__construct', $scope)
                : [];
        }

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

        return $this->methodVariants($type, $call->name->toString(), $scope);
    }

    /** @return list<ParametersAcceptor> */
    private function methodVariants(Type $type, string $method, Scope $scope): array
    {
        // A call on a nullable receiver is the call on what it is when not null.
        return $scope->getMethodReflection(TypeCombinator::removeNull($type), $method)?->getVariants() ?? [];
    }
}
