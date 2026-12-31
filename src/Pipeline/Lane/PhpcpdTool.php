<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane;

use LTS\PHPQA\PHPStan\Rules\RuleIdentifierInterface;
use LTS\PHPQA\Pipeline\Config\IgnoredPaths;
use LTS\PHPQA\Pipeline\Tool\Dto\ToolResultDto;
use LTS\PHPQA\Pipeline\Tool\ToolContext;
use LTS\PHPQA\Pipeline\Tool\ToolInterface;

/**
 * Copy/paste detection over the checked paths, less the ignored paths, via
 * the shipped vendor-phar/phpcpd.phar, after the gate has passed.
 * Informational by design: duplication is a judgement call, not a defect, and
 * a lane that failed on it would be turned off within a week.
 *
 * phpcpd returns 1 both for "found clones" and for its own errors, so neither
 * can fail the run; anything outside 0 and 1 is a genuine crash and is
 * reported as one, which still does not fail the pipeline here.
 *
 * @internal
 */
final readonly class PhpcpdTool implements ToolInterface
{
    public const string IDENTIFIER = RuleIdentifierInterface::PREFIX . '.phpcpd';

    public const string LOG_FILE = 'phpcpd.json';

    private const string PHAR = 'phpcpd.phar';

    private const int EXIT_CLONES_OR_ERROR = 1;

    private const float TIMEOUT_SECONDS = 900.0;

    public function name(): string
    {
        return 'phpcpd';
    }

    public function identifier(): string
    {
        return self::IDENTIFIER;
    }

    public function run(ToolContext $context): ToolResultDto
    {
        $paths  = $context->config->paths;
        $logDir = $context->logDir($this->name());
        // phpcpd reads the whole project, not only the paths it is given, and waits for ever on a named pipe.
        $result = $context->php->withoutXdebug(
            $paths->pharDir . '/' . self::PHAR,
            ['--log-json=' . $logDir . '/' . self::LOG_FILE, ...$this->excludes($context), ...$context->config->pathsToCheck],
            $paths->projectRoot,
            timeout: self::TIMEOUT_SECONDS,
        );

        if ($result->exitCode > self::EXIT_CLONES_OR_ERROR) {
            $context->writeln(\sprintf('phpcpd could not run (%s) — informational lane, not failing the run.', $result->describeExit()));
        }

        return ToolResultDto::passed();
    }

    /**
     * One --exclude per ignored path. phpcpd drops a file whose path CONTAINS
     * an exclude, and prunes a directory the same way, so a directory goes in
     * with its trailing slash: without it `tests/assets` would also drop
     * `tests/assetsExtra`.
     *
     * @return list<string>
     */
    private function excludes(ToolContext $context): array
    {
        $args = [];
        foreach (IgnoredPaths::of($context->config)->absolute as $ignored) {
            $args[] = '--exclude';
            $args[] = is_dir($ignored) ? $ignored . '/' : $ignored;
        }

        return $args;
    }
}
