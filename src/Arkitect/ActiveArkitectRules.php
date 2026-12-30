<?php

declare(strict_types=1);

namespace LTS\PHPQA\Arkitect;

use LTS\PHPQA\Arkitect\Dto\ActiveArkitectRuleDto;
use LTS\PHPQA\Arkitect\Dto\ActiveArkitectRulesDto;
use LTS\PHPQA\PHPStan\RuleDocResolver;
use LTS\PHPQA\Pipeline\Config\ConfigPathResolver;
use LTS\PHPQA\Pipeline\Config\EnvironmentReader;
use LTS\PHPQA\Pipeline\Config\IgnoredPaths;
use LTS\PHPQA\Pipeline\Config\PlatformDetector;
use LTS\PHPQA\Pipeline\Config\ProjectQaConfigReader;
use LTS\PHPQA\Pipeline\Lane\PhpArkitect\ArkitectEnvironment;
use LTS\PHPQA\Pipeline\Process\PhpInvoker;
use LTS\PHPQA\Pipeline\Process\ProcessRunnerInterface;
use LTS\PHPQA\Pipeline\Process\SymfonyProcessRunner;
use RuntimeException;
use Symfony\Component\Console\Output\NullOutput;

/**
 * The PHPArkitect rules the arch lane would run for a project, read from its
 * configuration without analysing code: the entry config the lane resolves is
 * loaded in a child process (see {@see ArkitectRuleDump}) with the
 * environment the lane hands it.
 *
 * A config that cannot be loaded throws; it never reads as "no rules".
 *
 * @internal
 */
final readonly class ActiveArkitectRules
{
    /** Why a project that disables the lane has no rule listed. */
    private const string DISABLED = 'disabled (qa.php withArkitect(false) or useArkitect=0): the phpArkitect lane runs no rule';

    /** An entry config may add nothing, as the shipped one does for a project with no src/. */
    private const string NONE_REGISTERED = 'the entry config registers no rule';

    /** A because clause ending in a bracketed identifier, as every bundled rule's does. */
    private const string BECAUSE_IDENTIFIER = '/\s*\[([A-Za-z][A-Za-z0-9]*\.[A-Za-z0-9]+)\]\s*$/';

    public function __construct(
        private string $qaCiRoot,
        private ProcessRunnerInterface $runner = new SymfonyProcessRunner(new NullOutput()),
    ) {
    }

    /** @throws RuntimeException when the configuration cannot be loaded */
    public function list(string $projectRoot): ActiveArkitectRulesDto
    {
        // Absolute, because the child runs in the root and would resolve a relative one twice.
        $projectRoot = \Safe\realpath($projectRoot);
        $qaConfig    = new ProjectQaConfigReader()->read($projectRoot, $this->qaCiRoot);
        $env         = new EnvironmentReader(EnvironmentReader::fromProcess());
        if (!($qaConfig->useArkitect ?? $env->bool('useArkitect', true))) {
            return new ActiveArkitectRulesDto(note: self::DISABLED);
        }

        $configPaths = new ConfigPathResolver(
            $projectRoot . '/qaConfig',
            $this->qaCiRoot . '/configDefaults',
            new PlatformDetector()->detect($projectRoot),
        );
        $entryConfig = $configPaths->resolve('phparkitect.php');
        if (!is_file($entryConfig)) {
            throw new RuntimeException(\sprintf('No PHPArkitect entry config resolved at %s.', $entryConfig));
        }

        $php = new PhpInvoker(
            $this->runner,
            $env->string('PHP_QA_CI_PHP_EXECUTABLE') ?? 'php',
            $env->string('phpqaMemoryLimit')         ?? '4G',
            $projectRoot . '/var/qa',
        );
        $result = $php->withoutXdebug(
            $this->qaCiRoot . '/bin/arkitect-rules-dump',
            [$this->qaCiRoot . '/vendor-phar/phparkitect.phar', $entryConfig, $projectRoot . '/vendor/autoload.php'],
            $projectRoot,
            new ArkitectEnvironment()->variables(
                $configPaths,
                $projectRoot . '/src',
                $qaConfig instanceof \LTS\PHPQA\Pipeline\Config\Dto\QaConfigDto ? IgnoredPaths::of($qaConfig) : new IgnoredPaths($projectRoot),
                ...($qaConfig->arkitectExcludePaths ?? []),
            ),
            streamOutput: false,
        );

        $marker = strrpos($result->stdout, ArkitectRuleDump::MARKER);
        if (!$result->succeeded() || false === $marker) {
            throw new RuntimeException(\sprintf(
                "Could not load the PHPArkitect config %s (%s), so its rules cannot be listed:\n%s",
                $entryConfig,
                $result->describeExit(),
                rtrim($result->output),
            ));
        }

        $rules = $this->rules(substr($result->stdout, $marker + \strlen(ArkitectRuleDump::MARKER)), $projectRoot);

        return new ActiveArkitectRulesDto($entryConfig, [] === $rules ? self::NONE_REGISTERED : null, $rules);
    }

    /** @return list<ActiveArkitectRuleDto> */
    private function rules(string $json, string $projectRoot): array
    {
        $resolver = new RuleDocResolver($this->qaCiRoot, $projectRoot);
        $indexed  = $resolver->identifiers();

        /** @var list<array{class: string, because: string|null, that: list<string>, should: list<string>}> $described */
        $described = \Safe\json_decode($json, true);

        $rules = [];
        foreach ($described as $rule) {
            $because    = $rule['because'];
            $identifier = null;
            $clause     = $because ?? $rule['class'];
            if (1 === \Safe\preg_match(self::BECAUSE_IDENTIFIER, $clause, $match) && isset($match[0], $match[1])) {
                $identifier = $match[1];
                $clause     = substr($clause, 0, -\strlen($match[0]));
            }

            $entry = null !== $identifier && \in_array($identifier, $indexed, true) ? $resolver->resolve($identifier) : null;

            $rules[] = new ActiveArkitectRuleDto(
                $identifier,
                $entry->summary ?? $clause,
                $because,
                $entry?->docPath,
                $rule['that'],
                $rule['should'],
            );
        }

        return $rules;
    }
}
