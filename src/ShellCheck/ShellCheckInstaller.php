<?php

declare(strict_types=1);

namespace LTS\PHPQA\ShellCheck;

use Closure;
use LTS\PHPQA\Filesystem\TemporaryDirectory;
use LTS\PHPQA\Installer\InstallerOutput;
use LTS\PHPQA\Installer\InstallerOutputsInterface;
use LTS\PHPQA\Pipeline\Config\ShellCheckBinary;
use PharData;
use RuntimeException;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

/**
 * Keeps the vendored ShellCheck in step with upstream, on the composer events
 * that already carry the PHAR tooling. This is PHP rather than Bash because it
 * is real scripting — a release lookup, an archive to unpack, a decision with
 * several branches — and because the branches are then testable
 * (see InstallDecider).
 *
 * Nothing is shelled out: the release is fetched over HTTP and unpacked with
 * PharData, which reads the `.tar.gz` asset. (PharData is exempt from
 * phar.readonly, which only governs executable phars.)
 *
 * An update is the maintainer path and is gated on phive being installed, the
 * same marker scripts/tool-install.bash uses for the PHAR rebuild: a
 * consumer's `composer update` must never reach out to GitHub or rewrite a
 * committed artefact.
 *
 * @api
 */
final readonly class ShellCheckInstaller implements InstallerOutputsInterface
{
    /** Verify only: the binary is committed, so a composer install never downloads. */
    public const string MODE_INSTALL = 'install';

    /** The maintainer path, and the only place the pin ever moves. */
    public const string MODE_UPDATE = 'update';

    /** Where the newest release tag is read from. */
    private const string RELEASE_API = 'https://api.github.com/repos/koalaman/shellcheck/releases/latest';

    /** The gzip asset rather than the smaller xz one: PharData reads gzip, so nothing is shelled out. */
    private const string DOWNLOAD_URL = 'https://github.com/koalaman/shellcheck/releases/download/%1$s/shellcheck-%1$s.%2$s.tar.gz';

    /** GitHub rejects an API request with no User-Agent. */
    private const string USER_AGENT = 'php-qa-ci';

    /** Long enough for a 3.7 MB asset on a slow runner, short enough not to hang a composer event. */
    private const int TIMEOUT_SECONDS = 60;

    /** What an update's staging directory beside the binary is named from; a random suffix follows. */
    private const string STAGING_PREFIX = '.phpqa-shellcheck';

    /** A suffix of the length TemporaryDirectory::besides() adds, to show what a staging directory is called. */
    private const string STAGING_SAMPLE_SUFFIX = '0123456789abcdef';

    /**
     * @param Closure(string, string...): string $fetch      the body at a URL, given the request headers; throws when the request fails
     * @param bool                               $maintainer whether this is a maintainer build, the only kind an update changes
     */
    public function __construct(
        private OutputInterface $output,
        private OutputInterface $errors,
        private Closure $fetch,
        private bool $maintainer,
    ) {
    }

    /**
     * Every committed build and the pin are tracked; an update stages beside the binaries.
     *
     * @internal
     */
    public static function outputs(): array
    {
        $directory = \dirname(ShellCheckBinary::RELATIVE_PATH);
        $outputs   = [];
        foreach (ShellCheckBinary::ARCHITECTURES as $architecture) {
            $outputs[] = new InstallerOutput(ltrim(ShellCheckBinary::pathFor('', $architecture), '/'), false, false);
        }

        return [
            ...$outputs,
            new InstallerOutput(ShellCheckBinary::VERSION_FILE, false, false),
            new InstallerOutput($directory . '/' . self::STAGING_PREFIX . self::STAGING_SAMPLE_SUFFIX, true, true),
        ];
    }

    /** @return int the process exit code */
    public static function main(string $libraryRoot, string $mode, ConsoleOutputInterface $output): int
    {
        return new self(
            $output,
            $output->getErrorOutput(),
            self::httpGet(...),
            null !== new ExecutableFinder()->find('phive'),
        )->run($libraryRoot, $mode);
    }

    public function run(string $libraryRoot, string $mode): int
    {
        $pinned  = ShellCheckBinary::pinnedVersion($libraryRoot);
        $missing = self::missingBuilds($libraryRoot);
        $present = [] === $missing;
        $decider = new InstallDecider();

        if (self::MODE_UPDATE === $mode && !$this->maintainer) {
            $this->write('ShellCheck left as committed — skipping update (not a maintainer build).');

            return 0;
        }

        $decision = self::MODE_UPDATE === $mode
            ? $decider->forUpdate($present, $pinned, $this->latestVersion())
            : $decider->forInstall($present, $pinned);

        return match ($decision->action) {
            InstallActionEnum::Ready  => $this->reportReady($decision->message, $mode),
            InstallActionEnum::Broken => $this->reportBroken($decision->message, $libraryRoot, $pinned, $missing),
            InstallActionEnum::Fetch  => $this->fetch($libraryRoot, (string)$decision->version, $decision->message),
        };
    }

    private function reportReady(string $message, string $mode): int
    {
        // An install that is simply fine says nothing: it runs on every
        // `composer install` in every consuming project.
        if (self::MODE_UPDATE === $mode) {
            $this->write($message);
        }

        return 0;
    }

    /** @param list<string> $missing the architectures whose committed build is not on disk */
    private function reportBroken(string $message, string $libraryRoot, ?string $pinned, array $missing): int
    {
        // With every build present, what is missing is the pin, and the builds are named so the
        // reader sees what the pin belongs to.
        $named = [] === $missing ? ShellCheckBinary::ARCHITECTURES : $missing;

        $this->error('ERROR: ' . $message . '.');
        foreach ($named as $architecture) {
            $this->error(\sprintf('Expected: %s (%s)', ShellCheckBinary::pathFor($libraryRoot, $architecture), $architecture));
        }

        $this->error('This indicates a corrupted or incomplete checkout. Re-clone, or restore it with:');
        if (null === $pinned) {
            $this->error('  scripts/tool-install.bash update   (re-pins to the newest release)');

            return 1;
        }

        foreach ($named as $architecture) {
            $this->error('  ' . ShellCheckBinary::fetchCommand($libraryRoot, $pinned, $architecture));
        }

        return 1;
    }

    /** @return list<string> the architectures whose committed build is not on disk */
    private static function missingBuilds(string $libraryRoot): array
    {
        return array_values(array_filter(
            ShellCheckBinary::ARCHITECTURES,
            static fn (string $architecture): bool => !is_file(ShellCheckBinary::pathFor($libraryRoot, $architecture)),
        ));
    }

    private function fetch(string $libraryRoot, string $version, string $message): int
    {
        $this->write($message);

        // Staged beside the binaries, so each rename swaps the inode: a ShellCheck running an old
        // binary keeps it, and an interrupted update never leaves a partial one in its place.
        // Every build is downloaded and unpacked before any is renamed, so a failed download
        // leaves the committed builds and the pin as they were, all of one release.
        $staging = null;

        try {
            $staging = TemporaryDirectory::besides(ShellCheckBinary::path($libraryRoot), self::STAGING_PREFIX);
            foreach ($staging->unremovedLeftovers as $leftover => $why) {
                $this->error(\sprintf('WARNING: could not remove %s, a staging directory a killed update left: %s', $leftover, $why));
            }

            $staged = [];
            foreach (ShellCheckBinary::ARCHITECTURES as $architecture) {
                $staged[$architecture] = $this->stage($staging->path . '/' . $architecture, $version, $architecture);
            }

            foreach ($staged as $architecture => $build) {
                \Safe\rename($build, ShellCheckBinary::pathFor($libraryRoot, $architecture));
            }

            \Safe\file_put_contents($libraryRoot . '/' . ShellCheckBinary::VERSION_FILE, $version . "\n");
        } catch (Throwable $throwable) {
            $staging?->remove();
            $this->error('ERROR: could not install ShellCheck ' . $version . ': ' . $throwable->getMessage());

            return 1;
        }

        $staging->remove();
        $this->write(\sprintf(
            'IMPORTANT: ShellCheck is tracked in git. Commit %s and %s.',
            implode(', ', array_map(
                static fn (string $architecture): string => ltrim(ShellCheckBinary::pathFor('', $architecture), '/'),
                ShellCheckBinary::ARCHITECTURES,
            )),
            ShellCheckBinary::VERSION_FILE,
        ));

        return 0;
    }

    /** Download and unpack one architecture's release asset into $directory; the executable build's path. */
    private function stage(string $directory, string $version, string $architecture): string
    {
        \Safe\mkdir($directory);
        $archive = $directory . '/shellcheck.tar.gz';
        $this->download(\sprintf(self::DOWNLOAD_URL, $version, $architecture), $archive);

        $entry = \sprintf('shellcheck-%s/shellcheck', $version);
        new PharData($archive)->extractTo($directory, $entry, true);

        $build = $directory . '/' . $entry;
        \Safe\chmod($build, 0o755);

        return $build;
    }

    /** The newest published release tag, or null when GitHub cannot be asked. */
    private function latestVersion(): ?string
    {
        $body = $this->get(self::RELEASE_API);
        if (null === $body) {
            return null;
        }

        try {
            $release = \Safe\json_decode($body, true);
        } catch (Throwable $throwable) {
            $this->error('Note: the GitHub release API returned something unreadable: ' . $throwable->getMessage());

            return null;
        }

        if (!\is_array($release)) {
            return null;
        }

        $tag = $release['tag_name'] ?? null;

        return \is_string($tag) && '' !== $tag ? $tag : null;
    }

    private function download(string $url, string $destination): void
    {
        $body = $this->get($url);
        if (null === $body) {
            throw new RuntimeException('download failed: ' . $url);
        }

        \Safe\file_put_contents($destination, $body);
    }

    /** The response body, or null when the request failed for any reason. */
    private function get(string $url): ?string
    {
        $headers = ['User-Agent: ' . self::USER_AGENT, 'Accept: application/vnd.github+json'];
        $token   = getenv('GITHUB_AUTH_TOKEN');
        if (\is_string($token) && '' !== $token) {
            // Unauthenticated release lookups are 60 an hour, which a handful
            // of runs exhausts.
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        try {
            return ($this->fetch)($url, ...$headers);
        } catch (Throwable $throwable) {
            // Not fatal on its own: the caller decides, and for a release
            // lookup the answer is to leave the pin alone. The cause is still
            // worth printing, or a rate limit looks like an empty release list.
            $this->error('Note: could not fetch ' . $url . ': ' . $throwable->getMessage());

            return null;
        }
    }

    /** The body at a URL, fetched over HTTP with the request headers given. */
    private static function httpGet(string $url, string ...$headers): string
    {
        $context = stream_context_create([
            'http' => [
                'header'        => implode("\r\n", $headers),
                'timeout'       => self::TIMEOUT_SECONDS,
                'ignore_errors' => false,
            ],
        ]);

        return \Safe\file_get_contents($url, false, $context);
    }

    private function write(string $line): void
    {
        $this->output->writeln($line, OutputInterface::OUTPUT_RAW);
    }

    private function error(string $line): void
    {
        $this->errors->writeln($line, OutputInterface::OUTPUT_RAW);
    }
}
