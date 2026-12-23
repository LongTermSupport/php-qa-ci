<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Dto;

/**
 * One call that may be a creation: a static call or a `new` whose class is statically
 * known, read by {@see \LTS\PHPQA\PHPStan\Rules\ResourceReleaseScanner}. Whether it is a
 * creation is decided later, from the called method's teardown attribute.
 *
 * @internal
 */
final readonly class CreatorCallDto
{
    private const string CONSTRUCTOR = '__construct';

    public function __construct(
        public string $className,
        public string $methodName,
        public int $startLine,
        public int $endLine,
    ) {
    }

    public function describe(): string
    {
        if (0 === strcasecmp(self::CONSTRUCTOR, $this->methodName)) {
            return \sprintf('new %s()', $this->className);
        }

        return \sprintf('%s::%s()', $this->className, $this->methodName);
    }

    public function spans(int $line): bool
    {
        return $line >= $this->startLine && $line <= $this->endLine;
    }
}
