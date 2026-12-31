<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Cli;

use LTS\PHPQA\Pipeline\Cli\Exception\UsageException;

/**
 * A `-p` path may be project-relative (humans) or absolute under the project
 * root (editor and agent hooks). The result is always project-relative; the
 * root itself, anything outside it, or a path that does not exist is refused.
 *
 * @internal
 */
final readonly class PathNormaliser
{
    public function normalise(string $path, string $projectRoot): string
    {
        $projectRoot = rtrim($projectRoot, '/');
        $trimmed     = $this->withoutDotSegments($path);

        if (!str_starts_with($path, '/')) {
            if ('' === $trimmed) {
                throw UsageException::plain(\sprintf("\nERROR:\n-p must name a path inside the project, not the project root itself (%s)\n", $projectRoot));
            }

            return $this->existing($trimmed, $projectRoot);
        }

        if ($trimmed === $projectRoot) {
            throw UsageException::plain(\sprintf("\nERROR:\n-p must name a path inside the project, not the project root itself (%s)\n", $projectRoot));
        }

        if (!str_starts_with($trimmed, $projectRoot . '/')) {
            throw UsageException::plain(\sprintf("\nERROR:\n-p path %s is outside the project root %s\n", $path, $projectRoot));
        }

        return $this->existing(substr($trimmed, \strlen($projectRoot) + 1), $projectRoot);
    }

    /** The path with no `.` or empty segment, and so no trailing slash. */
    private function withoutDotSegments(string $path): string
    {
        $segments = array_filter(explode('/', $path), static fn (string $segment): bool => '' !== $segment && '.' !== $segment);

        return (str_starts_with($path, '/') ? '/' : '') . implode('/', $segments);
    }

    /** A path that is not there gives a lane no file to read, which it would pass. */
    private function existing(string $relative, string $projectRoot): string
    {
        if (!file_exists($projectRoot . '/' . $relative)) {
            throw UsageException::plain(\sprintf("\nERROR:\n-p path %s does not exist under the project root %s\n", $relative, $projectRoot));
        }

        return $relative;
    }
}
