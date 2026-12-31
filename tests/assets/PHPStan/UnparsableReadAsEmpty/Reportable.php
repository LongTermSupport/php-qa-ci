<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\UnparsableReadAsEmpty;

/** Every guard here answers an unparsable document as an empty one. */
final class Reportable
{
    /** @return array<array-key, mixed> */
    public function guard(string $contents): array
    {
        if (!json_validate($contents)) {
            return [];
        }

        return ['read' => true];
    }

    /** @return array<array-key, mixed> */
    public function guardAmongOtherConditions(string $contents): array
    {
        if ('' === $contents || !json_validate($contents)) {
            return [];
        }

        return ['read' => true];
    }

    /** @return array<array-key, mixed> */
    public function ternary(string $contents): array
    {
        return json_validate($contents) ? ['read' => true] : [];
    }

    /** @return array<array-key, mixed> */
    public function negatedTernary(string $contents): array
    {
        return !json_validate($contents) ? [] : ['read' => true];
    }

    /** @return array<array-key, mixed> */
    public function guardWithATrailingComment(string $contents): array
    {
        if (!json_validate($contents)) {
            return [];
            // The comment is a statement of its own to the parser.
        }

        return ['read' => true];
    }
}
