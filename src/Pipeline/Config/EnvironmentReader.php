<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Config;

use LTS\PHPQA\Pipeline\Cli\Exception\UsageException;

/**
 * Typed access to the environment variables that configure a run. The names
 * are the CI-facing contract and are kept from the Bash pipeline.
 *
 * @internal
 */
final readonly class EnvironmentReader
{
    /** CI systems give these values of their own. */
    private const array SET_BY_OTHERS = ['CI', 'GITHUB_ACTIONS'];

    /** @param array<string, string> $env */
    public function __construct(private array $env)
    {
    }

    /** @return array<string, string> */
    public static function fromProcess(): array
    {
        return getenv();
    }

    public function string(string $name): ?string
    {
        $value = $this->env[$name] ?? null;
        if (null === $value || '' === $value) {
            return null;
        }

        return $value;
    }

    /** A "1"/"true" is true, a "0"/"false" is false, absent is the default; see boolOrNull(). */
    public function bool(string $name, bool $default): bool
    {
        return $this->boolOrNull($name) ?? $default;
    }

    /**
     * A "1"/"true" is true, a "0"/"false" is false, absent is null. Anything else is refused,
     * except in a variable another system sets, where it reads as absent.
     */
    public function boolOrNull(string $name): ?bool
    {
        $value = $this->string($name);
        if (null === $value) {
            return null;
        }

        return match (strtolower($value)) {
            '1', 'true'  => true,
            '0', 'false' => false,
            default      => \in_array($name, self::SET_BY_OTHERS, true) ? null : $this->refuse($name, $value, '1, true, 0 or false'),
        };
    }

    /** A whole number, or null when the variable is absent or is not one. */
    public function intOrNull(string $name): ?int
    {
        $value = $this->string($name);
        if (null === $value || 1 !== \Safe\preg_match('/^\d+$/', $value)) {
            return null;
        }

        return (int)$value;
    }

    /** The whole number, or the default when absent. Anything else is refused. */
    public function int(string $name, int $default): int
    {
        return $this->optionalInt($name) ?? $default;
    }

    /** The whole number, or null when absent. Anything else is refused. */
    public function optionalInt(string $name): ?int
    {
        $value = $this->string($name);
        if (null === $value) {
            return null;
        }

        return $this->intOrNull($name) ?? $this->refuse($name, $value, 'a whole number');
    }

    /**
     * Non-interactive mode: an explicit CI=true, a Claude Code session, or no
     * TTY on stdin/stdout.
     */
    public function isCi(bool $stdinIsTty, bool $stdoutIsTty): bool
    {
        if ($this->bool('CI', false)) {
            return true;
        }

        if ('1' === $this->string('CLAUDECODE')) {
            return true;
        }

        return !$stdinIsTty || !$stdoutIsTty;
    }

    /**
     * Read-only (verification) mode is orthogonal to CI: an explicit
     * QA_READONLY wins, else GitHub Actions is read-only, else writable.
     */
    public function isReadOnly(): bool
    {
        $explicit = $this->boolOrNull('QA_READONLY');
        if (null !== $explicit) {
            return $explicit;
        }

        return $this->bool('GITHUB_ACTIONS', false);
    }

    /** Aggregate mode is on for a read-only run unless QA_FAIL_FAST=1 forces fail-fast. */
    public function isAggregate(bool $readOnly): bool
    {
        return $readOnly && !$this->bool('QA_FAIL_FAST', false);
    }

    /** A setting read as its default is a value nobody chose. */
    private function refuse(string $name, string $value, string $expected): never
    {
        throw UsageException::plain(\sprintf("\nERROR:\n%s=\"%s\" is not %s\n", $name, $value, $expected));
    }
}
