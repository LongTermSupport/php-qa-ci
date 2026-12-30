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
use PHPStan\Type\Constant\ConstantBooleanType;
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
        'Doctrine\DBAL\Connection'          => [
            'executequery', 'executestatement', 'prepare',
            'fetchallassociative', 'fetchallassociativeindexed', 'fetchallkeyvalue', 'fetchallnumeric',
            'fetchassociative', 'fetchfirstcolumn', 'fetchnumeric', 'fetchone',
            'iterateassociative', 'iterateassociativeindexed', 'iteratecolumn', 'iteratekeyvalue', 'iteratenumeric',
        ],
        'Doctrine\DBAL\Driver\Connection'   => ['exec', 'prepare', 'query'],
    ];

    /** @var list<string> what those methods call the parameter that is the statement */
    private const array SQL_PARAMETERS = ['query', 'sql', 'statement'];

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

        $sql = $this->sqlArgument($node);
        if (!$sql instanceof Arg || !$this->containsConcat($sql->value)) {
            return [];
        }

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

    /**
     * The argument that is the statement: the first, or the one named as it. Every other
     * argument is a bound value or an option, where concatenation is harmless.
     */
    private function sqlArgument(MethodCall $call): ?Arg
    {
        foreach ($call->args as $position => $arg) {
            // Narrow POSITIVELY to Arg. The placeholder a first-class callable
            // produces has been spelt more than one way across php-parser
            // versions, so excluding one name by instanceof leaves whichever
            // other name is current unnarrowed.
            if (!$arg instanceof Arg) {
                continue;
            }

            $name = $arg->name?->toString();
            if (null === $name ? 0 === $position : \in_array($name, self::SQL_PARAMETERS, true)) {
                return $arg;
            }
        }

        return null;
    }

    private function takesSql(MethodCall $call, string $method, Scope $scope): bool
    {
        $types = [];
        foreach (self::SQL_METHODS as $type => $methods) {
            if (\in_array($method, $methods, true)) {
                $types[] = new ObjectType($type);
            }
        }

        if ([] === $types) {
            return false;
        }

        // Without null and false, which a failed connection leaves in the type.
        $receiver = TypeCombinator::remove(
            TypeCombinator::removeNull($scope->getType($call->var)),
            new ConstantBooleanType(false),
        );

        return TypeCombinator::union(...$types)->isSuperTypeOf($receiver)->yes();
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
