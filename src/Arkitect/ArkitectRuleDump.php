<?php

declare(strict_types=1);

namespace LTS\PHPQA\Arkitect;

use ReflectionObject;
use RuntimeException;

/**
 * The child side of the PHPArkitect rule listing, run by
 * `bin/arkitect-rules-dump`: load an entry config with the phar and print what
 * it registered. No code is analysed.
 *
 * It runs in its own process so the phar's classes never enter the lister's.
 *
 * Arkitect gives a rule no accessor for what it says, so the rule's and its
 * expressions' properties are read by reflection. A rule of another shape is
 * still reported, by class name.
 *
 * @internal
 */
final readonly class ArkitectRuleDump
{
    /** Precedes the JSON on stdout, so what an entry config prints is not read as the answer. */
    public const string MARKER = "\n===PHPQACI-ARKITECT-RULES===\n";

    /** Named as text: the class exists only once the phar is loaded. */
    private const string CONFIG_CLASS = 'Arkitect\CLI\Config';

    public static function main(string $phar, string $entryConfig, string $autoload): void
    {
        require_once 'phar://' . $phar . '/vendor/autoload.php';
        if (is_file($autoload)) {
            require_once $autoload;
        }

        echo self::answer(self::instance(self::CONFIG_CLASS), $entryConfig);
    }

    /** The marker and the JSON of every rule the entry config adds to $config. */
    public static function answer(object $config, string $entryConfig): string
    {
        $entry = require $entryConfig;
        if (!\is_callable($entry)) {
            throw new RuntimeException($entryConfig . ' does not return a closure taking the arkitect Config.');
        }

        $entry($config);

        $rules = [];
        foreach (self::objectsFrom($config, 'getClassSetRules') as $classSetRules) {
            $rules = [...$rules, ...self::objectsFrom($classSetRules, 'getRules')];
        }

        return self::MARKER . \Safe\json_encode(self::describe(...$rules), \JSON_THROW_ON_ERROR);
    }

    /**
     * One entry per distinct rule: a rule added to several class sets is one rule.
     *
     * @return list<array{class: string, because: string|null, that: list<string>, should: list<string>}>
     */
    public static function describe(object ...$rules): array
    {
        $described = [];
        foreach ($rules as $rule) {
            $properties = self::properties($rule);
            $because    = $properties['because'] ?? null;
            $entry      = [
                'class'   => $rule::class,
                'because' => \is_string($because) ? $because : null,
                'that'    => self::expressions($properties['thats'] ?? null),
                'should'  => self::expressions($properties['shoulds'] ?? null),
            ];

            $described[\Safe\json_encode($entry, \JSON_THROW_ON_ERROR)] = $entry;
        }

        return array_values($described);
    }

    private static function instance(string $class): object
    {
        return new $class();
    }

    /**
     * What one of arkitect's getters returns; anything but a list of objects means the phar's
     * API is not the one read here, which must not read as "no rules".
     *
     * @return list<object>
     */
    private static function objectsFrom(object $source, string $getter): array
    {
        $call   = [$source, $getter];
        $values = \is_callable($call) ? $call() : null;
        if (!\is_array($values)) {
            throw new RuntimeException($source::class . '::' . $getter . '() did not return a list.');
        }

        $objects = [];
        foreach ($values as $value) {
            if (!\is_object($value)) {
                throw new RuntimeException($source::class . '::' . $getter . '() returned a non-object.');
            }

            $objects[] = $value;
        }

        return $objects;
    }

    /** @return list<string> each expression as `ShortName(arguments)` */
    private static function expressions(mixed $collection): array
    {
        if (!\is_object($collection)) {
            return [];
        }

        $expressions = self::properties($collection)['expressions'] ?? [];
        if (!\is_array($expressions)) {
            return [];
        }

        $described = [];
        foreach ($expressions as $expression) {
            if (!\is_object($expression)) {
                continue;
            }

            $arguments   = array_map(self::value(...), self::properties($expression));
            $described[] = self::shortName($expression) . ([] === $arguments ? '' : '(' . implode(', ', $arguments) . ')');
        }

        return $described;
    }

    private static function value(mixed $value): string
    {
        if (\is_array($value)) {
            return '[' . implode(', ', array_map(self::value(...), $value)) . ']';
        }

        if (\is_string($value)) {
            return '"' . $value . '"';
        }

        return \is_object($value) ? self::shortName($value) : var_export($value, true);
    }

    private static function shortName(object $object): string
    {
        return new ReflectionObject($object)->getShortName();
    }

    /** @return array<array-key, mixed> */
    private static function properties(object $object): array
    {
        $values = [];
        foreach (new ReflectionObject($object)->getProperties() as $property) {
            if (!$property->isStatic() && $property->isInitialized($object)) {
                $values[$property->getName()] = $property->getValue($object);
            }
        }

        return $values;
    }
}
