<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane\Infection\Dto;

use InvalidArgumentException;

/**
 * Which share of a run's mutants this job judges: `infectionShard=2/4` is the
 * second of four.
 *
 * @internal
 */
final readonly class InfectionShardDto
{
    private const string SHAPE = '#\A([1-9]\d*)/([1-9]\d*)\z#';

    public function __construct(public int $index, public int $count)
    {
        if ($index < 1 || $index > $count) {
            throw new InvalidArgumentException(\sprintf('infectionShard names shard %d of %d, which does not exist', $index, $count));
        }
    }

    /** @throws InvalidArgumentException when the value is not `<shard>/<shards>` */
    public static function fromString(string $value): self
    {
        if (1 !== \Safe\preg_match(self::SHAPE, $value, $matches) || !isset($matches[1], $matches[2])) {
            throw new InvalidArgumentException(\sprintf('infectionShard must be <shard>/<shards>, such as 1/4, not "%s"', $value));
        }

        return new self((int)$matches[1], (int)$matches[2]);
    }

    public function label(): string
    {
        return $this->index . '/' . $this->count;
    }

    public function reportName(): string
    {
        return \sprintf('shard-%d-of-%d.json', $this->index, $this->count);
    }
}
