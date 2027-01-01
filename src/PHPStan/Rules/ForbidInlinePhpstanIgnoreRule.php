<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Stmt\Namespace_;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PhpToken;

/**
 * Bans inline PHPStan suppression annotations in source code.
 *
 * Inline suppression annotations hide type errors instead of fixing them.
 * Fix the underlying type issue using type guards, array shapes, or Safe functions.
 *
 * If a suppression is truly irreducible, it must be managed in phpstan.neon
 * with a specific identifier and path instead of hidden inline.
 *
 * Reads the file's tokens, so a comment anywhere is seen. The finding cannot be
 * ignored, or the annotation on its own line would silence it.
 *
 * Skips test code (TestCodeDetector) and the QaConfig namespace.
 *
 * @implements Rule<FileNode>
 */
final readonly class ForbidInlinePhpstanIgnoreRule implements Rule
{
    public const string IDENTIFIER = RuleIdentifierInterface::PREFIX . '.inlinePhpstanIgnore';

    private const string PATTERN = '/@phpstan\x2dignore/';

    private const string QA_CONFIG = 'QaConfig';

    public function __construct(
        private TestCodeDetector $testCodeDetector,
    ) {
    }

    public function getNodeType(): string
    {
        return FileNode::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $errors = [];
        foreach (PhpToken::tokenize(\Safe\file_get_contents($scope->getFile())) as $token) {
            if (!$token->is([T_COMMENT, T_DOC_COMMENT]) || 1 !== \Safe\preg_match(self::PATTERN, $token->text)) {
                continue;
            }

            if ($this->isExempt($scope->getFile(), $this->namespaceAt($node, $token->line))) {
                continue;
            }

            $errors[] = RuleErrorBuilder::message(
                'Inline PHPStan suppression annotations are forbidden. '
                . 'Fix the underlying type issue instead '
                . '(use type guards, array shapes, \Safe\ functions, etc.). '
                . 'If truly irreducible, manage via ignoreErrors in phpstan.neon '
                . 'with a specific identifier and path.',
            )->identifier(self::IDENTIFIER)->line($token->line)->nonIgnorable()->build();
        }

        return $errors;
    }

    private function isExempt(string $file, ?string $namespace): bool
    {
        if ($this->testCodeDetector->isTestCode($file, $namespace)) {
            return true;
        }

        return self::QA_CONFIG === $namespace
            || (null !== $namespace && str_starts_with($namespace, self::QA_CONFIG . '\\'));
    }

    /** The namespace the line is in: the last one declared at or above it. */
    private function namespaceAt(FileNode $file, int $line): ?string
    {
        $namespace = null;
        foreach ($file->getNodes() as $statement) {
            if ($statement instanceof Namespace_ && $statement->getStartLine() <= $line) {
                $namespace = $statement->name?->toString();
            }
        }

        return $namespace;
    }
}
