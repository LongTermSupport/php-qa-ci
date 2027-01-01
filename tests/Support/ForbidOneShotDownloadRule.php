<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Support;

use LTS\PHPQA\Http\RetryingFetch;
use LTS\PHPQA\Markdown\LinksChecker;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * This repository's own rule: a download goes through RetryingFetch. A request
 * made once fails its caller on one timeout.
 *
 * LinksChecker is outside the rule: it reads only a link's status, and a request
 * that goes unanswered is a warning there, not a failure.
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

    private const array ALLOWED_CLASSES = [RetryingFetch::class, LinksChecker::class];

    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->name instanceof Name || !$this->requests($node->name, $node, $scope)) {
            return [];
        }

        if (\in_array($scope->getClassReflection()?->getName(), self::ALLOWED_CLASSES, true)) {
            return [];
        }

        return [RuleErrorBuilder::message(self::MESSAGE)->identifier(self::IDENTIFIER)->build()];
    }

    /** A stream context, or a read of a URL written out in the code. */
    private function requests(Name $name, FuncCall $call, Scope $scope): bool
    {
        $function = strtolower($name->getLast());
        if ('stream_context_create' === $function) {
            return true;
        }

        $arguments = $call->getArgs();
        if ('file_get_contents' !== $function || [] === $arguments) {
            return false;
        }

        foreach ($scope->getType($arguments[0]->value)->getConstantStrings() as $path) {
            if (1 === \Safe\preg_match('%^https?://%i', $path->getValue())) {
                return true;
            }
        }

        return false;
    }
}
