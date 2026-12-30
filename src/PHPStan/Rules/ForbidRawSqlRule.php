<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\TypeCombinator;

/**
 * Bans string concatenation in the arguments of a database object's SQL methods.
 *
 * Concatenated SQL enables injection (OWASP A03 Injection). Use parameterised queries
 * instead. The receiver's type decides, so another class's prepare() is not judged.
 *
 * See: docs/phpstan-rules/forbid-raw-sql.md for fix documentation.
 *
 * @implements Rule<MethodCall>
 */
final readonly class ForbidRawSqlRule implements Rule
{
    public const string IDENTIFIER = RuleIdentifierInterface::PREFIX . '.rawSql';

    /**
     * The methods that take SQL, lower case, by the type that declares them. The DBAL
     * names are strings because this package does not require DBAL.
     *
     * @var array<string, list<string>>
     */
    private const array SQL_METHODS = [
        \PDO::class                         => ['exec', 'prepare', 'query'],
        \mysqli::class                      => ['execute_query', 'multi_query', 'prepare', 'query', 'real_query'],
        'Doctrine\DBAL\Connection'          => ['executequery', 'executestatement', 'prepare'],
        'Doctrine\DBAL\Driver\Connection'   => ['exec', 'prepare', 'query'],
    ];

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->name instanceof Identifier) {
            return [];
        }

        if (!$this->takesSql($node, strtolower($node->name->toString()), $scope)) {
            return [];
        }

        foreach ($node->args as $arg) {
            // Narrow POSITIVELY to Arg. The placeholder a first-class callable
            // produces has been spelt more than one way across php-parser
            // versions, so excluding one name by instanceof leaves whichever
            // other name is current unnarrowed — and ->value undefined on it.
            if (!$arg instanceof Arg) {
                continue;
            }

            if ($this->containsConcat($arg->value)) {
                return [
                    RuleErrorBuilder::message(
                        \sprintf(
                            'String concatenation in %s() argument is banned (OWASP A03 SQL Injection). '
                            . 'Use parameterised queries with placeholders instead. '
                            . 'See docs/phpstan-rules/forbid-raw-sql.md for safe alternatives.',
                            $node->name->toString(),
                        ),
                    )->identifier(self::IDENTIFIER)->build(),
                ];
            }
        }

        return [];
    }

    private function takesSql(MethodCall $call, string $method, Scope $scope): bool
    {
        $receiver = null;
        foreach (self::SQL_METHODS as $type => $methods) {
            if (!\in_array($method, $methods, true)) {
                continue;
            }

            $receiver ??= TypeCombinator::removeNull($scope->getType($call->var));
            if (new ObjectType($type)->isSuperTypeOf($receiver)->yes()) {
                return true;
            }
        }

        return false;
    }

    private function containsConcat(Node $node): bool
    {
        if ($node instanceof Concat) {
            return true;
        }

        $finder = new NodeFinder();

        return $finder->findFirst($node, static fn (Node $n): bool => $n instanceof Concat) instanceof Node;
    }
}
