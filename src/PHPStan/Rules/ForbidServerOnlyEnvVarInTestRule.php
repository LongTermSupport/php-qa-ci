<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Unset_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Reports a test that sets an environment variable through `$_SERVER` alone.
 *
 * Symfony reads `$_ENV` before `$_SERVER`, so where the variable is also exported and
 * `variables_order` contains `E`, the exported value wins and nothing says so: a kernel pointed at
 * a scratch database connects to the real one. A write to `$_ENV` of the same name, or an unset of
 * it, in the same function or method satisfies the rule.
 *
 * Only names shaped like environment variables are read, and not the ones a web server sets about
 * a request, which tests of request handling write on purpose.
 *
 * See: docs/phpstan-rules/forbid-server-only-env-var.md.
 *
 * @implements Rule<FunctionLike>
 */
final readonly class ForbidServerOnlyEnvVarInTestRule implements Rule
{
    /** The identifier every finding carries, resolved by rule-doc. */
    public const string IDENTIFIER = RuleIdentifierInterface::PREFIX . '.serverOnlyEnvVar';

    /** The message every finding carries; the variable's name fills it. */
    public const string MESSAGE = "\$_SERVER['%1\$s'] is set without \$_ENV['%1\$s']: Symfony reads \$_ENV first, so an exported variable silently overrides this value. Pass the value to the kernel directly, or set \$_ENV['%1\$s'] as well.";

    /** The shape of an environment variable's name. */
    private const string VARIABLE_NAME = '/^[A-Z][A-Z0-9_]*$/D';

    /** What a web server or the CLI puts in `$_SERVER` about the request itself. */
    private const string REQUEST_NAME = '/^(?:(?:HTTP|REQUEST|REMOTE|SERVER|SCRIPT|CONTENT|PHP)_\w*|HTTPS|QUERY_STRING|PATH_INFO|DOCUMENT_ROOT)$/D';

    /** The superglobal Symfony reads second. */
    private const string SERVER = '_SERVER';

    /** The superglobal Symfony reads first. */
    private const string ENV = '_ENV';

    public function __construct(
        private TestCodeDetector $testCodeDetector,
    ) {
    }

    public function getNodeType(): string
    {
        return FunctionLike::class;
    }

    /**
     * @param FunctionLike $node
     *
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        // A closure's writes belong to the function around it, which is read as a whole.
        if (!$node instanceof ClassMethod && !$node instanceof Function_) {
            return [];
        }

        if (!$this->testCodeDetector->isTestCode($scope->getFile(), $scope->getNamespace())) {
            return [];
        }

        $errors     = [];
        $settled    = $this->namesSettledInEnv($node, $scope);
        foreach (new NodeFinder()->findInstanceOf($node->getStmts() ?? [], Assign::class) as $assign) {
            foreach ($this->keysOf($assign->var, self::SERVER, $scope) as $name) {
                if (\in_array($name, $settled, true) || !$this->isSettingName($name)) {
                    continue;
                }

                $errors[] = RuleErrorBuilder::message(\sprintf(self::MESSAGE, $name))
                    ->identifier(self::IDENTIFIER)
                    ->line($assign->getStartLine())
                    ->build()
                ;
            }
        }

        return $errors;
    }

    /**
     * The names the function writes to `$_ENV` or unsets from it, either of which leaves no
     * exported value to be read first. `putenv()` does neither.
     *
     * @return list<string>
     */
    private function namesSettledInEnv(ClassMethod|Function_ $node, Scope $scope): array
    {
        $names  = [];
        $finder = new NodeFinder();
        foreach ($finder->findInstanceOf($node->getStmts() ?? [], Assign::class) as $assign) {
            $names = [...$names, ...$this->keysOf($assign->var, self::ENV, $scope)];
        }

        foreach ($finder->findInstanceOf($node->getStmts() ?? [], Unset_::class) as $unset) {
            foreach ($unset->vars as $target) {
                $names = [...$names, ...$this->keysOf($target, self::ENV, $scope)];
            }
        }

        return $names;
    }

    /** @return list<string> the constant keys of $superglobal the expression is an element of */
    private function keysOf(Expr $target, string $superglobal, Scope $scope): array
    {
        if (!$target instanceof ArrayDimFetch || !$target->var instanceof Variable || $superglobal !== $target->var->name || !$target->dim instanceof Expr) {
            return [];
        }

        $names = [];
        foreach ($scope->getType($target->dim)->getConstantStrings() as $string) {
            $names[] = $string->getValue();
        }

        return $names;
    }

    private function isSettingName(string $name): bool
    {
        return 1 === \Safe\preg_match(self::VARIABLE_NAME, $name) && 0 === \Safe\preg_match(self::REQUEST_NAME, $name);
    }
}
