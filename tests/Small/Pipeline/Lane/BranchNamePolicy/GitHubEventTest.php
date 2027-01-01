<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Lane\BranchNamePolicy;

use LTS\PHPQA\Filesystem\DirectoryTree;
use LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\GitHubEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Safe\Exceptions\JsonException;

/**
 * @internal
 */
#[CoversClass(GitHubEvent::class)]
#[UsesClass(DirectoryTree::class)]
#[Small]
final class GitHubEventTest extends TestCase
{
    private const string VARIABLE = 'GITHUB_EVENT_PATH';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/github-event-' . bin2hex(random_bytes(8));
        \Safe\mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        DirectoryTree::remove($this->directory);
    }

    #[Test]
    public function thePayloadNamesTheDefaultBranch(): void
    {
        self::assertSame('trunk', $this->event('{"repository": {"default_branch": "trunk"}}')->defaultBranch());
    }

    #[Test]
    #[DataProvider('payloadsThatNameNone')]
    public function aPayloadWithoutOneNamesNone(string $payload): void
    {
        self::assertNull($this->event($payload)->defaultBranch());
    }

    /** @return iterable<string, array{string}> */
    public static function payloadsThatNameNone(): iterable
    {
        yield 'no repository' => ['{}'];
        yield 'empty name' => ['{"repository": {"default_branch": ""}}'];
        yield 'not a name' => ['{"repository": {"default_branch": 5}}'];
        yield 'not an object' => ['"text"'];
    }

    #[Test]
    #[DataProvider('remotes')]
    public function theEventDescribesItsOwnRepositoryOnly(string $url, bool $described): void
    {
        self::assertSame($described, $this->event('{"repository": {"full_name": "Acme/App"}}')->describes($url));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function remotes(): iterable
    {
        yield 'https' => ['https://github.com/acme/app', true];
        yield 'https with suffix and slash' => ['https://github.com/Acme/App.git/', true];
        yield 'ssh' => ['git@github.com:acme/app.git', true];
        yield 'another repository' => ['https://github.com/acme/other', false];
        yield 'a name that only ends the same' => ['https://github.com/not-acme/app', false];
    }

    #[Test]
    public function anEventThatNamesNoRepositoryDescribesNone(): void
    {
        self::assertFalse($this->event('{}')->describes('https://github.com/acme/app'));
    }

    #[Test]
    public function outsideAWorkflowThereIsNone(): void
    {
        self::assertNull(new GitHubEvent([])->defaultBranch());
        self::assertNull(new GitHubEvent([self::VARIABLE => $this->directory . '/absent.json'])->defaultBranch());
    }

    #[Test]
    public function aPayloadThatIsNotJsonIsNotReadAsEmpty(): void
    {
        $this->expectException(JsonException::class);

        $this->event('{')->defaultBranch();
    }

    private function event(string $payload): GitHubEvent
    {
        $file = $this->directory . '/event.json';
        \Safe\file_put_contents($file, $payload);

        return new GitHubEvent([self::VARIABLE => $file]);
    }
}
