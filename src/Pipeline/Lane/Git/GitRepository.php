<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane\Git;

use LTS\PHPQA\Pipeline\Tool\Dto\ToolResultDto;
use LTS\PHPQA\Pipeline\Tool\ToolContext;

/**
 * Tells a project with no repository, where a lane that asks git has nothing to ask about,
 * from one whose repository git will not read (another user's checkout, say), where the
 * question stays open.
 *
 * @internal
 */
final readonly class GitRepository
{
    /** The nearest of the directory and those above it holding a `.git`, or null. */
    public function enclosing(string $directory): ?string
    {
        do {
            // A directory in a clone, a file in a linked work tree or a submodule.
            if (file_exists($directory . '/.git')) {
                return $directory;
            }

            $child     = $directory;
            $directory = \dirname($directory);
        } while ($child !== $directory);

        return null;
    }

    /**
     * The failure to report when git failed inside a repository, or null when the project is
     * in none and the lane may skip.
     *
     * @param string $unchecked what the lane leaves unchecked, as "no ... was checked"
     * @param string $answer    what git said
     * @param string $summary   the failed lane's one line
     */
    public function refusal(ToolContext $context, string $identifier, string $unchecked, string $answer, string $summary): ?ToolResultDto
    {
        $repository = $this->enclosing($context->config->paths->projectRoot);
        if (null === $repository) {
            return null;
        }

        $context->writeln(\sprintf('git cannot read the repository at %s, so %s:', $repository, $unchecked));
        $context->writeln(trim($answer));
        $context->writeIdentifier($identifier);

        return ToolResultDto::failed($summary);
    }
}
