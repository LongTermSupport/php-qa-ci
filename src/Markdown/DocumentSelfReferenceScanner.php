<?php

declare(strict_types=1);

namespace LTS\PHPQA\Markdown;

use LTS\PHPQA\Filesystem\UnresolvablePath;
use LTS\PHPQA\Helper;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Documentation must describe its subject, not itself.
 *
 * A reader opens a page to learn what the tool does now. A sentence about what the
 * page used to say returns nothing they can act on, and rots in a way ordinary prose
 * does not: it is a claim about a state that recedes with every commit, and nothing
 * will ever flag it stale because it was never true of the present. Git records that
 * losslessly and a commit message is where it belongs.
 *
 * The class is drawn at SELF-reference, deliberately. "Previously the pipeline was
 * Bash, now it is PHP" is the entire job of an upgrade guide and must never be
 * reported; "the previous version of this section listed seventeen rules" is about
 * the paperwork. The patterns below therefore all require the document to refer to
 * itself, never merely to the past.
 *
 * @internal
 */
final readonly class DocumentSelfReferenceScanner
{
    /**
     * Each pattern names a shape of self-reference. They are matched against a
     * paragraph flattened to one line, because this corpus is hard-wrapped and the
     * phrases routinely straddle a newline — a line-oriented match is blind to most
     * real instances while still passing a single-line fixture.
     *
     * @var list<non-empty-string>
     */
    private const array PATTERNS = [
        // "the previous version of this section/page/README ..."
        '/previous version of (?:this|the) (?:section|page|readme|document|file)/',
        // "17 rules at time of writing" — a hedge about the page's own currency.
        '/at (?:the )?time of writing/',
        // "this page used to ...", "this section has been moved", "this README no longer lists"
        '/this (?:section|page|readme|document|file) (?:used to|previously|was (?:previously|formerly)'
            . '|has been (?:moved|rewritten|renamed|replaced|removed)'
            . '|no longer (?:lists|documents|describes|contains|mentions))/',
        // "a numbered copy here was maintained by hand", "the list here had already lost ..."
        '/(?:copy|list|version|table) here (?:was maintained by hand|was maintained|had already lost|has drifted)/',
    ];

    /** The `>` markers, one per level of quoting, ahead of a blockquoted line's text. */
    private const string QUOTE_MARKERS = '/^(?:\s*>)+ ?/';

    /** A fence's run of backticks or tildes, and what follows it on the line. */
    private const string FENCE = '/^\s*(`{3,}|~{3,})(.*)$/';

    /** A code span: a run of backticks, closed by the next run of the same length. */
    private const string CODE_SPAN = '/(?<!`)(`+)(?!`).*?(?<!`)\1(?!`)/';

    /** The consumer-facing documentation tree; plan folders and remote-docs are out of scope by design. */
    private const string DOCS_DIR = '/docs';

    /** The one document in scope that lives outside the docs tree. */
    private const string README = '/README.md';

    /**
     * Entry point for the lane and for `bin/`: prints findings and returns an exit code.
     */
    public static function main(?string $projectRoot = null): int
    {
        $projectRoot ??= Helper::getProjectRootDirectory();
        $scanner = new self();
        foreach ($scanner->unresolvable($projectRoot) as $file) {
            echo UnresolvablePath::skipped('Docs prose', $file, $projectRoot) . PHP_EOL;
        }

        $findings = $scanner->scan($projectRoot);
        if ([] === $findings) {
            return 0;
        }

        foreach ($findings as $finding) {
            printf(
                '%s:%d
    says %s — that is about this document, not about what it documents
    %s

',
                $finding->file,
                $finding->line,
                var_export($finding->matched, true),
                $finding->context,
            );
        }

        printf("%d place(s) where a document describes itself rather than its subject.\n", \count($findings));

        return 1;
    }

    /**
     * @return list<DocumentSelfReferenceFinding>
     */
    public function scan(string $projectRoot): array
    {
        $projectRoot = rtrim($projectRoot, '/');
        $findings    = [];
        foreach ($this->files($projectRoot) as $file) {
            if (UnresolvablePath::is($file)) {
                continue;
            }

            $relative = ltrim(str_replace($projectRoot, '', $file), '/');
            foreach ($this->scanText(\Safe\file_get_contents($file), $relative) as $finding) {
                $findings[] = $finding;
            }
        }

        return $findings;
    }

    /**
     * The documents scan() skips because their real path cannot be resolved (a dangling
     * symlink), absolute.
     *
     * @return list<string>
     */
    public function unresolvable(string $projectRoot): array
    {
        return array_values(array_filter($this->files(rtrim($projectRoot, '/')), UnresolvablePath::is(...)));
    }

    /**
     * Scan one blob of markdown. `scan()` calls this per file; a caller that
     * already holds the text passes it directly.
     *
     * @return list<DocumentSelfReferenceFinding>
     */
    public function scanText(string $markdown, string $file = ''): array
    {
        $lines    = $this->proseLines($markdown);
        $findings = [];
        $current  = [];
        $startsAt = 1;

        foreach ($lines as $index => $line) {
            if ('' === trim($line)) {
                foreach ($this->scanParagraph($startsAt, $file, ...$current) as $finding) {
                    $findings[] = $finding;
                }

                $current = [];

                continue;
            }

            if ([] === $current) {
                $startsAt = $index + 1;
            }

            $current[] = $line;
        }

        foreach ($this->scanParagraph($startsAt, $file, ...$current) as $finding) {
            $findings[] = $finding;
        }

        return $findings;
    }

    /**
     * @return list<DocumentSelfReferenceFinding>
     */
    private function scanParagraph(int $startsAt, string $file, string ...$paragraphLines): array
    {
        $collapsed = \Safe\preg_replace('/\s+/', ' ', implode(' ', $paragraphLines));
        $flat      = trim($collapsed);
        if ('' === $flat) {
            return [];
        }

        // ASCII-only by design: every pattern is English prose, so this buys the same
        // result as mb_strtolower() without adding ext-mbstring to a consumer's requires.
        // Inline code spans go the same way as fenced blocks: a phrase in backticks is
        // being quoted, not asserted, which is how a page names the construction it forbids.
        $withoutInlineCode = \Safe\preg_replace(self::CODE_SPAN, ' ', $flat);
        $haystack          = strtolower($withoutInlineCode);
        $findings          = [];
        foreach (self::PATTERNS as $pattern) {
            $matches = [];
            if (1 === \Safe\preg_match($pattern, $haystack, $matches) && isset($matches[0])) {
                $findings[] = new DocumentSelfReferenceFinding($file, $startsAt, $matches[0], $flat);
            }
        }

        return $findings;
    }

    /**
     * The document's lines without their blockquote markers, fenced code blocks blanked,
     * preserving the line count so reported line numbers stay true. A rule about how prose
     * is written will otherwise report the examples in its own documentation page, and
     * those are not instances.
     *
     * A fence closes on a run of its own character at least as long as the opening one,
     * with nothing after it, or where the blockquote holding it ends.
     *
     * @return list<string>
     */
    private function proseLines(string $markdown): array
    {
        $lines      = [];
        $fence      = null;
        $fenceDepth = 0;
        foreach (explode("\n", $markdown) as $line) {
            $text  = \Safe\preg_replace(self::QUOTE_MARKERS, '', $line);
            $depth = substr_count(substr($line, 0, \strlen($line) - \strlen($text)), '>');
            if (null !== $fence && $depth < $fenceDepth) {
                $fence = null;
            }

            [$run, $rest] = $this->fenceOn($text);
            if (null === $fence) {
                // Backticks after a backtick run make it a code span, not a fence.
                if (null !== $run && ('~' === $run[0] || !str_contains($rest, '`'))) {
                    $fence      = $run;
                    $fenceDepth = $depth;
                    $text       = '';
                }
            } else {
                if (null !== $run && $depth === $fenceDepth && str_starts_with($run, $fence) && '' === trim($rest)) {
                    $fence = null;
                }

                $text = '';
            }

            $lines[] = $text;
        }

        return $lines;
    }

    /** @return array{?non-empty-string, string} the fence run a line starts with, if any, and the rest of it */
    private function fenceOn(string $text): array
    {
        $matches = [];
        if (1 !== \Safe\preg_match(self::FENCE, $text, $matches) || !isset($matches[1], $matches[2]) || '' === $matches[1]) {
            return [null, ''];
        }

        return [$matches[1], $matches[2]];
    }

    /**
     * @return list<string>
     */
    private function files(string $projectRoot): array
    {
        $files = [];
        if (is_file($projectRoot . self::README)) {
            $files[] = $projectRoot . self::README;
        }

        $docs = $projectRoot . self::DOCS_DIR;
        if (!is_dir($docs)) {
            return $files;
        }

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($docs, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $entry) {
            if (!$entry instanceof SplFileInfo) {
                continue;
            }

            $path = $entry->getPathname();
            if (str_ends_with($path, '.md')) {
                $files[] = $path;
            }
        }

        sort($files);

        return $files;
    }
}
