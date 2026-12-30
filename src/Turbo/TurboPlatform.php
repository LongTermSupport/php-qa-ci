<?php

declare(strict_types=1);

namespace LTS\PHPQA\Turbo;

use RuntimeException;
use Safe\Exceptions\FilesystemException;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * The axes that pick PHPStan's Turbo binary for a host: operating system, CPU, C library, PHP
 * minor version, thread safety and debug build. It names the paths under `turbo-ext/` where phpstan.phar looks
 * for the host's binary and its core, as upstream spells them. A host upstream builds nothing for (Windows, an Intel Mac, an unknown CPU or libc) is
 * unsupported: PHPStan runs there without Turbo. So is a debug PHP, on which the phar loads no extension.
 *
 * @internal
 */
final readonly class TurboPlatform
{
    /** PHP_OS_FAMILY on Linux. */
    private const string LINUX = 'Linux';

    /** PHP_OS_FAMILY on macOS. */
    private const string DARWIN = 'Darwin';

    /** Upstream's name for 64-bit Intel and AMD CPUs. */
    private const string X86_64 = 'x86_64';

    /** Upstream's name for 64-bit ARM CPUs. */
    private const string ARM64 = 'arm64';

    /** CPU names as `php_uname('m')` reports them, mapped to upstream's. */
    private const array MACHINES = ['x86_64' => self::X86_64, 'amd64' => self::X86_64, 'aarch64' => self::ARM64, 'arm64' => self::ARM64];

    /** The libc spellings PHPStan uses in the directory name. */
    private const array LINUX_LIBCS = ['gnu', 'musl'];

    /** The core every binary of a platform loads, in the binary's own directory. */
    private const string CORE_FILE = 'phpstan_turbo_core.so';

    /** The libraries mapped into this process, its loader among them. */
    private const string SELF_MAPS = '/proc/self/maps';

    /** How musl's loader appears in the maps; glibc's is ld-linux. */
    private const string MUSL_LOADER = '/ld-musl-';

    /** Present on Alpine, whose PHP packages are built against musl. */
    private const string ALPINE_RELEASE = '/etc/alpine-release';

    /** What a PHP asked about itself runs: the values fromRuntime() reads, as JSON. */
    private const string PROBE = '$maps=is_readable("/proc/self/maps")?file_get_contents("/proc/self/maps"):false;'
        . 'echo json_encode(["os"=>PHP_OS_FAMILY,"machine"=>php_uname("m"),'
        . '"musl"=>$maps===false?null:str_contains($maps,"/ld-musl-"),"alpine"=>is_file("/etc/alpine-release"),'
        . '"minor"=>PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION,"zts"=>(bool)PHP_ZTS,"debug"=>(bool)PHP_DEBUG]);';

    /** Seconds a PHP may take to describe itself. */
    private const float PROBE_TIMEOUT = 30.0;

    /**
     * @param string $os       PHP_OS_FAMILY
     * @param string $machine  php_uname('m')
     * @param string $libc     'gnu' or 'musl' on Linux, '' elsewhere
     * @param string $phpMinor e.g. '8.5'
     */
    public function __construct(
        private string $os,
        private string $machine,
        private string $libc,
        private string $phpMinor,
        private bool $zts,
        private bool $debug = false,
    ) {
    }

    /**
     * The running PHP's platform, from its own maps; the paths are a test's to replace.
     */
    public static function fromRuntime(string $selfMaps = self::SELF_MAPS, string $alpineRelease = self::ALPINE_RELEASE): self
    {
        // phpstan.phar treats a maps file it cannot read as absent, whatever the access check said.
        $maps = null;
        if (is_readable($selfMaps)) {
            try {
                $maps = @\Safe\file_get_contents($selfMaps);
            } catch (FilesystemException $unopenable) {
                unset($unopenable);
            }
        }

        return self::fromProcess(\PHP_OS_FAMILY, php_uname('m'), $maps, is_file($alpineRelease));
    }

    /**
     * The platform of the PHP at $phpBinary, asked of that PHP: it is the one that loads the
     * extension when it runs PHPStan, and it need not be this one. Where it fails or says
     * something else, PHPStan does not run under it either, and the running PHP's platform stands.
     *
     * @throws RuntimeException when a signal kills it or it hangs, which is not an answer to pass over
     */
    public static function ofPhp(string $phpBinary): self
    {
        $process = new Process([$phpBinary, '-d', 'display_errors=stderr', '-r', self::PROBE], timeout: self::PROBE_TIMEOUT);
        try {
            $process->run();
        } catch (ProcessSignaledException $signaled) {
            throw new RuntimeException(\sprintf(
                '%s was killed by signal %d while being asked for its platform',
                $phpBinary,
                $signaled->getSignal(),
            ), 0, $signaled);
        } catch (ProcessTimedOutException $timedOut) {
            throw new RuntimeException($phpBinary . ' did not answer when asked for its platform', 0, $timedOut);
        }

        $said = $process->getOutput();
        if (!$process->isSuccessful() || !json_validate($said)) {
            return self::fromRuntime();
        }

        $php = \Safe\json_decode($said, true);
        if (!\is_array($php) || !\is_string($php['os'] ?? null) || !\is_string($php['machine'] ?? null) || !\is_string($php['minor'] ?? null)) {
            return self::fromRuntime();
        }

        $libc = '';
        if (self::LINUX === $php['os']) {
            $libc = true === ($php['musl'] ?? $php['alpine'] ?? null) ? 'musl' : 'gnu';
        }

        return new self($php['os'], $php['machine'], $libc, $php['minor'], true === ($php['zts'] ?? null), true === ($php['debug'] ?? null));
    }

    /**
     * The running PHP's platform, its libc decided as phpstan.phar's TurboExtensionSelector
     * decides it: musl when musl's loader is mapped into the process, not when one merely exists
     * on disk (a glibc host with musl-tools has one). Where the maps cannot be read, Alpine is musl.
     *
     * Thread safety and debug are read through (bool), as the phar reads them: PHP_ZTS is 0 or 1
     * up to PHP 8.3 and false or true from PHP 8.4.
     *
     * @param string        $os               PHP_OS_FAMILY
     * @param string        $machine          php_uname('m')
     * @param string|null   $selfMaps         /proc/self/maps, or null when it cannot be read
     * @param bool          $hasAlpineRelease whether /etc/alpine-release exists
     * @param bool|int|null $zts              PHP_ZTS of the PHP in question; this PHP's when null
     * @param bool|int|null $debug            PHP_DEBUG of the PHP in question; this PHP's when null
     */
    public static function fromProcess(string $os, string $machine, ?string $selfMaps, bool $hasAlpineRelease, bool|int|null $zts = null, bool|int|null $debug = null): self
    {
        $libc = '';
        if (self::LINUX === $os) {
            $musl = null === $selfMaps ? $hasAlpineRelease : str_contains($selfMaps, self::MUSL_LOADER);
            $libc = $musl ? 'musl' : 'gnu';
        }

        return new self($os, $machine, $libc, \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION, (bool)($zts ?? \PHP_ZTS), (bool)($debug ?? \PHP_DEBUG));
    }

    /** Where phpstan.phar looks for the platform's shared core, relative to `turbo-ext/`; it loads no binary without it. */
    public function corePath(): ?string
    {
        $directory = $this->directory();
        if (null === $directory) {
            return null;
        }

        return $directory . '/' . self::CORE_FILE;
    }

    /** Where phpstan.phar looks for the binary, relative to `turbo-ext/`. */
    public function binaryPath(): ?string
    {
        $directory = $this->directory();
        if (null === $directory) {
            return null;
        }

        return \sprintf('%s/phpstan_turbo-%s%s.so', $directory, $this->phpMinor, $this->zts ? '-zts' : '');
    }

    public function describe(): string
    {
        $libc = '' === $this->libc ? '' : ', libc ' . $this->libc;

        $build = ($this->zts ? ' ZTS' : '') . ($this->debug ? ' debug' : '');

        return \sprintf('%s %s%s, PHP %s%s', $this->os, $this->machine, $libc, $this->phpMinor, $build);
    }

    private function directory(): ?string
    {
        $arch = $this->arch();
        if (null === $arch || $this->debug) {
            return null;
        }

        if (self::LINUX === $this->os && \in_array($this->libc, self::LINUX_LIBCS, true)) {
            return \sprintf('linux-%s-%s', $this->libc, $arch);
        }

        // Upstream builds macOS for Apple silicon only, and without a ZTS variant.
        if (self::DARWIN === $this->os && self::ARM64 === $arch && !$this->zts) {
            return 'macos-' . self::ARM64;
        }

        return null;
    }

    private function arch(): ?string
    {
        return self::MACHINES[strtolower($this->machine)] ?? null;
    }
}
