<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane\Phpstan;

use LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto;
use LTS\PHPQA\Pipeline\Tool\ToolContext;
use LTS\PHPQA\Turbo\TurboManifest;
use LTS\PHPQA\Turbo\TurboPlatform;
use LTS\PHPQA\Turbo\TurboStatus;
use RuntimeException;
use Safe\Exceptions\SafeExceptionInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

/**
 * Asks the shipped phpstan.phar whether it runs with Turbo, through `diagnose`, invoked as the
 * lane invokes `analyse`: Xdebug off, the memory limit, the lane's wrapper config. The answer is
 * judged against the committed manifest: a host it pins a build for is one where Turbo should be
 * running, so its absence there is a fault rather than the expected fallback. A `-p` run reuses
 * the last diagnose while nothing Turbo's verdict rests on has changed (PhpstanSetupCache); the
 * manifest is read afresh every time.
 *
 * @internal
 */
final readonly class DiagnoseTurboProbe implements TurboProbeInterface
{
    /** The phar diagnose is asked of, under the PHAR directory. */
    private const string PHAR = '/phpstan.phar';

    /** Far beyond a diagnose that is working; the report is information, so it never holds the lane for long. */
    private const float TIMEOUT_SECONDS = 120.0;

    /** null asks the PHP that runs PHPStan. */
    public function __construct(private ?TurboPlatform $platform = null)
    {
    }

    public function status(ToolContext $context, string $wrapperNeon): TurboStatus
    {
        $output = new PhpstanSetupCache()->diagnose($context, $wrapperNeon, fn (): ?string => $this->diagnose($context, $wrapperNeon));

        try {
            $shipped = $this->shippedForHost($context->config->paths->pharDir, $context->config->phpBinPath);
        } catch (RuntimeException|SafeExceptionInterface $unanswerable) {
            $context->writeln('PHPStan Turbo: cannot tell whether a build is shipped for this host: ' . $unanswerable->getMessage());
            $shipped = null;
        }

        return TurboStatus::fromDiagnose(null === $output ? '' : $output, $shipped);
    }

    /** What diagnose printed, or null when it failed: a failed run's lines are not its report. */
    private function diagnose(ToolContext $context, string $wrapperNeon): ?string
    {
        $paths  = $context->config->paths;
        $spec   = $context->php->specWithoutXdebug(
            $paths->pharDir . self::PHAR,
            ['diagnose', '--no-interaction', '-c', $wrapperNeon],
            $paths->projectRoot,
            streamOutput: false,
        );

        try {
            $result = $context->processes->run(new ProcessSpecDto(
                $spec->command,
                $spec->cwd,
                $spec->env,
                self::TIMEOUT_SECONDS,
                streamOutput: false,
                callerHandlesTimeout: true,
            ));
        } catch (ProcessTimedOutException $processTimedOutException) {
            $context->writeln(\sprintf(
                'PHPStan Turbo: diagnose did not answer within %d seconds (%s)',
                self::TIMEOUT_SECONDS,
                $processTimedOutException->getMessage(),
            ));

            return null;
        }

        return $result->succeeded() ? $result->output : null;
    }

    private function shippedForHost(string $pharDir, string $phpBinPath): bool
    {
        $manifest = TurboManifest::fromJson(\Safe\file_get_contents($pharDir . '/' . basename(TurboManifest::PATH)));

        return $manifest->pinsBuildFor($this->platform ?? TurboPlatform::ofPhp($phpBinPath));
    }
}
