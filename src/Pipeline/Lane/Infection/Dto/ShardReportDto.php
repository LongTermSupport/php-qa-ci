<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane\Infection\Dto;

use JsonException;

/**
 * What one shard judged, written for the combine step: the run it saw
 * (`listDigest` and `listed`), how many of its mutants were its own
 * (`assigned`), the counts Infection scores from, and the floors to apply.
 *
 * @internal
 */
final readonly class ShardReportDto
{
    public function __construct(
        public int $index,
        public int $count,
        public string $listDigest,
        public int $listed,
        public int $assigned,
        public int $detected,
        public int $tested,
        public int $testedCovered,
        public int $judged,
        public int $vacuous,
        public int $minMsi,
        public int $minCoveredMsi,
        public bool $passesWithNoMutant,
    ) {
    }

    /** @throws JsonException when the text is not a complete shard report */
    public static function fromJson(string $json): self
    {
        $data = \Safe\json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        $data = \is_array($data) ? $data : [];

        $number = static function (string $key) use ($data): int {
            $value = $data[$key] ?? null;

            return \is_int($value) ? $value : throw new JsonException(\sprintf('the shard report has no count "%s"', $key));
        };
        $digest = $data['listDigest']         ?? null;
        $none   = $data['passesWithNoMutant'] ?? null;
        if (!\is_string($digest) || !\is_bool($none)) {
            throw new JsonException('the shard report has no "listDigest" or "passesWithNoMutant"');
        }

        return new self(
            $number('index'),
            $number('count'),
            $digest,
            $number('listed'),
            $number('assigned'),
            $number('detected'),
            $number('tested'),
            $number('testedCovered'),
            $number('judged'),
            $number('vacuous'),
            $number('minMsi'),
            $number('minCoveredMsi'),
            $none,
        );
    }

    public function toJson(): string
    {
        return \Safe\json_encode(get_object_vars($this), \JSON_PRETTY_PRINT) . "\n";
    }
}
