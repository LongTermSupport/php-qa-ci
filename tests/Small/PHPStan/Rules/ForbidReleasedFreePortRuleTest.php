<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\ForbidReleasedFreePortRule;
use LTS\PHPQA\Tests\Support\TempDir;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\Attributes\Test;

/**
 * Each case is one function body.
 *
 * @internal
 *
 * @extends RuleTestCase<ForbidReleasedFreePortRule>
 */
#[CoversClass(ForbidReleasedFreePortRule::class)]
#[Medium]
final class ForbidReleasedFreePortRuleTest extends RuleTestCase
{
    /** The function every case sits in; the body replaces the placeholder, on line 7. */
    private const string SOURCE = <<<'PHP'
        <?php

        declare(strict_types=1);

        function freePort(string $address, int $given): mixed
        {
            BODY
        }
        PHP;

    /** The port-0 listener most cases are a variation of. */
    private const string OPEN = '$s = stream_socket_server(\'tcp://127.0.0.1:0\'); ';

    /** Reading the chosen port and letting it go. */
    private const string NAME_AND_CLOSE = '$name = stream_socket_get_name($s, false); fclose($s); return $name;';

    /** The socket extension's bound socket. */
    private const string BIND = '$s = socket_create(AF_INET, SOCK_STREAM, SOL_TCP); socket_bind($s, \'127.0.0.1\'); ';

    private TempDir $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = TempDir::create('phpqaci-free-port');
    }

    protected function tearDown(): void
    {
        $this->directory->remove();
        parent::tearDown();
    }

    #[Test]
    #[DataProvider('releasedPorts')]
    public function aPortReadFromASocketThatIsThenClosedIsReported(string $body): void
    {
        $this->analyse([$this->source($body)], [[ForbidReleasedFreePortRule::MESSAGE, 7]]);
    }

    /** @return iterable<string, array{string}> */
    public static function releasedPorts(): iterable
    {
        yield 'a stream server' => [self::OPEN . self::NAME_AND_CLOSE];

        yield 'through the Safe functions' => [
            '$s = \Safe\stream_socket_server(\'tcp://[::1]:0\'); $name = \Safe\stream_socket_get_name($s, false); \Safe\fclose($s); return $name;',
        ];

        yield 'checked for failure first' => [self::OPEN . 'if (false === $s) { return null; } ' . self::NAME_AND_CLOSE];

        yield 'an address built up to its port' => ['$s = stream_socket_server(\'tcp://\' . $address . \':0\'); ' . self::NAME_AND_CLOSE];

        yield 'with the warning suppressed' => ['$s = @stream_socket_server(\'tcp://127.0.0.1:0\'); ' . self::NAME_AND_CLOSE];

        yield 'listening but never accepting' => [self::BIND . 'socket_listen($s); socket_getsockname($s, $host, $port); socket_close($s); return $port;'];

        yield 'guarded by a negation' => [self::OPEN . 'if (!$s) { return null; } ' . self::NAME_AND_CLOSE];

        yield 'a bound socket with the port left out' => [self::BIND . 'socket_getsockname($s, $host, $port); socket_close($s); return $port;'];

        yield 'a bound socket on port 0' => [
            '$s = socket_create(AF_INET, SOCK_STREAM, SOL_TCP); socket_set_option($s, SOL_SOCKET, SO_REUSEADDR, 1); '
                . 'socket_bind($s, \'127.0.0.1\', 0); socket_getsockname($s, $host, $port); socket_close($s); return $port;',
        ];
    }

    #[Test]
    #[DataProvider('keptPorts')]
    public function aSocketThatIsUsedOrWhosePortIsNotTakenIsNotReported(string $body): void
    {
        $this->analyse([$this->source($body)], []);
    }

    /** @return iterable<string, array{string}> */
    public static function keptPorts(): iterable
    {
        yield 'it accepts a connection' => [self::OPEN . '$name = stream_socket_get_name($s, false); $c = stream_socket_accept($s); fclose($s); return $name;'];

        yield 'it is handed back' => [self::OPEN . '$name = stream_socket_get_name($s, false); if ($name === \'\') { fclose($s); } return $s;'];

        yield 'first-class callables, which call nothing' => ['$close = fclose(...); $open = stream_socket_server(...); return [$close, $open];'];

        yield 'it is given to a method' => [self::OPEN . '$this->serve($s); ' . self::NAME_AND_CLOSE];

        yield 'it is given to a constructor' => [self::OPEN . 'new \ArrayObject($s); ' . self::NAME_AND_CLOSE];

        yield 'it may be returned' => [self::OPEN . '$name = stream_socket_get_name($s, false); if ($given > 0) { fclose($s); } return $given > 0 ? null : $s;'];

        yield 'a unix socket, which has no port' => [
            '$s = socket_create(AF_UNIX, SOCK_STREAM, 0); socket_bind($s, $address); socket_getsockname($s, $path); socket_close($s); return $path;',
        ];

        yield 'it is put in an array' => [self::OPEN . '$all = [$s]; ' . self::NAME_AND_CLOSE];

        yield 'it is stored elsewhere' => [self::OPEN . '$kept = $s; ' . self::NAME_AND_CLOSE];

        yield 'it is never closed' => [self::OPEN . 'return stream_socket_get_name($s, false);'];

        yield 'its name is never read' => [self::OPEN . 'fclose($s); return null;'];

        yield 'a port chosen by the caller' => ['$s = stream_socket_server(\'tcp://127.0.0.1:8080\'); ' . self::NAME_AND_CLOSE];

        yield 'an address known only at run time' => ['$s = stream_socket_server($address); ' . self::NAME_AND_CLOSE];

        yield 'a bound socket on a given port' => [
            '$s = socket_create(AF_INET, SOCK_STREAM, SOL_TCP); socket_bind($s, \'127.0.0.1\', $given); '
                . 'socket_getsockname($s, $host, $port); socket_close($s); return $port;',
        ];

        yield 'another function opens the socket' => ['$s = fopen($address, \'r\'); ' . self::NAME_AND_CLOSE];
    }

    protected function getRule(): Rule
    {
        return new ForbidReleasedFreePortRule();
    }

    private function source(string $body): string
    {
        return $this->directory->write('freePort.php', str_replace('BODY', $body, self::SOURCE));
    }
}
