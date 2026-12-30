<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Dto\CreatorCallDto;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\TryCatch;

/**
 * Reads, from one class as PHPStan hands it to a rule (names resolved), the facts
 * {@see RequireTeardownForCreatedResourceRule} judges: the calls that may be creations, raw
 * creation SQL, registrar calls, finally blocks that release, and teardown hooks that
 * release. A release is a call to a teardown method by name (on any receiver, or static),
 * optionally a `DROP DATABASE`/`DROP SCHEMA` string, found directly or in a method of the
 * same class reached through `$this->`, `self::` or `static::`.
 *
 * Creations, raw SQL and registrars are read from the method's own body only: a closure,
 * arrow function, nested function or anonymous class runs at another time, if at all.
 */
final readonly class ResourceReleaseScanner
{
    private const string CONSTRUCTOR = '__construct';

    private const string CREATE_PATTERN = '/\bcreate\s+(?:database|schema)\b/i';

    private const string DROP_PATTERN = '/\bdrop\s+(?:database|schema)\b/i';

    private const string SELF = 'self';

    private const string STATIC = 'static';

    private const string PARENT = 'parent';

    private const string THIS = 'this';

    /**
     * @return list<CreatorCallDto> static calls and `new` expressions whose class is known, in source order
     */
    public function creatorCalls(ClassMethod $method, Class_ $class): array
    {
        $calls = [];
        foreach ($this->nodesIn(false, ...($method->stmts ?? [])) as $node) {
            if ($node instanceof StaticCall && $node->class instanceof Name && $node->name instanceof Identifier) {
                $className = $this->resolveClassName($node->class, $class);
                if (null !== $className) {
                    $calls[] = new CreatorCallDto($className, $node->name->toString(), $node->getStartLine(), $node->getEndLine());
                }

                continue;
            }

            if ($node instanceof New_ && $node->class instanceof Name) {
                $className = $this->resolveClassName($node->class, $class);
                if (null !== $className) {
                    $calls[] = new CreatorCallDto($className, self::CONSTRUCTOR, $node->getStartLine(), $node->getEndLine());
                }
            }
        }

        return $calls;
    }

    /**
     * @return list<int> the lines of strings holding `CREATE DATABASE` or `CREATE SCHEMA`, any case
     */
    public function rawCreationLines(ClassMethod $method): array
    {
        $lines = [];
        foreach ($this->nodesIn(false, ...($method->stmts ?? [])) as $node) {
            if ($this->holdsCreation($node)) {
                $lines[] = $node->getStartLine();
            }
        }

        return $lines;
    }

    /**
     * @param string ...$registrars function names, or `Class::method` for a static method
     *
     * @return list<int> the lines of the method's calls to one of the registrars
     */
    public function registrarCallLines(ClassMethod $method, string ...$registrars): array
    {
        $wanted = array_map($this->normalise(...), $registrars);
        $lines  = [];
        foreach ($this->nodesIn(false, ...($method->stmts ?? [])) as $node) {
            $called = $this->registrarName($node);
            if (null !== $called && \in_array($this->normalise($called), $wanted, true)) {
                $lines[] = $node->getStartLine();
            }
        }

        return $lines;
    }

    /**
     * @param bool   $dropReleases       whether a `DROP DATABASE`/`DROP SCHEMA` string counts as a release
     * @param string ...$teardownMethods the method names whose call releases
     *
     * @return list<int> the last line of each finally in the method that releases
     */
    public function releasingFinallyEndLines(ClassMethod $method, Class_ $class, bool $dropReleases, string ...$teardownMethods): array
    {
        $lines = [];
        foreach ($this->nodesIn(false, ...($method->stmts ?? [])) as $node) {
            if (!$node instanceof TryCatch || !$node->finally instanceof Node\Stmt\Finally_) {
                continue;
            }

            if ($this->releases($class, $dropReleases, array_values($teardownMethods), [], ...$node->finally->stmts)) {
                $lines[] = $node->finally->getEndLine();
            }
        }

        return $lines;
    }

    /**
     * @param list<string> $hooks              the teardown hook method names
     * @param bool         $dropReleases       whether a `DROP DATABASE`/`DROP SCHEMA` string counts as a release
     * @param string       ...$teardownMethods the method names whose call releases
     */
    public function hooksRelease(Class_ $class, array $hooks, bool $dropReleases, string ...$teardownMethods): bool
    {
        foreach ($hooks as $hook) {
            $method = $class->getMethod($hook);
            if (!$method instanceof ClassMethod) {
                continue;
            }

            if ($this->releases($class, $dropReleases, array_values($teardownMethods), [$method->name->toLowerString()], ...($method->stmts ?? []))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string ...$attributes attribute FQCNs
     */
    public function carriesAttribute(ClassMethod $method, string ...$attributes): bool
    {
        $wanted = array_map($this->normalise(...), $attributes);
        foreach ($method->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if (\in_array($this->normalise($attribute->name->toString()), $wanted, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<string> $teardownMethods
     * @param list<string> $visited         lower-cased names of the class's methods already searched
     */
    private function releases(Class_ $class, bool $dropReleases, array $teardownMethods, array $visited, Node ...$nodes): bool
    {
        $wanted = array_map(strtolower(...), $teardownMethods);
        foreach ($this->nodesIn(true, ...$nodes) as $node) {
            if ($dropReleases && $this->holdsDrop($node)) {
                return true;
            }

            $called = $this->calledMethodName($node);
            if (null === $called) {
                continue;
            }

            if (\in_array(strtolower($called), $wanted, true)) {
                return true;
            }

            $ownMethod = $this->isOwnMethodCall($node) ? $class->getMethod($called) : null;
            if (!$ownMethod instanceof ClassMethod || \in_array($ownMethod->name->toLowerString(), $visited, true)) {
                continue;
            }

            $visited[] = $ownMethod->name->toLowerString();
            if ($this->releases($class, $dropReleases, $teardownMethods, $visited, ...($ownMethod->stmts ?? []))) {
                return true;
            }
        }

        return false;
    }

    private function calledMethodName(Node $node): ?string
    {
        if (($node instanceof MethodCall || $node instanceof NullsafeMethodCall || $node instanceof StaticCall) && $node->name instanceof Identifier) {
            return $node->name->toString();
        }

        return null;
    }

    private function isOwnMethodCall(Node $node): bool
    {
        if ($node instanceof MethodCall || $node instanceof NullsafeMethodCall) {
            return $node->var instanceof Variable && self::THIS === $node->var->name;
        }

        return $node instanceof StaticCall
            && $node->class instanceof Name
            && \in_array($node->class->toLowerString(), [self::SELF, self::STATIC], true);
    }

    private function registrarName(Node $node): ?string
    {
        if ($node instanceof FuncCall && $node->name instanceof Name) {
            return $node->name->toString();
        }

        if ($node instanceof StaticCall && $node->class instanceof Name && $node->name instanceof Identifier) {
            return $node->class->toString() . '::' . $node->name->toString();
        }

        return null;
    }

    private function holdsCreation(Node $node): bool
    {
        $value = $this->stringValue($node);

        return null !== $value && 1 === \Safe\preg_match(self::CREATE_PATTERN, $value);
    }

    private function holdsDrop(Node $node): bool
    {
        $value = $this->stringValue($node);

        return null !== $value && 1 === \Safe\preg_match(self::DROP_PATTERN, $value);
    }

    private function stringValue(Node $node): ?string
    {
        if ($node instanceof String_ || $node instanceof InterpolatedStringPart) {
            return $node->value;
        }

        return null;
    }

    private function resolveClassName(Name $name, Class_ $class): ?string
    {
        return match ($name->toLowerString()) {
            self::SELF, self::STATIC => $class->namespacedName?->toString(),
            self::PARENT             => $class->extends?->toString(),
            default                  => $name->toString(),
        };
    }

    private function normalise(string $name): string
    {
        return strtolower(ltrim($name, '\\'));
    }

    /**
     * Every node under the given ones, each before its children, in source order.
     *
     * @param bool $enterNestedScopes whether to descend into closures, arrow functions,
     *                                nested functions and anonymous classes
     *
     * @return list<Node>
     */
    private function nodesIn(bool $enterNestedScopes, Node ...$nodes): array
    {
        $found = [];
        foreach ($nodes as $node) {
            $found[] = $node;
            if (!$enterNestedScopes && $this->isNestedScope($node)) {
                continue;
            }

            $properties = get_object_vars($node);
            foreach ($node->getSubNodeNames() as $subNodeName) {
                $value    = $properties[$subNodeName] ?? null;
                $children = array_values(array_filter(
                    \is_array($value) ? $value : [$value],
                    static fn (mixed $child): bool => $child instanceof Node,
                ));
                array_push($found, ...$this->nodesIn($enterNestedScopes, ...$children));
            }
        }

        return $found;
    }

    private function isNestedScope(Node $node): bool
    {
        return $node instanceof Closure
            || $node instanceof ArrowFunction
            || $node instanceof Function_
            || $node instanceof ClassLike;
    }
}
