<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\ActiveRulesLister;

use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PhpParser\Node;

/**
 * A project rule whose identifier the project's own index describes.
 *
 * @implements Rule<Node>
 */
final readonly class FixtureIndexedRule implements Rule
{
    public const string IDENTIFIER = 'acme.indexed';

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        return [RuleErrorBuilder::message('indexed')->identifier(self::IDENTIFIER)->build()];
    }
}
