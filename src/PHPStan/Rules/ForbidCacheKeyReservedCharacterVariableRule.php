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
        $blocks  = $node->get(CacheKeyBlockCollector::class);
        $errors  = [];

        foreach ($node->get(CacheKeyVariableCallCollector::class) as $file => $calls) {
            $closures = [];
            $branches = [];
            foreach ($blocks[$file] ?? [] as [$isClosure, $spans]) {
                if ($isClosure) {
                    $closures = [...$closures, ...$spans];
                } else {
                    $branches = [...$branches, ...$spans];
                }
            }

            foreach ($calls as [$function, $variables, $line, $method, $traitFile]) {
                foreach ($variables as $variable) {
                    $writtenOn = 0;
                    $found     = '';
                    foreach ($written[$file] ?? [] as [$writtenIn, $names, $writeLine, $reserved]) {
                        if (
                            $writtenIn !== $function
                            || !\in_array($variable, $names, true)
                            || $writeLine > $line
                            || $writeLine < $writtenOn
                        ) {
                            continue;
                        }

                        // Forgetting can only quieten, so it counts from wherever it is written.
                        if ('' !== $reserved && $this->innermost($writeLine, ...$closures) !== $this->innermost($line, ...$closures)) {
                            continue;
                        }

                        $writtenOn = $writeLine;
                        $found     = $reserved;
                    }

                    // A write in a branch the call is outside of may not have run.
                    $branch = $this->innermost($writtenOn, ...$branches);
                    if ('' === $found || (null !== $branch && ($line < $branch[0] || $line > $branch[1]))) {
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
     * @param array{int, int} ...$spans
     *
     * @return array{int, int}|null the innermost span the line is in
     */
    private function innermost(int $line, array ...$spans): ?array
    {
        $innermost = null;
        foreach ($spans as $span) {
            if ($span[0] <= $line && $line <= $span[1] && (null === $innermost || $span[0] >= $innermost[0])) {
                $innermost = $span;
            }
        }

        return $innermost;
    }
}
