<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\ActiveRulesLister;

use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PhpParser\Node;

/**
 * A project rule that names its identifier constant only in the builder call.
 *
 * @implements Rule<Node>
 */
final readonly class FixtureBuilderRule implements Rule
{
    public const string CODE = 'acme.builder';

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        return [RuleErrorBuilder::message('built')->identifier(self::CODE)->build()];
    }
}
