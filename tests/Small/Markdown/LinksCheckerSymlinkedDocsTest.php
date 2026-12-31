<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Markdown;

use LTS\PHPQA\Filesystem\UnresolvablePath;
use LTS\PHPQA\Markdown\LinksChecker;
use LTS\PHPQA\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(LinksChecker::class)]
#[UsesClass(UnresolvablePath::class)]
#[Small]
final class LinksCheckerSymlinkedDocsTest extends TestCase
{
    private const string BROKEN = "[gone](missing.md)\n";

    private TempDir $project;

    protected function setUp(): void
    {
        $this->project = TempDir::create('phpqaci-links');
        $this->project->write('README.md', "# Project\n");
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    /** A directory linked into docs/ is part of docs/, and a link back up is not walked for ever. */
    #[Test]
    public function aBrokenLinkUnderADirectoryLinkedIntoDocsIsReported(): void
    {
        $this->project->write('shared/page.md', self::BROKEN);
        $this->project->mkdir('docs');
        \Safe\symlink($this->project->path . '/shared', $this->project->path . '/docs/linked');
        \Safe\symlink($this->project->path . '/docs', $this->project->path . '/docs/again');

        [$exit, $output] = $this->check();

        self::assertSame(1, $exit);
        self::assertSame(1, substr_count($output, 'Bad link'), $output);
    }

    /** Only the added paths leave journals out. A `.mdx` file is not a `.md` one, nor a crash. */
    #[Test]
    public function aJournalUnderDocsIsReadAndAnMdxFileIsNot(): void
    {
        $this->project->write('docs/JOURNAL/day.md', self::BROKEN);
        $this->project->write('docs/component.mdx', self::BROKEN);

        [$exit, $output] = $this->check();

        self::assertSame(1, $exit);
        self::assertSame(1, substr_count($output, 'Bad link'), $output);
    }

    /** @return array{int, string} */
    private function check(): array
    {
        \Safe\ob_start();
        try {
            $exit = LinksChecker::main($this->project->path);
        } finally {
            $output = \Safe\ob_get_clean();
        }

        return [$exit, $output];
    }
}
