<?php

declare(strict_types=1);

namespace LTS\PHPQA\Http;

use Closure;
use Throwable;

/**
 * The installers' download: a request that fails is asked again, after a
 * growing wait, unless the server refused it. A connection timeout or a 5xx on
 * one request does not fail an install.
 *
 * @internal
 */
final readonly class RetryingFetch
{
    /** Three 60-second timeouts and their waits end within Composer's 300-second process timeout. */
    private const int ATTEMPTS = 3;

    /** A 4xx other than "request timeout" and "too many requests": asking again gets the same answer. */
    private const string REFUSED = '%HTTP/[0-9.]+ (?!408|429)4[0-9]{2}%';

    /**
     * @param Closure(string, string...): string $fetch the body at a URL, given the request headers; throws when the request fails
     * @param Closure(int): void                 $wait  waits that many seconds
     */
    public function __construct(
        private Closure $fetch,
        private Closure $wait,
    ) {
    }

    /** The body at a URL, fetched with the request headers given. */
    public function __invoke(string $url, string ...$headers): string
    {
        for ($attempt = 1; $attempt < self::ATTEMPTS; ++$attempt) {
            try {
                return ($this->fetch)($url, ...$headers);
            } catch (Throwable $throwable) {
                if (1 === \Safe\preg_match(self::REFUSED, $throwable->getMessage())) {
                    throw $throwable;
                }

                ($this->wait)(2 ** $attempt);
            }
        }

        return ($this->fetch)($url, ...$headers);
    }

    /** The download over HTTP, each request given that many seconds. */
    public static function overHttp(int $timeoutSeconds): self
    {
        return new self(
            static function (string $url, string ...$headers) use ($timeoutSeconds): string {
                $context = stream_context_create([
                    'http' => [
                        'header'        => implode("\r\n", $headers),
                        'timeout'       => $timeoutSeconds,
                        'ignore_errors' => false,
                    ],
                ]);

                return \Safe\file_get_contents($url, false, $context);
            },
            static function (int $seconds): void {
                sleep($seconds);
            },
        );
    }
}
