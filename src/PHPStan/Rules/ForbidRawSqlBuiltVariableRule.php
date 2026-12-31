<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * The half of ForbidRawSqlRule that needs two places: a statement built in a local
 * variable and passed to a SQL method later in the same function.
 *
 * See: docs/phpstan-rules/forbid-raw-sql.md for fix documentation.
 *
 * @internal
 *
 * @implements Rule<CollectedDataNode>
 */
final readonly class ForbidRawSqlBuiltVariableRule implements Rule
{
    /** The same finding as ForbidRawSqlRule's, so the same identifier and page. */
    public const string IDENTIFIER = ForbidRawSqlRule::IDENTIFIER;

    public function getNodeType(): string
    {
        return CollectedDataNode::class;
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $built  = $node->get(RawSqlBuiltVariableCollector::class);
        $errors = [];

        foreach ($node->get(RawSqlVariableCallCollector::class) as $file => $calls) {
            foreach ($calls as [$function, $variable, $line, $method, $traitFile]) {
                $builtOn = 0;
                foreach ($built[$file] ?? [] as [$builtIn, $builtName, $builtLine]) {
                    if ($builtIn === $function && $builtName === $variable && $builtLine <= $line) {
                        $builtOn = max($builtOn, $builtLine);
                    }
                }

                if (0 === $builtOn) {
                    continue;
                }

                // A trait's lines are its own file's, and each class using it collects them again.
                $where                        = $traitFile ?? $file;
                $errors[$where . ':' . $line] = RuleErrorBuilder::message(
                    \sprintf(
                        'SQL built from strings in $%s (line %d) and passed to %s() is banned (OWASP A03 SQL Injection). '
                        . 'Use parameterised queries with placeholders instead. '
                        . 'See docs/phpstan-rules/forbid-raw-sql.md for safe alternatives.',
                        $variable,
                        $builtOn,
                        $method,
                    ),
                )->identifier(self::IDENTIFIER)->file($where)->line($line)->build();
            }
        }

        return array_values($errors);
    }
}
