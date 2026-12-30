<?php

declare(strict_types=1);

namespace LTS\PHPQA\GitHook;

use LTS\PHPQA\Changelog\ChangelogTrailers;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The commit-msg hook's judgement: the `changelog` lane fails a `Changelog:` line git does not
 * read as a trailer, and by then the commit is pushed. This says so while it can still be edited.
 * A project with no `## Unreleased` section keeps no changelog the lane reads, so is not judged.
 *
 * @internal
 */
final readonly class CommitMessageTrailerCheck
{
    private const string CHANGELOG = '/CHANGELOG.md';

    /** Git's `commit -v` line, below which nothing is part of the message. */
    private const string SCISSORS = '# ------------------------ >8 ------------------------';

    /** @param string $trailers what `git interpret-trailers --parse --unfold` read from the message */
    public static function main(OutputInterface $errors, string $projectRoot, string $messageFile, string $trailers): int
    {
        if (!self::keepsAChangelog($projectRoot)) {
            return 0;
        }

        $changelogTrailers = implode("\n", \Safe\preg_grep('/^Changelog[ \t]*:/i', explode("\n", $trailers)));
        $misplaced         = new ChangelogTrailers()->misplaced(self::body(\Safe\file_get_contents($messageFile)), $changelogTrailers);
        if ([] === $misplaced) {
            return 0;
        }

        $errors->writeln("COMMIT BLOCKED: git reads trailers only from a message's final paragraph, so this is not one:", OutputInterface::OUTPUT_RAW);
        foreach ($misplaced as $line) {
            $errors->writeln('    ' . $line, OutputInterface::OUTPUT_RAW);
        }

        $errors->writeln('Move it into the last paragraph, with Co-Authored-By: and the other trailers, with no blank line between them.', OutputInterface::OUTPUT_RAW);

        return 1;
    }

    private static function keepsAChangelog(string $projectRoot): bool
    {
        $file = $projectRoot . self::CHANGELOG;

        return is_file($file) && 1 === \Safe\preg_match('/^## Unreleased\b/m', \Safe\file_get_contents($file));
    }

    /** The message less comments, anything below the scissors, and its subject line. */
    private static function body(string $message): string
    {
        $written = explode(self::SCISSORS, $message, 2)[0];
        $lines   = \Safe\preg_grep('/^#/', explode("\n", $written), \PREG_GREP_INVERT);
        $text    = ltrim(implode("\n", $lines), "\r\n");
        $subject = strpos($text, "\n");

        return false === $subject ? '' : substr($text, $subject + 1);
    }
}
