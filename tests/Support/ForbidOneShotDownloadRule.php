<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Support;

use LTS\PHPQA\Http\RetryingFetch;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * This repository's own rule: an HTTP request is made by RetryingFetch alone. A
 * request with its own stream context fails its caller on one timeout.
 *
 * @internal
 *
 * @implements Rule<FuncCall>
 */
final readonly class ForbidOneShotDownloadRule implements Rule
{
    public const string IDENTIFIER = 'phpqaciRepo.oneShotDownload';

    public const string MESSAGE = 'A request made here fails on one timeout. Download through '
        . 'RetryingFetch. See CLAUDE/one-shot-download.md';

    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->name instanceof Name || 'stream_context_create' !== $node->name->toLowerString()) {
            return [];
        }

        if (RetryingFetch::class === $scope->getClassReflection()?->getName()) {
            return [];
        }

        return [RuleErrorBuilder::message(self::MESSAGE)->identifier(self::IDENTIFIER)->build()];
    }
}
