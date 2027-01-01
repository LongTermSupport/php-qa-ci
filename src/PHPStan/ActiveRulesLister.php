<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan;

use InvalidArgumentException;
use LTS\PHPQA\Arkitect\ActiveArkitectRules;
use LTS\PHPQA\Arkitect\Dto\ActiveArkitectRulesDto;
use LTS\PHPQA\PHPStan\Dto\ActiveDefencesListingDto;
use LTS\PHPQA\PHPStan\Dto\ActiveRuleEntryDto;
use LTS\PHPQA\PHPStan\Dto\PipelineLaneDto;
use LTS\PHPQA\PHPStan\Dto\ProjectRecordEntryDto;
use LTS\PHPQA\PHPStan\ProjectRecord\NeonIncludeChain;
use LTS\PHPQA\PHPStan\Rules\RuleIdentifierInterface;
use LTS\PHPQA\Pipeline\Config\PipelineConfigLoader;
use LTS\PHPQA\Pipeline\Runner\TrackedTreeWatch;
use LTS\PHPQA\Pipeline\Tool\Dto\ToolDefinitionDto;
use LTS\PHPQA\Pipeline\Tool\PipelineBuilder;
use LTS\PHPQA\Pipeline\Tool\ToolGateEnum;
use Nette\Neon\Neon;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use RuntimeException;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Lists the PHPStan-driven defences active in a project and its project
 * record (ignoreErrors), WITHOUT running PHPStan. Resolves the project's
 * phpstan.neon the same way the pipeline's ConfigPathResolver does, follows
 * `includes:` through {@see NeonIncludeChain} (the walk the justification lane
 * uses, so the record listed is the record checked; an include that cannot be
 * followed is an error), collects every class under `rules:`
 * and every `phpstan.rules.rule`-tagged service, resolves each rule's
 * identifier via RuleDocResolver where it declares one, and always lists the
 * php-qa-ci pipeline's always-on lanes alongside them. The PHPArkitect rules
 * come from {@see ActiveArkitectRules}.
 *
 * One lane is deliberately not surfaced in the pipeline-lanes listing: phpstan
 * itself, because the rules listing already covers it in far more detail, rule
 * by rule. That is a content decision about a redundant entry, not a curated
 * subset of which lanes count as active defences; every other registered tool
 * is listed (toolchain-spec clause 7.1).
 *
 * @internal
 */
final readonly class ActiveRulesLister
{
    private const string TAG = 'phpstan.rules.rule';

    private const string PIPELINE_LANE_NAME_TO_EXCLUDE = 'phpstan';

    private const string IDENTIFIER_LINE = '      identifier: %s%s';

    private const string DOC_LINE = '      doc:        %s%s';

    private const string NO_PAGE = 'no documentation page';

    private const array OWN_CLASS_KEYWORDS = ['self', 'static'];

    /** @param OutputInterface $warnings where a rule whose identifier cannot be read or resolved is noted */
    public function __construct(
        private string $qaCiRoot,
        private OutputInterface $warnings,
        private NeonIncludeChain $includeChain = new NeonIncludeChain(),
        private InstalledPhpstanExtensions $installedExtensions = new InstalledPhpstanExtensions(),
    ) {
    }

    public function list(string $projectRoot): ActiveDefencesListingDto
    {
        $configPath = $this->resolveConfigPath($projectRoot);

        $ruleClasses        = [];
        $ignoreErrorEntries = [];
        $seen               = [];
        $this->collectFromNeonTree($configPath, $projectRoot, $ruleClasses, $ignoreErrorEntries, $seen);
        $docs = new RuleDocResolver($this->qaCiRoot, $projectRoot);
        foreach ($docs->declarationProblems() as $problem) {
            $this->warnings->writeln('ActiveRulesLister: ' . $problem);
        }

        $rules = array_map(fn (string $ruleClass): ActiveRuleEntryDto => $this->resolveRuleEntry($ruleClass, $docs), $ruleClasses);

        if ($this->installedExtensions->isUngenerated($projectRoot)) {
            $this->warnings->writeln(
                "ActiveRulesLister: phpstan/extension-installer's GeneratedConfig.php lists no extensions, so the bundled rule tiers "
                . 'are missing from this listing; run it again after phpstan/extension-installer has run (composer install or update).',
            );
        }

        foreach ($this->installedExtensions->includes($projectRoot) as $package => $includes) {
            foreach ($includes as $include) {
                $extensionRules = [];
                $this->collectFromNeonTree($include, $projectRoot, $extensionRules, $ignoreErrorEntries, $seen);
                foreach ($extensionRules as $ruleClass) {
                    $entry   = $this->resolveRuleEntry($ruleClass, $docs);
                    $rules[] = new ActiveRuleEntryDto($entry->ruleClass, $entry->identifier, $entry->summary, $entry->docPath, $package);
                }
            }
        }

        return new ActiveDefencesListingDto(
            $configPath,
            $rules,
            $this->pipelineLanes($projectRoot, $docs),
            $ignoreErrorEntries,
            new ActiveArkitectRules($this->qaCiRoot)->list($projectRoot),
        );
    }

    public function renderText(ActiveDefencesListingDto $listing): string
    {
        $out = "Active defences (from {$listing->configPath})\n\n";

        $out .= "PHPStan rules:\n";
        if ([] === $listing->rules) {
            $out .= "  (none)\n";
        }

        foreach ($listing->rules as $rule) {
            $identifier = $rule->identifier ?? 'not declared';
            $summary    = $rule->summary    ?? $this->missingSummary($rule);
            $docRoute   = $rule->docPath    ?? (null === $rule->package
                ? self::NO_PAGE
                : \sprintf('documented by %s; its findings carry PHPStan identifiers, which bin/rule-doc routes', $rule->package));
            $out .= \sprintf('  - %s%s', $rule->ruleClass, PHP_EOL);
            if (null !== $rule->package) {
                $out .= \sprintf('      from:       %s (phpstan/extension-installer)%s', $rule->package, PHP_EOL);
            }

            $out .= \sprintf(self::IDENTIFIER_LINE, $identifier, PHP_EOL);
            $out .= \sprintf('      summary:    %s%s', $summary, PHP_EOL);
            $out .= \sprintf(self::DOC_LINE, $docRoute, PHP_EOL);
        }

        $out .= $this->arkitectText($listing->arkitect);

        $out .= "\nPipeline lanes (every lane bin/qa registers, minus phpstan — covered above):\n";
        foreach ($listing->pipelineLanes as $lane) {
            $phase = $lane->phase ?? 'no phase recorded';
            $out .= \sprintf('  - %s [%s]: %s%s', $lane->name, $phase, $lane->summary, PHP_EOL);
            // A phase runner is not a defence: it has no identifier and documents
            // nothing of its own, so the reader is not told to go looking for a page.
            if (null !== $lane->identifier) {
                $out .= \sprintf(self::IDENTIFIER_LINE, $lane->identifier, PHP_EOL);
                $out .= \sprintf(self::DOC_LINE, $lane->docPath ?? self::NO_PAGE, PHP_EOL);
            }

            if (null !== $lane->optInVariable) {
                $out .= \sprintf('      opt-in:     gated on %s%s', $lane->optInVariable, PHP_EOL);
            }
        }

        $out .= "\nProject record (ignoreErrors):\n";
        if ([] === $listing->projectRecord) {
            $out .= "  (none)\n";
        }

        foreach ($listing->projectRecord as $entry) {
            $out .= '  -';
            if (null !== $entry->identifier) {
                $out .= ' identifier: ' . $entry->identifier;
            }

            if (null !== $entry->path) {
                $out .= ' path: ' . $entry->path;
            }

            if (null !== $entry->count) {
                $out .= ' count: ' . $entry->count;
            }

            if (null !== $entry->message) {
                $out .= ' message: ' . $entry->message;
            }

            if (null !== $entry->raw) {
                $out .= ' raw: ' . $entry->raw;
            }

            $out .= "\n";
            $out .= '      justification: ' . ($entry->justification ?? '(none recorded)') . "\n";
        }

        return $out;
    }

    public function renderJson(ActiveDefencesListingDto $listing): string
    {
        $rules = array_map(static fn (ActiveRuleEntryDto $rule): array => [
            'ruleClass'  => $rule->ruleClass,
            'identifier' => $rule->identifier,
            'summary'    => $rule->summary,
            'docPath'    => $rule->docPath,
            'package'    => $rule->package,
        ], $listing->rules);

        $lanes = array_map(static fn (PipelineLaneDto $lane): array => [
            'name'          => $lane->name,
            'identifier'    => $lane->identifier,
            'summary'       => $lane->summary,
            'phase'         => $lane->phase,
            'optInVariable' => $lane->optInVariable,
            'docPath'       => $lane->docPath,
        ], $listing->pipelineLanes);

        $projectRecord = array_map(static fn (ProjectRecordEntryDto $entry): array => [
            'identifier'    => $entry->identifier,
            'message'       => $entry->message,
            'path'          => $entry->path,
            'count'         => $entry->count,
            'raw'           => $entry->raw,
            'justification' => $entry->justification,
        ], $listing->projectRecord);

        return \Safe\json_encode([
            'configPath'    => $listing->configPath,
            'rules'         => $rules,
            'arkitect'      => [
                'configPath' => $listing->arkitect->configPath,
                'note'       => $listing->arkitect->note,
                'rules'      => $listing->arkitect->rules,
            ],
            'pipelineLanes' => $lanes,
            'projectRecord' => $projectRecord,
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES);
    }

    private function missingSummary(ActiveRuleEntryDto $rule): string
    {
        if (null === $rule->identifier) {
            return 'no summary (no identifier constant found)';
        }

        return null === $rule->package
            ? 'no summary (the identifier is in no index; a project lists its own in qaConfig/rule-docs.json)'
            : \sprintf('no summary (%s documents its own identifiers)', $rule->package);
    }

    private function arkitectText(ActiveArkitectRulesDto $arkitect): string
    {
        $from = null === $arkitect->configPath ? '' : " (from {$arkitect->configPath})";
        $out  = "\nPHPArkitect rules{$from}:\n";
        if ([] === $arkitect->rules) {
            $out .= \sprintf('  (%s)%s', $arkitect->note ?? 'none', PHP_EOL);
        }

        foreach ($arkitect->rules as $rule) {
            $out .= \sprintf('  - %s%s', $rule->because ?? $rule->summary, PHP_EOL);
            $out .= \sprintf(self::IDENTIFIER_LINE, $rule->identifier ?? 'not declared', PHP_EOL);
            $out .= \sprintf('      that:       %s%s', implode(' and ', $rule->that), PHP_EOL);
            $out .= \sprintf('      should:     %s%s', implode(' and ', $rule->should), PHP_EOL);
            $out .= \sprintf(self::DOC_LINE, $rule->docPath ?? self::NO_PAGE, PHP_EOL);
        }

        return $out;
    }

    private function resolveConfigPath(string $projectRoot): string
    {
        $projectPath = $projectRoot . '/qaConfig/phpstan.neon';
        if (is_file($projectPath)) {
            return $projectPath;
        }

        $defaultPath = $this->qaCiRoot . '/configDefaults/generic/phpstan.neon';
        if (is_file($defaultPath)) {
            return $defaultPath;
        }

        throw new InvalidArgumentException(\sprintf(
            'Could not resolve a phpstan.neon for project "%s" — neither %s nor the shipped default %s exists.',
            $projectRoot,
            $projectPath,
            $defaultPath,
        ));
    }

    /**
     * Every pipeline lane, derived from the pipeline bin/qa builds for this
     * project: the shipped one with qaConfig/pipeline.php applied
     * (toolchain-spec clause 7.2: never a hand-maintained document that happens
     * to describe the configuration; clause 7.1: every lane bin/qa runs is a
     * listed defence, not a phase-filtered subset). Every registered tool is a
     * lane, in registry order, other than phpstan itself (already covered by the
     * rule listing above — see PIPELINE_LANE_NAME_TO_EXCLUDE).
     *
     * A lane's identifier is the one its ToolInterface prints; a lane with no
     * implementation is listed without one rather than guessed.
     *
     * @return list<PipelineLaneDto>
     */
    private function pipelineLanes(string $projectRoot, RuleDocResolver $docs): array
    {
        try {
            $pipeline = new PipelineConfigLoader(new NullOutput())->apply(PipelineBuilder::defaults(), $projectRoot . '/qaConfig')->build();
        } catch (Throwable $throwable) {
            // bin/rules reports a RuntimeException by its message; a missing class is an Error.
            throw new RuntimeException('qaConfig/' . PipelineConfigLoader::FILE . ' could not be applied: ' . $throwable->getMessage(), 0, $throwable);
        }

        $lanes = [];
        foreach ($pipeline->registry->all() as $definition) {
            if (self::PIPELINE_LANE_NAME_TO_EXCLUDE === $definition->name) {
                continue;
            }

            $tool       = $pipeline->tools[$definition->name] ?? null;
            $identifier = $tool?->identifier();
            $lanes[]    = new PipelineLaneDto(
                $definition->name,
                $identifier,
                $definition->description,
                $definition->phase,
                $this->optInVariable($definition),
                $this->laneDocPath($identifier, $docs),
            );
        }

        $lanes[] = new PipelineLaneDto(
            'trackedFilesUnchanged',
            TrackedTreeWatch::IDENTIFIER,
            'a read-only run leaves the git-tracked files as it found them; a check of the run, not a lane',
            null,
            null,
            $this->laneDocPath(TrackedTreeWatch::IDENTIFIER, $docs),
        );

        return $lanes;
    }

    /**
     * The page a lane's identifier resolves to, or null.
     *
     * Unlike a rule, a lane that does not resolve is not worth a warning on STDERR:
     * a phase runner has no identifier at all, and a lane with an identifier but no
     * page is a gap the listing itself reports, in the row where a reader looking
     * for that page will actually be looking.
     */
    private function laneDocPath(?string $identifier, RuleDocResolver $docs): ?string
    {
        if (null === $identifier) {
            return null;
        }

        return $docs->docPathFor($identifier);
    }

    /**
     * A lane's opt-in variable, derived only from what the registry states: the
     * Infection gate is `useInfection`; a description that names a `useXxx`
     * variable (e.g. "useArkitect=0 to disable") is taken at its word. Null,
     * never a guess, otherwise.
     */
    private function optInVariable(ToolDefinitionDto $definition): ?string
    {
        if (ToolGateEnum::Infection === $definition->gate) {
            return 'useInfection';
        }

        if (1 === \Safe\preg_match('/\buse[A-Z]\w*/', $definition->description, $matches) && isset($matches[0])) {
            return $matches[0];
        }

        return null;
    }

    /**
     * @param list<string>                $ruleClasses        accumulator, by reference
     * @param list<ProjectRecordEntryDto> $ignoreErrorEntries accumulator, by reference
     * @param array<array-key, true>      $seen               files already read, by reference, so a file
     *                                                        reached twice contributes once
     */
    private function collectFromNeonTree(string $neonPath, string $projectRoot, array &$ruleClasses, array &$ignoreErrorEntries, array &$seen): void
    {
        $chain = $this->includeChain->resolve($neonPath, $projectRoot);
        if ([] !== $chain->problems) {
            throw new RuntimeException('Cannot read the PHPStan configuration in full: ' . implode('; ', $chain->problems));
        }

        foreach ($chain->files as $file) {
            if (isset($seen[$file->path])) {
                continue;
            }

            $seen[$file->path] = true;
            $decoded           = Neon::decode($file->neon);
            if (\is_array($decoded)) {
                $this->collectFromNeon($decoded, $file->neon, $ruleClasses, $ignoreErrorEntries);
            }
        }
    }

    /**
     * @param array<array-key, mixed>     $decoded
     * @param list<string>                $ruleClasses        accumulator, by reference
     * @param list<ProjectRecordEntryDto> $ignoreErrorEntries accumulator, by reference
     */
    private function collectFromNeon(array $decoded, string $raw, array &$ruleClasses, array &$ignoreErrorEntries): void
    {
        foreach ($this->entriesOf($decoded, 'rules') as $ruleClass) {
            if (\is_string($ruleClass)) {
                $ruleClasses[] = $ruleClass;
            }
        }

        foreach ($this->entriesOf($decoded, 'services') as $service) {
            $class = $this->entriesOf($service, 'class')[0] ?? null;
            if (\in_array(self::TAG, $this->entriesOf($service, 'tags'), true) && \is_string($class)) {
                $ruleClasses[] = $class;
            }
        }

        // A rule tagged behind a parameter (phpstan-strict-rules registers every rule
        // this way) is listed as active: the condition is not evaluated, because that
        // needs PHPStan's merged parameters, and such switches default to on.
        foreach ($this->entriesOf($decoded, 'conditionalTags') as $ruleClass => $tags) {
            if (\is_string($ruleClass) && \is_array($tags) && \array_key_exists(self::TAG, $tags)) {
                $ruleClasses[] = $ruleClass;
            }
        }

        foreach ($this->entriesOf($this->entriesOf($decoded, 'parameters'), 'ignoreErrors') as $ignoreError) {
            $ignoreErrorEntries[] = $this->parseIgnoreError($ignoreError, $raw);
        }
    }

    /**
     * A section's entries under `$key`, written plainly or with the `!` mark.
     * A scalar, as in `class: Foo`, is one entry.
     *
     * @return array<array-key, mixed>
     */
    private function entriesOf(mixed $section, string $key): array
    {
        $entries = [];
        foreach ($this->includeChain->valuesOf($section, $key) as $value) {
            $entries = array_merge($entries, (array)$value);
        }

        return $entries;
    }

    private function parseIgnoreError(mixed $entry, string $rawNeonText): ProjectRecordEntryDto
    {
        if (\is_string($entry)) {
            return new ProjectRecordEntryDto(
                identifier: null,
                message: null,
                path: null,
                count: null,
                raw: $entry,
                justification: $this->justificationAbove($entry, $rawNeonText),
            );
        }

        $entryArray = \is_array($entry) ? $entry : [];

        $identifier = \is_string($entryArray['identifier'] ?? null) ? $entryArray['identifier'] : null;
        $message    = \is_string($entryArray['message'] ?? null) ? $entryArray['message'] : null;
        $path       = \is_string($entryArray['path'] ?? null) ? $entryArray['path'] : null;
        $count      = \is_int($entryArray['count'] ?? null) ? $entryArray['count'] : null;

        $anchor = $identifier ?? $message ?? $path;

        return new ProjectRecordEntryDto(
            identifier: $identifier,
            message: $message,
            path: $path,
            count: $count,
            raw: null,
            justification: null === $anchor ? null : $this->justificationAbove($anchor, $rawNeonText),
        );
    }

    /**
     * Recovers a `#` comment sitting directly above the line that contains
     * $needle in the raw neon text — the neon parser strips comments, so this
     * is read from the source text separately.
     */
    private function justificationAbove(string $needle, string $rawNeonText): ?string
    {
        if ('' === $needle) {
            return null;
        }

        $lines = explode("\n", $rawNeonText);
        foreach ($lines as $index => $line) {
            if (!str_contains($line, $needle)) {
                continue;
            }

            for ($cursor = $index - 1; $cursor >= 0; --$cursor) {
                $candidate = trim($lines[$cursor]);
                if ('' === $candidate) {
                    continue;
                }

                if (str_starts_with($candidate, '#')) {
                    return trim(ltrim($candidate, '# '));
                }

                if ('-' === $candidate) {
                    // A bare list-item marker line; the comment (if any) sits
                    // above it, not above this entry's first property line.
                    continue;
                }

                break;
            }

            break;
        }

        return null;
    }

    private function resolveRuleEntry(string $ruleClass, RuleDocResolver $docs): ActiveRuleEntryDto
    {
        $identifier = $this->identifierOf($ruleClass);
        if (null === $identifier) {
            return new ActiveRuleEntryDto($ruleClass, null, null, null);
        }

        try {
            $entry = $docs->resolve($identifier);
        } catch (InvalidArgumentException $invalidArgumentException) {
            // Only this package's identifiers are certain to be a gap when unindexed:
            // an extension documents its own, and a project need not keep an index.
            if (str_starts_with($identifier, RuleIdentifierInterface::PREFIX . '.')) {
                $this->warnings->writeln(
                    \sprintf('ActiveRulesLister: %s declares identifier "%s" but it did not ', $ruleClass, $identifier)
                    . \sprintf('resolve against the doc index: %s', $invalidArgumentException->getMessage()),
                    OutputInterface::OUTPUT_RAW,
                );
            }

            return new ActiveRuleEntryDto($ruleClass, $identifier, null, null);
        }

        return new ActiveRuleEntryDto($ruleClass, $identifier, $entry->summary, $entry->docPath);
    }

    private function resolvedClassName(Node $classNode): ?string
    {
        if (!$classNode instanceof Node\Name) {
            return null;
        }

        if (\in_array($classNode->toString(), self::OWN_CLASS_KEYWORDS, true)) {
            return $classNode->toString();
        }

        $resolved = $classNode->getAttribute('resolvedName');

        return $resolved instanceof Node\Name ? $resolved->toString() : $classNode->toString();
    }

    /**
     * Reads a rule's identifier WITHOUT loading the rule class — loading it
     * would require the PHPStan API (PHPStan\Rules\Rule etc), which is only
     * available inside the vendored phpstan.phar, not on the ordinary autoload
     * path this lister runs on. The file is located via the Composer
     * autoloader's PSR-4 resolution (findFile — does not execute the file) and
     * parsed with nikic/php-parser.
     *
     * The identifier is the IDENTIFIER class constant, or else whatever
     * `self::` or `static::` constant the class hands to an `identifier()` call.
     * Only a string literal, a `Foo::BAR` fetch of another class's own string
     * constant (resolved the same file-parsing way, one level deep — this is
     * how every bundled rule expresses RuleIdentifierInterface::PREFIX), and
     * `.`-concatenations of those are understood. Anything more dynamic
     * resolves to null (rule listed, identifier "not declared") rather than
     * guessed.
     */
    private function identifierOf(string $ruleClass): ?string
    {
        $file = $this->classFilePath($ruleClass);
        if (null === $file) {
            return null;
        }

        $ast = $this->parsed($file, $ruleClass, 'IDENTIFIER');

        return $this->constantIn($file, $ruleClass, 'IDENTIFIER', ...$ast)
            ?? $this->builderIdentifierIn($file, $ruleClass, ...$ast);
    }

    private function builderIdentifierIn(string $file, string $class, Node ...$ast): ?string
    {
        foreach (new NodeFinder()->findInstanceOf($ast, Node\Expr\MethodCall::class) as $call) {
            if (!$call->name instanceof Node\Identifier || 'identifier' !== $call->name->toString()) {
                continue;
            }

            $first    = $call->args[0] ?? null;
            $argument = $first instanceof Node\Arg ? $first->value : null;
            if (
                $argument instanceof Node\Expr\ClassConstFetch
                && $argument->class instanceof Node\Name
                && \in_array($argument->class->toString(), self::OWN_CLASS_KEYWORDS, true)
            ) {
                return $this->evaluateConstExpr($argument, \dirname($file), $class);
            }
        }

        return null;
    }

    private function classFilePath(string $class): ?string
    {
        foreach (spl_autoload_functions() as $autoloader) {
            if (\is_array($autoloader) && $autoloader[0] instanceof \Composer\Autoload\ClassLoader) {
                $path = $autoloader[0]->findFile($class);
                if (\is_string($path)) {
                    return $path;
                }
            }
        }

        return null;
    }

    /**
     * A file's statements with `use`-imported short class names resolved, so a
     * constant fetch on one can be located through the autoloader; none when the
     * file is missing or does not parse.
     *
     * @return list<Node>
     */
    private function parsed(string $file, string $class, string $constantName): array
    {
        if (!is_file($file)) {
            return [];
        }

        try {
            $ast = new ParserFactory()->createForNewestSupportedVersion()->parse(\Safe\file_get_contents($file));
        } catch (Throwable $throwable) {
            $this->warnings->writeln(
                \sprintf('ActiveRulesLister: could not parse %s while resolving %s::%s: %s', $file, $class, $constantName, $throwable->getMessage()),
                OutputInterface::OUTPUT_RAW,
            );

            return [];
        }

        $ast ??= [];
        new NodeTraverser(new NameResolver())->traverse($ast);

        return array_values($ast);
    }

    private function constantValueFromFile(string $file, string $class, string $constantName): ?string
    {
        return $this->constantIn($file, $class, $constantName, ...$this->parsed($file, $class, $constantName));
    }

    private function constantIn(string $file, string $class, string $constantName, Node ...$ast): ?string
    {
        $finder = new NodeFinder();
        /** @var Node\Stmt\ClassConst|null $constNode */
        $constNode = $finder->findFirst($ast, static function (Node $node) use ($constantName): bool {
            if (!$node instanceof Node\Stmt\ClassConst) {
                return false;
            }

            return array_any($node->consts, static fn (Node\Const_ $const): bool => $const->name->toString() === $constantName);
        });

        if (null === $constNode) {
            return null;
        }

        foreach ($constNode->consts as $const) {
            if ($const->name->toString() === $constantName) {
                return $this->evaluateConstExpr($const->value, \dirname($file), $class);
            }
        }

        return null;
    }

    private function evaluateConstExpr(Node\Expr $expr, string $dir, string $class): ?string
    {
        if ($expr instanceof Node\Scalar\String_) {
            return $expr->value;
        }

        if ($expr instanceof Node\Expr\BinaryOp\Concat) {
            $left  = $this->evaluateConstExpr($expr->left, $dir, $class);
            $right = $this->evaluateConstExpr($expr->right, $dir, $class);

            return (null === $left || null === $right) ? null : $left . $right;
        }

        if ($expr instanceof Node\Expr\ClassConstFetch && $expr->name instanceof Node\Identifier) {
            $targetClassName = $this->resolvedClassName($expr->class);
            if (null === $targetClassName) {
                return null;
            }

            $targetClass = \in_array($targetClassName, self::OWN_CLASS_KEYWORDS, true) ? $class : $targetClassName;
            $targetFile  = $this->classFilePath($targetClass);
            if (null === $targetFile) {
                return null;
            }

            return $this->constantValueFromFile($targetFile, $targetClass, $expr->name->toString());
        }

        return null;
    }
}
