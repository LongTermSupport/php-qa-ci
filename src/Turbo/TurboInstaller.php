<?php

declare(strict_types=1);

namespace LTS\PHPQA\Turbo;

use LTS\PHPQA\Filesystem\TemporaryDirectory;
use LTS\PHPQA\Installer\InstallerOutput;
use LTS\PHPQA\Installer\InstallerOutputsInterface;
use LTS\PHPQA\PhpstanDocs\PhpstanDocsCatalogue;
use LTS\PHPQA\Pipeline\Config\EnvironmentReader;
use RuntimeException;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;
use UnexpectedValueException;

/**
 * Gives this host PHPStan's Turbo binary and its core, on the composer events that already carry
 * the PHAR tooling. The files are not committed: upstream builds a binary per OS, CPU, libc, PHP
 * minor version and thread safety, so each install fetches only the host's, from the
 * `turbo-ext/` of the phpstan/phpstan tag matching the shipped phpstan.phar. What is committed is
 * vendor-phar/turbo-ext.json, the SHA-256 of every file there, and a download whose digest differs
 * is refused.
 *
 * The files land at `vendor-phar/turbo-ext/<platform>/`, where phpstan.phar looks: it loads the
 * binary only with the platform's core beside it. A stamp beside the binary names the files and
 * digests they came from, so a phar update replaces them.
 *
 * An update regenerates the manifest from the tag, and is the maintainer path: it is gated on
 * phive being installed, the marker scripts/tool-install.bash uses for the PHAR rebuild, so a
 * consumer's `composer update` never rewrites a committed file.
 *
 * @api
 */
final readonly class TurboInstaller implements InstallerOutputsInterface
{
    /** Fetch the host's binary if it is missing or stale; the manifest is left as committed. */
    public const string MODE_INSTALL = 'install';

    /** The maintainer path: regenerate the manifest for the shipped phar, then install. */
    public const string MODE_UPDATE = 'update';

    /**
     * Read-only: say on stdout whether a binary is in place beside its core, and whether its stamp
     * vouches for it, as a failed install does. The Composer plugin and scripts/tool-install.bash
     * ask it when an install was killed before it could say so itself.
     */
    public const string MODE_STATE = 'state';

    /**
     * The state check's exit status when the host is one the manifest pins a build for and the
     * installed binary or core is missing or is not the pinned file; its output names which and
     * the command that refreshes it.
     */
    public const int EXIT_TURBO_NOT_CURRENT = 3;

    /** Where phpstan.phar looks for Turbo binaries, relative to the library root. */
    public const string TURBO_DIR = 'vendor-phar/turbo-ext';

    /** Beside the binary: the stamp of the files and digests it was installed from. */
    private const string STAMP_SUFFIX = '.source';

    /** The digest vendor-phar/turbo-ext.json pins and the stamp records, as hex. */
    private const string DIGEST_ALGORITHM = 'sha256';

    public function __construct(
        private TurboReleaseSourceInterface $source,
        private TurboPlatform $platform,
        private bool $maintainer,
        private OutputInterface $output,
        private OutputInterface $errors,
    ) {
    }

    /**
     * The binaries are untracked by design, one directory a host; the manifest is committed and only
     * the maintainer update regenerates it. The stamp and the staging directory sit inside the
     * binaries' directory.
     *
     * @internal
     */
    public static function outputs(): array
    {
        return [
            new InstallerOutput(self::TURBO_DIR, true, true),
            new InstallerOutput(TurboManifest::PATH, false, false),
        ];
    }

    /** @return int the process exit code */
    public static function main(string $libraryRoot, string $mode, ConsoleOutputInterface $output): int
    {
        return new self(
            GitHubTurboReleaseSource::overHttp($output->getErrorOutput()),
            // The PHP bin/qa runs PHPStan under, chosen as bin/qa chooses it.
            TurboPlatform::ofPhp(new EnvironmentReader(EnvironmentReader::fromProcess())->string('PHP_QA_CI_PHP_EXECUTABLE') ?? 'php'),
            null !== new ExecutableFinder()->find('phive'),
            $output,
            $output->getErrorOutput(),
        )->run($libraryRoot, $mode);
    }

    public function run(string $libraryRoot, string $mode): int
    {
        if (self::MODE_STATE === $mode) {
            $this->reportWhatPhpstanLoads($libraryRoot, $this->output);
            $problem = new TurboFreshness($this->platform)->problem($libraryRoot . '/' . \dirname(self::TURBO_DIR));
            if (null === $problem) {
                return 0;
            }

            $this->output->writeln($problem);

            return self::EXIT_TURBO_NOT_CURRENT;
        }

        try {
            $exitCode = $this->install($libraryRoot, $mode);
        } catch (Throwable $throwable) {
            // A step no catch covers (a stamp or phive.xml that cannot be read, a manifest that
            // cannot be written) is a failed install like any other, not a fatal error.
            $this->error('the Turbo install stopped: ' . $throwable->getMessage());
            $exitCode = 1;
        }

        if (0 !== $exitCode) {
            $this->reportWhatPhpstanLoads($libraryRoot, $this->errors);
        }

        return $exitCode;
    }

    /**
     * A failure can leave a binary beside its core: an earlier pair it never reached, the pair it
     * placed before the stamp, or the stamped pair it was cleaning up after. phpstan.phar loads
     * such a binary, stamped or not. What is on disk decides what is said, since a failure can
     * come at any step: a pair whose files match the stamp beside them is one an install verified,
     * and any other pair is one nothing vouches for.
     */
    private function reportWhatPhpstanLoads(string $libraryRoot, OutputInterface $to): void
    {
        $binaryPath = $this->platform->binaryPath();
        $corePath   = $this->platform->corePath();
        $turboDir   = $libraryRoot . '/' . self::TURBO_DIR . '/';
        if (null === $binaryPath || null === $corePath || !is_file($turboDir . $binaryPath) || !is_file($turboDir . $corePath)) {
            $to->writeln('No Turbo binary is in place beside its core, so PHPStan runs without Turbo until an install succeeds.');

            return;
        }

        $binary     = self::TURBO_DIR . '/' . $binaryPath;
        $unreadable = '';

        try {
            if ($this->matchesItsStamp($turboDir, $binaryPath, $corePath)) {
                // The stamp records paths and digests, not a release: a pair an earlier release installed
                // matches its stamp too, and the phar activates it only on an extension version match.
                $to->writeln(\sprintf(
                    '%s and its core match the SHA-256 digests in %s, which an install writes only once it has verified and placed them; phpstan.phar loads the binary, and activates it when its extension version is the one the phar expects.',
                    $binary,
                    $binary . self::STAMP_SUFFIX,
                ));

                return;
            }
        } catch (Throwable $throwable) {
            $unreadable = ' The pair could not be checked against its stamp: ' . $throwable->getMessage() . '.';
        }

        $to->writeln(\sprintf('WARNING: phpstan.phar may still load %s, which is still beside its core, though this install could not vouch for it. Delete it to run PHPStan without Turbo.', $binary) . $unreadable);
    }

    /** Whether the binary and core are the files the stamp beside the binary records, digest for digest. */
    private function matchesItsStamp(string $turboDir, string $binaryPath, string $corePath): bool
    {
        // In the order an install stamps them: the core first.
        $onDisk = TurboInstallDecider::stamp([
            $corePath   => \Safe\hash_file(self::DIGEST_ALGORITHM, $turboDir . $corePath),
            $binaryPath => \Safe\hash_file(self::DIGEST_ALGORITHM, $turboDir . $binaryPath),
        ]);

        $stamp = $turboDir . $binaryPath . self::STAMP_SUFFIX;

        return is_file($stamp) && $onDisk === trim($this->readStamp($stamp));
    }

    /**
     * The stamp's contents. A read that fails once the file is open makes file_get_contents()
     * return what it read, nothing, with only a notice; here it throws, naming the stamp and why.
     */
    private function readStamp(string $path): string
    {
        set_error_handler(static function (int $level, string $message) use ($path): never {
            throw new RuntimeException(\sprintf('%s: %s', $path, $message), $level);
        });

        try {
            return \Safe\file_get_contents($path);
        } finally {
            restore_error_handler();
        }
    }

    private function install(string $libraryRoot, string $mode): int
    {
        $pharVersion  = new PhpstanDocsCatalogue($libraryRoot)->installedPhpstanVersion();
        $manifestPath = $libraryRoot . '/' . TurboManifest::PATH;

        if (self::MODE_UPDATE === $mode && $this->maintainer && null !== $pharVersion && !$this->refreshManifest($manifestPath, $pharVersion)) {
            return 1;
        }

        try {
            $manifest = is_file($manifestPath) ? TurboManifest::fromJson(\Safe\file_get_contents($manifestPath)) : null;
        } catch (Throwable $throwable) {
            $this->error($throwable->getMessage() . '. Restore it from git, or run scripts/tool-install.bash update.');

            return 1;
        }

        $turboDir = $libraryRoot . '/' . self::TURBO_DIR . '/';
        $relative = $this->platform->binaryPath();
        $binary   = null === $relative ? null : $turboDir . $relative;
        $core     = $this->platform->corePath();
        $decision = new TurboInstallDecider()->decide($manifest, $pharVersion, $this->platform, $this->installedStamp($binary, null === $core ? null : $turboDir . $core));

        return match ($decision->action) {
            TurboActionEnum::Ready       => $this->reportReady($decision->message, $mode),
            TurboActionEnum::Unsupported => $this->reportUnsupported($decision->message),
            TurboActionEnum::Broken      => $this->reportBroken($decision->message),
            TurboActionEnum::Fetch       => $this->fetch($turboDir, (string)$relative, (string)$pharVersion, $decision->files, $decision->message),
        };
    }

    /** False when the tag cannot give a manifest; a tag that cannot be read keeps the manifest. */
    private function refreshManifest(string $manifestPath, string $pharVersion): bool
    {
        $json = $this->source->tree($pharVersion);
        if (null === $json) {
            $this->errors->writeln(\sprintf('WARNING: could not read the phpstan/phpstan %s tree; %s left as it is.', $pharVersion, TurboManifest::PATH));

            return true;
        }

        try {
            $paths = TurboManifest::pathsInRepositoryTree($json);
        } catch (UnexpectedValueException $unexpectedValueException) {
            $this->error($unexpectedValueException->getMessage() . '.');

            return false;
        }

        /** @var array<array-key, string> $files */
        $files = [];
        foreach ($paths as $path) {
            $bytes = $this->source->file($pharVersion, $path);
            if (null === $bytes) {
                $this->errors->writeln(\sprintf('WARNING: could not download turbo-ext/%s; %s left as it is.', $path, TurboManifest::PATH));

                return true;
            }

            $files[$path] = hash(self::DIGEST_ALGORITHM, $bytes);
        }

        $json = new TurboManifest($pharVersion, $files)->toJson();
        if (is_file($manifestPath) && \Safe\file_get_contents($manifestPath) === $json) {
            return true;
        }

        \Safe\file_put_contents($manifestPath, $json);
        $this->output->writeln(\sprintf('IMPORTANT: %s now pins the PHPStan Turbo %s binaries. Commit %s.', TurboManifest::PATH, $pharVersion, TurboManifest::PATH));

        return true;
    }

    private function installedStamp(?string $binary, ?string $core): ?string
    {
        if (null === $binary || null === $core || !is_file($binary) || !is_file($core) || !is_file($binary . self::STAMP_SUFFIX)) {
            return null;
        }

        return trim(\Safe\file_get_contents($binary . self::STAMP_SUFFIX));
    }

    private function reportReady(string $message, string $mode): int
    {
        // An install that is simply fine says nothing: it runs on every `composer install` in
        // every consuming project.
        if (self::MODE_UPDATE === $mode) {
            $this->output->writeln($message);
        }

        return 0;
    }

    private function reportUnsupported(string $message): int
    {
        $this->output->writeln($message);

        return 0;
    }

    private function reportBroken(string $message): int
    {
        $this->error($message . '.');

        return 1;
    }

    /**
     * @param string                   $turboDir slash-terminated directory phpstan.phar looks in
     * @param string                   $binary   the binary's path under it; the stamp goes beside it
     * @param array<array-key, string> $files    path under it => SHA-256, in the order to place them
     */
    private function fetch(string $turboDir, string $binary, string $version, array $files, string $message): int
    {
        $this->output->writeln($message);

        $staging = null;

        try {
            // phpstan.phar loads any binary it finds beside a core, stamped or not, and the stamp
            // does not vouch for this one; it goes first, so a fetch that stops leaves none to load.
            // A running PHPStan keeps the unlinked file mapped.
            foreach ([$turboDir . $binary, $turboDir . $binary . self::STAMP_SUFFIX] as $unvouched) {
                if (is_file($unvouched)) {
                    \Safe\unlink($unvouched);
                }
            }

            // Everything is downloaded and verified before anything is placed: a binary without its
            // core is a file PHPStan refuses to load, and one half of a pair is never left behind.
            /** @var array<array-key, string> $downloads */
            $downloads = [];
            foreach ($files as $key => $digest) {
                $path  = (string)$key;
                $bytes = $this->source->file($version, $path);
                if (null === $bytes) {
                    // Not fatal: no binary is left to load, and the next install tries again.
                    $this->errors->writeln(\sprintf('WARNING: could not download turbo-ext/%s; PHPStan runs without Turbo until the next composer install.', $path));

                    return 0;
                }

                $actual = hash(self::DIGEST_ALGORITHM, $bytes);
                if (!hash_equals($digest, $actual)) {
                    $this->error(\sprintf('turbo-ext/%s has SHA-256 %s, but %s pins %s. Nothing was installed.', $path, $actual, TurboManifest::PATH, $digest));

                    return 1;
                }

                $downloads[$path] = $bytes;
            }

            // Staged beside the binary: a running PHPStan has the old files mapped, and only a
            // same-filesystem rename replaces one without rewriting the pages under that process.
            $staging = TemporaryDirectory::besides($turboDir . $binary, '.phpqa-turbo');
            foreach ($staging->unremovedLeftovers as $leftover => $why) {
                $this->errors->writeln(\sprintf('WARNING: could not remove %s, a staging directory a killed install left: %s', $leftover, $why));
            }

            foreach ($downloads as $key => $bytes) {
                $path   = (string)$key;
                $staged = $staging->path . '/' . basename($path);
                \Safe\file_put_contents($staged, $bytes);
                // A fresh file's mode follows the umask; a shared library nobody else may rewrite is 0644.
                \Safe\chmod($staged, 0o644);
                \Safe\rename($staged, $turboDir . $path);
            }

            \Safe\file_put_contents($turboDir . $binary . self::STAMP_SUFFIX, TurboInstallDecider::stamp($files) . "\n");
        } catch (Throwable $throwable) {
            $staging?->remove();
            $this->error(\sprintf('could not install the Turbo files: %s', $throwable->getMessage()));

            return 1;
        }

        $staging->remove();

        return 0;
    }

    private function error(string $message): void
    {
        $this->errors->writeln('ERROR: ' . $message);
    }
}
