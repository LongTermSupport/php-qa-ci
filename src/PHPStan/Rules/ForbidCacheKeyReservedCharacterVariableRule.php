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
            foreach ($calls as [$function, $variable, $line, $method, $traitFile]) {
                $writtenOn = 0;
                $found     = '';
                foreach ($written[$file] ?? [] as [$writtenIn, $name, $writeLine, $reserved]) {
                    if ($writtenIn === $function && $name === $variable && $writeLine <= $line && $writeLine >= $writtenOn) {
                        $writtenOn = $writeLine;
                        $found     = $reserved;
                    }
                }

                if ('' === $found) {
                    continue;
                }

                // A trait's lines are its own file's, and each class using it collects them again.
                $where                        = $traitFile ?? $file;
                $errors[$where . ':' . $line] = RuleErrorBuilder::message(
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

        return array_values($errors);
    }
}
