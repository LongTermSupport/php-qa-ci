<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane\Infection;

use JsonException;

/**
 * The ids of the mutants Infection's JSON log lists, sorted, one per entry.
 * Skipped mutants are counted but not listed, and Infection leaves them out of
 * its scores; any other difference between the list and the count is refused,
 * since a mutant missing here would be judged by no shard.
 *
 * @internal
 */
final readonly class MutantListing
{
    /** The keys of the log holding one entry per mutant, by outcome. */
    private const array OUTCOMES = ['escaped', 'timeouted', 'killed', 'killedByStaticAnalysis', 'errored', 'syntaxErrors', 'uncovered', 'ignored'];

    /**
     * @return list<string>
     *
     * @throws JsonException when the log does not list every mutant it counts
     */
    public function ids(string $jsonLog): array
    {
        $log     = \Safe\json_decode($jsonLog, true, flags: \JSON_THROW_ON_ERROR);
        $log     = \is_array($log) ? $log : [];
        $stats   = \is_array($log['stats'] ?? null) ? $log['stats'] : [];
        $total   = $stats['totalMutantsCount'] ?? null;
        $skipped = $stats['skippedCount']      ?? null;
        if (!\is_int($total) || !\is_int($skipped)) {
            throw new JsonException('the Infection JSON log has no mutant counts');
        }

        $ids = [];
        foreach (self::OUTCOMES as $outcome) {
            foreach (\is_array($log[$outcome] ?? null) ? $log[$outcome] : [] as $entry) {
                $id = \is_array($entry) ? ($entry['id'] ?? null) : null;
                if (!\is_string($id)) {
                    throw new JsonException(\sprintf('a "%s" entry in the Infection JSON log has no id', $outcome));
                }

                $ids[] = $id;
            }
        }

        if (\count($ids) !== $total - $skipped) {
            throw new JsonException(\sprintf('the Infection JSON log lists %d mutant(s) and counts %d', \count($ids), $total - $skipped));
        }

        sort($ids, \SORT_STRING);

        return $ids;
    }
}
