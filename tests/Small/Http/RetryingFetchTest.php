<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Http;

use LTS\PHPQA\Http\RetryingFetch;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 */
#[CoversClass(RetryingFetch::class)]
#[Small]
final class RetryingFetchTest extends TestCase
{
    private const string URL = 'https://example.test/file';

    private const string TIMED_OUT = 'Failed to open stream: Connection timed out';

    /** @var list<int> */
    private array $waits = [];

    private int $attempts = 0;

    #[Test]
    public function aFailureThatPassesIsRetried(): void
    {
        $body = $this->fetch(self::TIMED_OUT, self::TIMED_OUT)(self::URL, 'Accept: */*');

        self::assertSame('body of ' . self::URL . ' with Accept: */*', $body);
        self::assertSame([2, 4], $this->waits);
    }

    #[Test]
    public function aFailureThatStaysIsReportedAfterFourAttempts(): void
    {
        $fetch = $this->fetch(self::TIMED_OUT, self::TIMED_OUT, self::TIMED_OUT, self::TIMED_OUT);

        try {
            $fetch(self::URL);
            self::fail('the failure was swallowed');
        } catch (RuntimeException $runtimeException) {
            self::assertSame(self::TIMED_OUT, $runtimeException->getMessage());
        }

        self::assertSame(4, $this->attempts);
        self::assertSame([2, 4, 8], $this->waits);
    }

    #[Test]
    #[DataProvider('answers')]
    public function anAnswerIsRetriedOnlyWhenAskingAgainMayChangeIt(string $status, int $attempts): void
    {
        $failure = 'HTTP request failed! HTTP/1.1 ' . $status;

        $this->fetch($failure)(self::URL);

        self::assertSame($attempts, $this->attempts);
    }

    /** @return iterable<string, array{string, int}> */
    public static function answers(): iterable
    {
        yield 'server error' => ['503 Service Unavailable', 2];
        yield 'too many requests' => ['429 Too Many Requests', 2];
        yield 'request timeout' => ['408 Request Timeout', 2];
    }

    #[Test]
    public function aRefusalIsNotAskedAgain(): void
    {
        $this->expectException(RuntimeException::class);

        try {
            $this->fetch('HTTP request failed! HTTP/1.1 404 Not Found')(self::URL);
        } finally {
            self::assertSame(1, $this->attempts);
            self::assertSame([], $this->waits);
        }
    }

    /** A fetch that fails with each message in turn, then answers. */
    private function fetch(string ...$failures): RetryingFetch
    {
        return new RetryingFetch(
            function (string $url, string ...$headers) use (&$failures): string {
                ++$this->attempts;
                $failure = array_shift($failures);
                if (null !== $failure) {
                    throw new RuntimeException($failure);
                }

                return 'body of ' . $url . ' with ' . implode(', ', $headers);
            },
            function (int $seconds): void {
                $this->waits[] = $seconds;
            },
        );
    }
}
