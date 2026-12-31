<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan;

use LTS\PHPQA\PHPStan\RuleDocResolver;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Defence for the class "a bundled rule blocks a build without explaining itself".
 *
 * A PHPStan failure hands the practitioner one string: the identifier, e.g.
 * phpqaci.nullCoalescingFalse. Everything they need in order to act on it has to
 * be reachable FROM that string, offline, from the installed package. Two ways
 * that breaks, both of which had happened when this guard was written:
 *
 *  1. A rule points its docblock at docs/phpstan-rules/<name>.md and the file
 *     does not exist. A dangling reference is worse than no reference, because
 *     it consumes the reader's attention before failing them.
 *  2. A rule ships an identifier that is absent from the identifier index, so
 *     the only lookup the practitioner can actually perform returns nothing.
 *
 * Neither is visible from inside a code review of the rule itself, which is why
 * this is a mechanical check rather than a convention.
 *
 * Every source file is scanned, not the PHPStan rules alone: a pipeline lane that
 * prints an identifier of its own is held to the same index (toolchain
 * specification 10.1). EXAMPLE_IDENTIFIERS lists identifiers that appear in source
 * only as illustrative examples inside docblocks and failure messages.
 *
 * @internal
 */
#[\PHPUnit\Framework\Attributes\CoversNothing]
#[\PHPUnit\Framework\Attributes\Small]
final class RuleDocumentationTest extends TestCase
{
    /** The package itself: this guard measures what php-qa-ci actually publishes. */
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /** Scanned whole, not just the rules dir: a lane that prints an identifier is held to the same index. */
    private const string SRC_DIR = self::REPO_ROOT . '/src';

    /** The one lookup a practitioner holding an identifier can perform. */
    private const string INDEX = self::REPO_ROOT . '/docs/phpstan-rules/README.md';

    /** A row with no link, and a row with a real page: the two outcomes the guard must tell apart. */
    private const string FIXTURE_ROOT = self::REPO_ROOT . '/tests/assets/ruleDocResolver';

    /** Its own root: the resolver parses every row on any lookup, so a dead link is contagious. */
    private const string DEAD_LINK_ROOT = self::REPO_ROOT . '/tests/assets/ruleDocResolverDeadLink';

    /** A page with no construction section, one that restates the summary, and one that states it. */
    private const string CONSTRUCTION_FIXTURE_ROOT = self::REPO_ROOT . '/tests/assets/ruleDocResolverConstruction';

    /**
     * A rule page names the construction; a lane page names the fix for its failure; an
     * informational lane, which cannot fail, names how to act on its report.
     */
    private const string CONSTRUCTION_HEADING = '/^## (?:The correct construction|How to fix(?: it| a failure| a violation)?|How to act on a report)[ \t]*$/m';

    /**
     * Distinct words the section adds beyond the summary. A sentence pointing at the
     * linter's output and saying "fix it" stays under; one stating what correct looks like
     * clears it.
     */
    private const int CONSTRUCTION_MIN_WORDS = 15;

    /**
     * Identifiers that appear in source only as illustrations — inside a docblock showing
     * the sanctioned form, or a failure message telling an author what to write. No rule
     * declares them, so the index must not carry them.
     *
     * @var list<string>
     */
    private const array EXAMPLE_IDENTIFIERS = [
        'phpqaci.myCheck',
        'phpqaci.something',
    ];

    public function testEveryReferencedRemediationDocumentExists(): void
    {
        $missing = [];

        foreach ($this->ruleSourceFiles() as $path => $contents) {
            foreach ($this->matchAllGroup('#docs/phpstan-rules/[a-z0-9-]+\.md#', $contents, 0) as $reference) {
                if (is_file(self::REPO_ROOT . '/' . $reference)) {
                    continue;
                }

                $missing[] = \sprintf('%s references %s', basename((string)$path), $reference);
            }
        }

        self::assertSame(
            [],
            $missing,
            "Rules reference remediation documentation that does not exist:\n"
            . implode("\n", $missing),
        );
    }

    public function testEveryRuleIdentifierAppearsInTheIndex(): void
    {
        $index   = \Safe\file_get_contents(self::INDEX);
        $missing = [];

        foreach ($this->declaredIdentifiers() as $identifier) {
            if (str_contains($index, $identifier)) {
                continue;
            }

            $missing[] = $identifier;
        }

        self::assertSame(
            [],
            $missing,
            "Identifiers absent from docs/phpstan-rules/README.md:\n" . implode("\n", $missing)
            . "\n\nA practitioner is given the identifier and nothing else, so an index that "
            . 'omits one leaves them with no lookup they can perform.',
        );
    }

    /**
     * The release guard, tightened from "an index row exists" to "a page exists".
     *
     * A row is not documentation. An identifier that resolves to a row and no page gives
     * the practitioner the rule's own summary back — the sentence they already read in the
     * failure — and nothing about what to write instead, which is the whole requirement of
     * method specification clause 3.6.
     */
    public function testEveryDeclaredIdentifierResolvesToAPageThatExists(): void
    {
        $unreachable = $this->identifiersWithoutAPage(self::REPO_ROOT, ...$this->declaredIdentifiers());

        self::assertSame(
            [],
            $unreachable,
            "Identifiers that resolve to no remediation page:\n" . implode("\n", $unreachable)
            . "\n\nAn index row restates the summary the failure already printed. The page is "
            . 'where the correct construction is stated, so a row without one is not a route.',
        );
    }

    /**
     * The guard proven to fire, against a fixture index carrying one row with no link and
     * one row linking to a page that does not exist. Without this, a guard that scans a
     * clean repository is indistinguishable from a guard that cannot report anything.
     */
    public function testTheGuardReportsIdentifiersWhosePageIsAbsent(): void
    {
        self::assertSame(
            ['phpqaci.fixtureNoPage'],
            $this->identifiersWithoutAPage(
                self::FIXTURE_ROOT,
                'phpqaci.fixtureNoPage',
                'phpqaci.fixtureLinked',
            ),
            'a row with no link at all must be reported, and a row with a real page must not',
        );

        self::assertSame(
            ['phpqaci.fixtureDeadLink'],
            $this->identifiersWithoutAPage(self::DEAD_LINK_ROOT, 'phpqaci.fixtureDeadLink'),
            'a row linking to a page that does not exist must be reported',
        );
    }

    /**
     * Toolchain specification 8.1, tightened from "a page exists" to "the page states the
     * correct construction".
     *
     * A page that describes the defence, how the lane runs and where the class lives, and
     * stops there, has answered every question except the one the practitioner arrived
     * with. So each page carries a construction section, and that section says more than
     * the summary the failure already printed.
     */
    public function testEveryDeclaredIdentifiersPageStatesACorrectConstruction(): void
    {
        $unstated = $this->pagesStatingNoConstruction(self::REPO_ROOT, ...$this->declaredIdentifiers());

        self::assertSame(
            [],
            $unstated,
            "Pages that do not state the correct construction:\n" . implode("\n", $unstated)
            . "\n\nEach page needs a `## The correct construction` (a rule) or `## How to fix a "
            . 'failure` (a lane) section saying what to write instead, in more than the words '
            . 'of the summary the failure already printed.',
        );
    }

    /**
     * The construction guard proven to fire: a page with no construction section, a page
     * whose section only restates the summary, and a page that states one.
     */
    public function testTheGuardReportsPagesThatStateNoConstruction(): void
    {
        self::assertSame(
            [
                'phpqaci.fixtureNoSection: no construction section',
                'phpqaci.fixtureRestated: the construction section adds 4 words to the summary, fewer than '
                    . self::CONSTRUCTION_MIN_WORDS,
            ],
            $this->pagesStatingNoConstruction(
                self::CONSTRUCTION_FIXTURE_ROOT,
                'phpqaci.fixtureNoSection',
                'phpqaci.fixtureRestated',
                'phpqaci.fixtureConstructed',
            ),
        );
    }

    public function testIndexDoesNotListIdentifiersThatNoRuleDeclares(): void
    {
        $index    = \Safe\file_get_contents(self::INDEX);
        $declared = $this->declaredIdentifiers();
        $stale    = [];

        foreach (array_unique($this->matchAllGroup('#`(phpqaci\.[A-Za-z]+)`#', $index, 1)) as $indexed) {
            if (\in_array($indexed, $declared, true)) {
                continue;
            }

            $stale[] = $indexed;
        }

        self::assertSame(
            [],
            $stale,
            "Index lists identifiers no rule declares (renamed or removed):\n" . implode("\n", $stale),
        );
    }

    /**
     * A "No `x`" line claims `x` is reported, so its page has to say so: in the title or under
     * "What fires". What follows a `;` is the correct construction, not a ban.
     */
    public function testAnIndexLineBansNothingItsPageDoesNotSayFires(): void
    {
        $index = \Safe\file_get_contents(self::INDEX);
        \Safe\preg_match_all('#^\| `phpqaci\.\w+`.*\| \[(.+)\]\(([a-z0-9-]+\.md)\)\s*\|#m', $index, $rows, \PREG_SET_ORDER);
        self::assertNotNull($rows);
        self::assertNotEmpty($rows);

        $overstated = [];
        foreach ($rows as $row) {
            [, $title, $page] = $row;
            if (!str_starts_with($title, 'No ')) {
                continue;
            }

            $text = \Safe\file_get_contents(\dirname(self::INDEX) . '/' . $page);
            \Safe\preg_match('#^\#\# What (?:fires|it requires)\n(.*?)(?=^\#\# |\z)#ms', $text, $fires);
            $says = explode("\n", $text, 2)[0] . ($fires[1] ?? '');

            foreach ($this->matchAllGroup('#`([^`]+)`#', explode(';', $title)[0], 1) as $code) {
                if (!str_contains($says, $code)) {
                    $overstated[] = $page . ': ' . $code;
                }
            }
        }

        self::assertSame([], $overstated, "Index lines banning what the page does not say fires:\n" . implode("\n", $overstated));
    }

    /**
     * Which of the given identifiers reach no page from the index at $repoRoot.
     *
     * Takes the root so the guard can be pointed at a fixture and shown to fire; a check
     * that has only ever been run against a clean tree has not been tested.
     *
     * @return list<string>
     */
    private function identifiersWithoutAPage(string $repoRoot, string ...$identifiers): array
    {
        $resolver    = new RuleDocResolver($repoRoot);
        $unreachable = [];

        foreach ($identifiers as $identifier) {
            $docPath = $resolver->docPathFor($identifier);
            if (null === $docPath || !is_file($docPath)) {
                $unreachable[] = $identifier;
            }
        }

        return $unreachable;
    }

    /**
     * Which of the given identifiers resolve to a page that states no correct construction,
     * each with the reason. Identifiers with no page at all are the other guard's finding.
     *
     * @return list<string>
     */
    private function pagesStatingNoConstruction(string $repoRoot, string ...$identifiers): array
    {
        $resolver = new RuleDocResolver($repoRoot);
        $unstated = [];

        foreach ($identifiers as $identifier) {
            $entry = $resolver->resolve($identifier);
            if (null === $entry->docPath || !is_file($entry->docPath)) {
                continue;
            }

            $sections = \Safe\preg_split(self::CONSTRUCTION_HEADING, \Safe\file_get_contents($entry->docPath), 2);
            if (!isset($sections[1]) || !\is_string($sections[1])) {
                $unstated[] = $identifier . ': no construction section';

                continue;
            }

            $end   = strpos($sections[1], "\n## ");
            $body  = false === $end ? $sections[1] : substr($sections[1], 0, $end);
            $added = \count(array_diff($this->distinctWords($body), $this->distinctWords($entry->summary)));
            if ($added < self::CONSTRUCTION_MIN_WORDS) {
                $unstated[] = \sprintf(
                    '%s: the construction section adds %d words to the summary, fewer than %d',
                    $identifier,
                    $added,
                    self::CONSTRUCTION_MIN_WORDS,
                );
            }
        }

        return $unstated;
    }

    /**
     * @return list<string>
     */
    private function distinctWords(string $text): array
    {
        /** @var array<array-key, true> $distinct */
        $distinct = [];
        foreach (\Safe\preg_split('/[^A-Za-z]+/', strtolower($text), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            if (\is_string($word)) {
                $distinct[$word] = true;
            }
        }

        return array_map(strval(...), array_keys($distinct));
    }

    /**
     * @return list<string>
     */
    private function declaredIdentifiers(): array
    {
        /** @var array<array-key, true> $identifiers */
        $identifiers = [];

        foreach ($this->ruleSourceFiles() as $contents) {
            // The sanctioned form: a constant composed from RuleIdentifierInterface::PREFIX.
            foreach ($this->matchAllGroup("#PREFIX \\. '(\\.[A-Za-z]+)'#", $contents, 1) as $suffix) {
                $identifiers['phpqaci' . $suffix] = true;
            }

            // The magic-string form, so a rule that bypasses the constant is still indexed.
            foreach ($this->matchAllGroup("#->identifier\\('(phpqaci\\.[A-Za-z]+)'\\)#", $contents, 1) as $literal) {
                $identifiers[$literal] = true;
            }
        }

        // A bundled PHPArkitect rule declares its identifier at the end of its because clause.
        foreach (\Safe\glob(self::REPO_ROOT . '/configDefaults/generic/phparkitect-rules-*.php') as $tier) {
            self::assertIsString($tier);
            foreach ($this->matchAllGroup("# \\[(phpqaci\\.[A-Za-z]+)\\]'\\)#", \Safe\file_get_contents($tier), 1) as $arkitect) {
                $identifiers[$arkitect] = true;
            }
        }

        foreach (self::EXAMPLE_IDENTIFIERS as $example) {
            unset($identifiers[$example]);
        }

        $unique = array_map(strval(...), array_keys($identifiers));
        sort($unique);

        return $unique;
    }

    /**
     * @return array<array-key, string> absolute path => file contents
     */
    private function ruleSourceFiles(): array
    {
        $files    = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            self::SRC_DIR,
            RecursiveDirectoryIterator::SKIP_DOTS,
        ));
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }

            $files[$file->getPathname()] = \Safe\file_get_contents($file->getPathname());
        }

        ksort($files);
        self::assertNotSame([], $files, 'No sources found — the directory path is wrong.');

        return $files;
    }

    /**
     * Runs preg_match_all and returns one capture group from every match,
     * filtered to genuine strings. A runtime guard against
     * \Safe\preg_match_all's loosely-typed $matches out-param, so callers get
     * a real list<string> without a suppression.
     *
     * @param literal-string $pattern
     *
     * @return list<string>
     */
    private function matchAllGroup(string $pattern, string $subject, int $group): array
    {
        \Safe\preg_match_all($pattern, $subject, $matches);

        $captured = $matches[$group] ?? [];
        if (!\is_array($captured)) {
            return [];
        }

        $strings = [];
        foreach ($captured as $value) {
            if (\is_string($value)) {
                $strings[] = $value;
            }
        }

        return $strings;
    }
}
