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
                throw $this->rootItself($projectRoot);
            }

            return $this->existing($trimmed, $projectRoot);
        }

        if ($trimmed === $projectRoot) {
            throw $this->rootItself($projectRoot);
        }

        if (!str_starts_with($trimmed, $projectRoot . '/')) {
            throw $this->outside($path, $projectRoot);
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

        return \in_array('..', explode('/', $relative), true) ? $this->resolved($relative, $projectRoot) : $relative;
    }

    /**
     * The name git would give a path written with `..`, from the filesystem rather than the
     * spelling, because the segment before a `..` may be a symlink.
     */
    private function resolved(string $relative, string $projectRoot): string
    {
        $root   = \Safe\realpath($projectRoot);
        $target = \Safe\realpath($projectRoot . '/' . $relative);
        if ($target === $root) {
            throw $this->rootItself($projectRoot);
        }

        if (!str_starts_with($target, $root . '/')) {
            throw $this->outside($relative, $projectRoot);
        }

        return substr($target, \strlen($root) + 1);
    }

    private function rootItself(string $projectRoot): UsageException
    {
        return UsageException::plain(\sprintf("\nERROR:\n-p must name a path inside the project, not the project root itself (%s)\n", $projectRoot));
    }

    private function outside(string $path, string $projectRoot): UsageException
    {
        return UsageException::plain(\sprintf("\nERROR:\n-p path %s is outside the project root %s\n", $path, $projectRoot));
    }
}
