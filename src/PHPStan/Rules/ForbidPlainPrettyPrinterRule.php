<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Code that analyses code for PHPStan prints the nodes it was given with
 * PHPStan's own printer, never with a plain php-parser one.
 *
 * PHPStan puts node types of its own (TypeExpr, for one) into the expressions
 * it rewrites once its bleeding-edge toggles are on. A plain
 * PhpParser\PrettyPrinter\Standard has no method for them, so printing such an
 * expression is an internal error that aborts the run.
 *
 * WRONG:
 *   $this->printer = new PhpParser\PrettyPrinter\Standard();
 *
 * RIGHT:
 *   public function __construct(private PHPStan\Node\Printer\Printer $printer) {}
 *
 * Only a plain printer built with `new` is flagged: a subclass of Standard, an
 * anonymous class extending it and a printer built through a factory are not.
 *
 * Fires in a class declared under a namespace with a PHPStan segment, where a
 * project keeps its rules, collectors and their helpers. Namespace segments
 * are compared whole: `MyPHPStanTools` is not one. Test code is skipped, where a
 * plain printer is a fine stand-in for the one PHPStan supplies.
 *
 * @implements Rule<New_>
 */
final readonly class ForbidPlainPrettyPrinterRule implements Rule
{
    public const string IDENTIFIER = RuleIdentifierInterface::PREFIX . '.plainPrettyPrinter';

    private const string PLAIN_PRINTER = \PhpParser\PrettyPrinter\Standard::class;

    private const string PHPSTAN_SEGMENT = 'PHPStan';

    public function __construct(
        private TestCodeDetector $testCodeDetector,
    ) {
    }

    public function getNodeType(): string
    {
        return New_::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->class instanceof Name || self::PLAIN_PRINTER !== $scope->resolveName($node->class)) {
            return [];
        }

        $namespace = $scope->getNamespace();
        if (null === $namespace || !\in_array(self::PHPSTAN_SEGMENT, explode('\\', $namespace), true)) {
            return [];
        }

        if ($this->testCodeDetector->isTestCode($scope->getFile(), $namespace)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(
                'Print nodes with ' . \PHPStan\Node\Printer\Printer::class . ', not ' . \PhpParser\PrettyPrinter\Standard::class . ': '
                . 'PHPStan puts node types of its own into the expressions it rewrites, and a plain printer '
                . 'stops the whole run with an internal error when it meets one.',
            )->identifier(self::IDENTIFIER)->build(),
        ];
    }
}
