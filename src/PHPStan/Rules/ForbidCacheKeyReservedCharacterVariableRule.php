<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * The half of ForbidCacheKeyReservedCharacterRule that needs two places: a key put together in a
 * local variable and passed to a cache later in the same function. The last write above the call
 * decides, by line.
 *
 * See: docs/phpstan-rules/forbid-cache-key-reserved-character.md for fix documentation.
 *
 * @internal
 *
 * @implements Rule<CollectedDataNode>
 */
final readonly class ForbidCacheKeyReservedCharacterVariableRule implements Rule
{
    /** The same finding as ForbidCacheKeyReservedCharacterRule's, so the same identifier and page. */
    public const string IDENTIFIER = ForbidCacheKeyReservedCharacterRule::IDENTIFIER;

    public function getNodeType(): string
    {
        return CollectedDataNode::class;
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $written = $node->get(CacheKeyVariableWriteCollector::class);
        $errors  = [];

        foreach ($node->get(CacheKeyVariableCallCollector::class) as $file => $calls) {
            $writes   = $written[$file] ?? [];
            $closures = [];
            foreach ($writes as [, , $first, $last, $reserved]) {
                if (null === $reserved) {
                    $closures[] = [$first, $last];
                }
            }

            foreach ($calls as [$function, $variables, $line, $method, $traitFile]) {
                foreach ($variables as $variable) {
                    $writtenOn = 0;
                    $found     = '';
                    foreach ($writes as [$writtenIn, $names, $writeLine, , $reserved]) {
                        if (
                            $writtenIn === $function
                            && \in_array($variable, $names, true)
                            && $writeLine <= $line
                            && $writeLine >= $writtenOn
                            && $this->closureAt($writeLine, $closures) === $this->closureAt($line, $closures)
                        ) {
                            $writtenOn = $writeLine;
                            $found     = (string)$reserved;
                        }
                    }

                    if ('' === $found) {
                        continue;
                    }

                    // A trait's lines are its own file's, and each class using it collects them again.
                    $where                                          = $traitFile ?? $file;
                    $errors[$where . ':' . $line . ':' . $variable] = RuleErrorBuilder::message(
                        \sprintf(
                            'Cache key in $%s (line %d), passed to %s(), holds "%s", which PSR-6 reserves: '
                            . 'a validating cache throws on it. See docs/phpstan-rules/forbid-cache-key-reserved-character.md.',
                            $variable,
                            $writtenOn,
                            $method,
                            $found,
                        ),
                    )->identifier(self::IDENTIFIER)->file($where)->line($line)->build();
                }
            }
        }

        return array_values($errors);
    }

    /**
     * The innermost closure the line is in, as its first and last line: a closure's variables
     * are not those around it. Empty when the line is in none.
     *
     * @param list<array{int, int}> $closures
     */
    private function closureAt(int $line, array $closures): string
    {
        $innermost = '';
        $start     = 0;
        foreach ($closures as [$first, $last]) {
            if ($first <= $line && $line <= $last && $first >= $start) {
                $start     = $first;
                $innermost = $first . '-' . $last;
            }
        }

        return $innermost;
    }
}
