<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\ShellExec;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Bans PHP functions that execute code, run shell commands or disclose source.
 *
 * These are OWASP A03 risks with no legitimate place in application source:
 * run shell commands through Symfony Process, serialise through JSON.
 *
 * Part of the list below is lifted from spaze/phpstan-disallowed-calls (MIT,
 * Copyright (c) 2018 Michal Špaček), whose execution-calls and dangerous-calls
 * bundles are the reference for this class. The list is carried here rather
 * than the engine imported, so that one rule owns the convention and the two
 * cannot drift; each lifted entry is marked "spaze" in the list, which maps
 * each banned function to the reason that becomes its message.
 *
 * See: docs/phpstan-rules/forbid-dangerous-functions.md for fix documentation.
 *
 * @implements Rule<Expr>
 */
final readonly class ForbidDangerousFunctionsRule implements Rule
{
    public const string IDENTIFIER = RuleIdentifierInterface::PREFIX . '.dangerousFunctions';

    /** The namespace of the thecodingmachine/safe wrappers, as a lower-cased prefix. */
    private const string SAFE_NAMESPACE = 'safe\\';

    /** @var array<string, string> */
    private const array BANNED_FUNCTIONS = [
        'exec'            => 'runs a shell command; use Symfony Process',
        'shell_exec'      => 'runs a shell command, as does the backtick operator; use Symfony Process',
        'system'          => 'runs a shell command; use Symfony Process',
        'passthru'        => 'runs a shell command; use Symfony Process',
        'proc_open'       => 'runs a shell command; use Symfony Process',
        'popen'           => 'runs a shell command; use Symfony Process',
        'pcntl_exec'      => 'replaces the running process with a program; use Symfony Process (spaze)',
        'eval'            => 'executes a string as code, and there is always another way',
        'unserialize'     => 'deserialising untrusted data can execute arbitrary code; use json_decode',
        'extract'         => 'creates variables from array keys, so the data chooses the variable names',
        'parse_str'       => 'without a second argument it writes straight into local scope',
        'create_function' => 'evaluates a string as a function body; removed in PHP 8.0 (spaze)',
        'dl'              => 'loads a shared extension at run time, letting untrusted code into the process (spaze)',
        'highlight_file'  => 'renders source, disclosing code and configuration (spaze)',
        'show_source'     => 'renders source, disclosing code and configuration (spaze)',
        'phpinfo'         => 'prints the environment including cookies and session ids (spaze)',
    ];

    /** Every expression: `eval` and the backtick operator are nodes of their own, not calls. */
    public function getNodeType(): string
    {
        return Expr::class;
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if ($node instanceof Eval_) {
            return [$this->error('eval', self::BANNED_FUNCTIONS['eval'])];
        }

        if ($node instanceof ShellExec) {
            return [$this->error('the backtick operator', self::BANNED_FUNCTIONS['system'])];
        }

        if (!$node instanceof FuncCall || !$node->name instanceof Name) {
            return [];
        }

        $functionName = $node->name->toLowerString();
        // A `Safe\` wrapper does what the function it wraps does.
        if (str_starts_with($functionName, self::SAFE_NAMESPACE)) {
            $functionName = substr($functionName, \strlen(self::SAFE_NAMESPACE));
        }

        $reason = self::BANNED_FUNCTIONS[$functionName] ?? null;
        if (null === $reason) {
            return [];
        }

        // parse_str is only dangerous without the second argument (output variable)
        if ('parse_str' === $functionName && \count($node->args) >= 2) {
            return [];
        }

        return [$this->error($functionName . '()', $reason)];
    }

    private function error(string $construct, string $reason): \PHPStan\Rules\IdentifierRuleError
    {
        return RuleErrorBuilder::message(
            \sprintf('%s is banned: %s. See docs/phpstan-rules/forbid-dangerous-functions.md.', $construct, $reason),
        )->identifier(self::IDENTIFIER)->build();
    }
}
