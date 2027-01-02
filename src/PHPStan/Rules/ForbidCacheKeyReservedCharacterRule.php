<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Bans a PSR-6, PSR-16 or Symfony cache key whose written parts hold a character PSR-6 reserves.
 * A validating implementation throws on it, and a caller that catches broadly then serves empty data.
 *
 * See: docs/phpstan-rules/forbid-cache-key-reserved-character.md for fix documentation.
 *
 * @internal
 *
 * @implements Rule<MethodCall>
 */
final readonly class ForbidCacheKeyReservedCharacterRule implements Rule
{
    public const string IDENTIFIER = RuleIdentifierInterface::PREFIX . '.cacheKeyReservedCharacter';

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
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $found = '';
        foreach ($this->reader->keysOf($node, $scope) as $key) {
            $found .= $this->reader->reservedIn($key, $scope);
        }

        if ('' === $found || !$node->name instanceof Node\Identifier) {
            return [];
        }

        return [
            RuleErrorBuilder::message(
                \sprintf(
                    'Cache key passed to %s() holds "%s", which PSR-6 reserves: a validating cache throws on it. '
                    . 'See docs/phpstan-rules/forbid-cache-key-reserved-character.md.',
                    $node->name->toString(),
                    implode('', array_unique(str_split($found))),
                ),
            )->identifier(self::IDENTIFIER)->build(),
        ];
    }
}
