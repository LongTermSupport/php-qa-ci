<?php

declare(strict_types=1);

namespace LTS\PHPQA\Changelog;

/**
 * The PHPStan rules a range added to a project's rules-default.neon, the file of
 * rules every consumer of the project runs. A rule newly listed there can fail a
 * consumer that passed. A file missing on one side has no earlier contract.
 *
 * @api
 */
final readonly class DefaultRuleChanges
{
    /**
     * A rule class named as a list item or as a service's `class:`, with or without a
     * trailing comment; collectors and other services are not rules.
     */
    private const string LISTED_RULE = '/^\s*(?:-\s+(?:class:\s*)?|class:\s*)([\w\\\]+Rule)\s*(?:#.*)?$/';

    /** @return list<string> the class of each rule listed now and not at the base */
    public function added(?string $baseNeon, ?string $headNeon): array
    {
        if (null === $baseNeon || null === $headNeon) {
            return [];
        }

        // By class, so a rule moved between the two forms is not a new one.
        return array_values(array_diff($this->listed($headNeon), $this->listed($baseNeon)));
    }

    /** @return list<string> */
    private function listed(string $neon): array
    {
        $rules = [];
        foreach (explode("\n", $neon) as $line) {
            if (1 === \Safe\preg_match(self::LISTED_RULE, rtrim($line), $matches) && isset($matches[1])) {
                $rules[] = $matches[1];
            }
        }

        return $rules;
    }
}
