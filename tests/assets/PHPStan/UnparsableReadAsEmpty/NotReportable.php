<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\UnparsableReadAsEmpty;

use InvalidArgumentException;

/** Every guard here leaves the caller able to tell unparsable from empty. */
final class NotReportable
{
    /** @return array<array-key, mixed>|null */
    public function nullIsNotAnEmptyDocument(string $contents): ?array
    {
        if (!json_validate($contents)) {
            return null;
        }

        return [];
    }

    /** @return array<array-key, mixed> */
    public function thrown(string $contents): array
    {
        if (!json_validate($contents)) {
            throw new InvalidArgumentException('not JSON: ' . json_last_error_msg());
        }

        return [];
    }

    /**
     * @param list<string> $problems
     *
     * @return array<array-key, mixed>
     */
    public function saidBeforeReturning(string $contents, array &$problems): array
    {
        if (!json_validate($contents)) {
            $problems[] = 'not JSON';

            return [];
        }

        return ['read' => true];
    }

    /** @return array<array-key, mixed> */
    public function anotherCondition(string $contents): array
    {
        if ('' === $contents) {
            return [];
        }

        return json_validate($contents) ? [] : ['unreadable' => $contents];
    }
}
