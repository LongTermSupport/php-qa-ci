<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane;

use FilesystemIterator;
use LTS\PHPQA\PHPStan\Rules\RuleIdentifierInterface;
use LTS\PHPQA\Pipeline\Config\IgnoredPaths;
use LTS\PHPQA\Pipeline\Tool\Dto\ToolResultDto;
use LTS\PHPQA\Pipeline\Tool\ToolContext;
use LTS\PHPQA\Pipeline\Tool\ToolInterface;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every .php / .phtml file under the checked paths, outside the ignored
 * paths, must declare strict_types. A file under an ignored path is neither
 * reported nor rewritten: a fixture is data. A read-only run lists the
 * offenders and fails; a writable run adds the declaration to the opening tag
 * and reports each fixed file, and fails only for a file with no opening tag
 * to fix.
 *
 * @internal
 */
final readonly class PhpStrictTypesTool implements ToolInterface
{
    public const string IDENTIFIER = RuleIdentifierInterface::PREFIX . '.phpStrictTypes';

    private const string OPENING_TAG = '<?php';

    private const string DECLARATION = self::OPENING_TAG . ' declare(strict_types=1);';

    public function name(): string
    {
        return 'phpStrictTypes';
    }

    public function identifier(): string
    {
        return self::IDENTIFIER;
    }

    public function run(ToolContext $context): ToolResultDto
    {
        $missing  = [];
        $disabled = [];
        $ignored  = IgnoredPaths::of($context->config);
        foreach ($context->config->pathsToCheck as $path) {
            foreach ($this->phpFiles($path) as $file) {
                if ($ignored->contains($file)) {
                    continue;
                }

                $value = $this->declaredValue(\Safe\file_get_contents($file));
                if (1 === $value) {
                    continue;
                }

                $missing[] = $file;
                if (null !== $value) {
                    $disabled[] = $file;
                }
            }
        }

        if ([] === $missing) {
            $context->writeln('All PHP files declare strict_types');

            return ToolResultDto::passed();
        }

        $context->writeln('Files missing declare(strict_types=1):');
        foreach ($missing as $file) {
            $context->writeln('  ' . $file);
        }

        if ($context->config->readOnly) {
            $context->writeln('');
            $context->writeln('This is a READ-ONLY run, so nothing was modified. Add the declaration');
            $context->writeln("(or run 'QA_READONLY=0 vendor/bin/qa -t st' where writes are allowed), then commit.");
            $context->writeIdentifier(self::IDENTIFIER);

            return ToolResultDto::failed(\sprintf('%d file(s) missing declare(strict_types=1)', \count($missing)));
        }

        $unfixable = [];
        // A second declaration would be overridden by the one already there.
        foreach (array_diff($missing, $disabled) as $file) {
            $contents = \Safe\file_get_contents($file);
            // The declaration has to be the first statement, so the tag it joins opens the
            // file, after a shebang line at most.
            $position = str_starts_with($contents, '#!') ? strcspn($contents, "\n") + 1 : 0;
            if (self::OPENING_TAG !== substr($contents, $position, \strlen(self::OPENING_TAG))) {
                $unfixable[] = $file;

                continue;
            }

            \Safe\file_put_contents($file, substr_replace($contents, self::DECLARATION, $position, \strlen(self::OPENING_TAG)));
            $context->writeln('fixed: ' . $file);
        }

        if ([] !== $unfixable || [] !== $disabled) {
            $this->listUnfixed($context, 'ERROR: could not add declare(strict_types=1) to the following files (they do not start with a <?php tag) — fix them manually:', ...$unfixable);
            $this->listUnfixed($context, 'ERROR: these files declare strict_types with a value other than 1 — change it by hand:', ...$disabled);
            $context->writeIdentifier(self::IDENTIFIER);

            return ToolResultDto::failed(\sprintf('%d file(s) could not be given a strict_types declaration', \count($unfixable) + \count($disabled)));
        }

        $context->writeln('');
        $context->writeln(\sprintf('Added declare(strict_types=1) to %d file(s) — review and commit the changes.', \count($missing)));

        return ToolResultDto::passed();
    }

    private function listUnfixed(ToolContext $context, string $heading, string ...$files): void
    {
        if ([] === $files) {
            return;
        }

        $context->writeln('');
        $context->writeln($heading);
        foreach ($files as $file) {
            $context->writeln('  ' . $file);
        }
    }

    /** The value the file's `declare` gives strict_types, or null where no directive sets it. */
    private function declaredValue(string $contents): ?int
    {
        $code = '';
        foreach (PhpToken::tokenize($contents) as $token) {
            // Text in a string or outside the PHP tags declares nothing either.
            if (!$token->isIgnorable() && !$token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML])) {
                $code .= $token->text . ' ';
            }
        }

        $matches = [];
        if (0 === \Safe\preg_match('/\bdeclare \( (?:[^)]*, )?strict_types = (\d+) /i', $code, $matches)) {
            return null;
        }

        return (int)($matches[1] ?? 0);
    }

    /** @return list<string> absolute paths, sorted */
    private function phpFiles(string $path): array
    {
        if (is_file($path)) {
            return $this->isPhp($path) ? [$path] : [];
        }

        if (!is_dir($path)) {
            return [];
        }

        $files    = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            if ($item->isFile() && $this->isPhp($item->getPathname())) {
                $files[] = $item->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    private function isPhp(string $file): bool
    {
        return str_ends_with($file, '.php') || str_ends_with($file, '.phtml');
    }
}
