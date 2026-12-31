<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Interface_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Bans the deprecated Serializable interface.
 *
 * The Serializable interface was deprecated in PHP 8.1. Classes should use
 * the __serialize() and its counterpart magic methods instead, which provide
 * better type safety and performance.
 *
 * @implements Rule<ClassLike>
 */
final readonly class ForbidDeprecatedSerializableRule implements Rule
{
    public const string IDENTIFIER = RuleIdentifierInterface::PREFIX . '.deprecatedSerializable';

    public function getNodeType(): string
    {
        return ClassLike::class;
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        // An interface that extends it makes every implementer Serializable, unseen.
        [$kind, $verb, $parents] = match (true) {
            $node instanceof Class_     => ['Class', 'implements', $node->implements],
            $node instanceof Interface_ => ['Interface', 'extends', $node->extends],
            default                     => ['', '', []],
        };

        foreach ($parents as $parent) {
            if ('Serializable' === $scope->resolveName($parent)) {
                return [
                    RuleErrorBuilder::message(
                        \sprintf(
                            '%s %s %s the deprecated Serializable interface (PHP 8.1). '
                            . 'Use __serialize() and its counterpart magic methods instead. '
                            . 'Remove "%s Serializable" and the legacy serialization methods.',
                            $kind,
                            $node->name->name ?? 'anonymous',
                            $verb,
                            $verb,
                        ),
                    )->identifier(self::IDENTIFIER)->build(),
                ];
            }
        }

        return [];
    }
}
