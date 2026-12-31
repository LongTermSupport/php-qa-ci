<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Process\Dto;

/**
 * Everything needed to run one external command.
 *
 * `$timeout` is in seconds; every command is bounded unless a caller passes
 * null, which means no limit. A caller that has its own answer for a command
 * that ran out of time sets `$callerHandlesTimeout`, and gets Symfony's
 * ProcessTimedOutException instead of a crashed lane. `$streamOutput` echoes the
 * output as it arrives, in addition to capturing it. `$lowPriority` runs the
 * process tree at the lowest CPU priority, which mutation testing uses so it
 * yields to everything else on the host.
 *
 * @api
 */
final readonly class ProcessSpecDto
{
    /** The limit a command gets when its caller names none: far beyond a tool that is working. */
    public const float DEFAULT_TIMEOUT_SECONDS = 3600.0;

    /** The limit for a run of the project's test suite, mutation testing included. */
    public const float TEST_SUITE_TIMEOUT_SECONDS = 21600.0;

    /**
     * @param list<string>          $command the argv, never a shell string
     * @param array<string, string> $env     variables added to the inherited environment
     */
    public function __construct(
        public array $command,
        public string $cwd,
        public array $env = [],
        public ?float $timeout = self::DEFAULT_TIMEOUT_SECONDS,
        public bool $streamOutput = true,
        public bool $lowPriority = false,
        public bool $callerHandlesTimeout = false,
    ) {
    }

    /** The command as a human would type it, for logs. */
    public function commandLine(): string
    {
        return implode(' ', array_map(
            static fn (string $arg): string => 1 === \Safe\preg_match('/^[A-Za-z0-9_\-.\/=:,+@%]+$/', $arg) ? $arg : escapeshellarg($arg),
            $this->command,
        ));
    }
}
