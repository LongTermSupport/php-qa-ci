<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\NumericStringArrayKey;

/**
 * A write keyed by the key variable of a foreach, followed in the loop body by
 * an operation that does or does not write that variable. Analysed, never run.
 * A method named rebinds* is reported; one named keeps* is not.
 */
final class KillsCRebind
{
    /** @var array<string, int> */
    private array $counts = [];

    /** @param array<string, int> $rows */
    public function rebindsByConcatAssignment(array $rows): void
    {
        foreach ($rows as $k => $v) {
            $this->counts[$k] = 1;
            $k .= 'x';
        }
    }

    /** @param array<string, int> $rows */
    public function rebindsByAssignment(array $rows, string $other): void
    {
        foreach ($rows as $k => $v) {
            $this->counts[$k] = 1;
            $k = $other;
        }
    }

    /** @param array<string, int> $rows */
    public function rebindsByReferenceAssignment(array $rows, string $other): void
    {
        foreach ($rows as $k => $v) {
            $this->counts[$k] = 1;
            $k = &$other;
        }
    }

    /** @param array<string, int> $rows */
    public function rebindsByDestructuringShort(array $rows): void
    {
        foreach ($rows as $k => $v) {
            $this->counts[$k] = 1;
            [$k] = ['x'];
        }
    }

    /** @param array<string, int> $rows */
    public function rebindsByDestructuringList(array $rows): void
    {
        foreach ($rows as $k => $v) {
            $this->counts[$k] = 1;
            list($k) = ['x'];
        }
    }

    /** @param array<string, int> $rows */
    public function rebindsByAReferenceInALiteral(array $rows, string $other): void
    {
        foreach ($rows as $k => $v) {
            $this->counts[$k] = 1;
            $refs = [&$other];
        }
    }

    /** @param array<string, int> $rows */
    public function rebindsByAVariableVariable(array $rows, string $name): void
    {
        foreach ($rows as $k => $v) {
            $this->counts[$k] = 1;
            $$name = 'x';
        }
    }

    /** @param array<string, int> $rows */
    public function rebindsByAnInnerForeachValue(array $rows): void
    {
        foreach ($rows as $k => $v) {
            $this->counts[$k] = 1;
            foreach (['x'] as $k) {
            }
        }
    }

    /** @param array<string, int> $rows */
    public function rebindsByAnInnerForeachKey(array $rows): void
    {
        foreach ($rows as $k => $v) {
            $this->counts[$k] = 1;
            foreach (['x' => 1] as $k => $inner) {
            }
        }
    }

    /** @param array<string, int> $rows */
    public function rebindsByAnInnerForeachDestructuring(array $rows): void
    {
        foreach ($rows as $k => $v) {
            $this->counts[$k] = 1;
            foreach ([['x']] as [$inner]) {
            }
        }
    }

    /** @param array<string, int> $rows */
    public function rebindsByStatic(array $rows): void
    {
        foreach ($rows as $k => $v) {
            $this->counts[$k] = 1;
            static $k;
        }
    }

    /** @param array<string, int> $rows */
    public function rebindsByGlobal(array $rows): void
    {
        foreach ($rows as $k => $v) {
            $this->counts[$k] = 1;
            global $k;
        }
    }

    /** @param array<string, int> $rows */
    public function rebindsByUnset(array $rows): void
    {
        foreach ($rows as $k => $v) {
            $this->counts[$k] = 1;
            unset($k);
        }
    }

    /** @param array<string, int> $rows */
    public function rebindsByAClosureParameter(array $rows): void
    {
        foreach ($rows as $k => $v) {
            $this->counts[$k] = 1;
            $f = static function (string $k): void {
            };
        }
    }

    /** @param array<string, int> $rows */
    public function rebindsByExtract(array $rows, array $data): void
    {
        foreach ($rows as $k => $v) {
            $this->counts[$k] = 1;
            extract($data);
        }
    }

    /** @param array<string, int> $rows */
    public function rebindsByABuiltinReferenceArgument(array $rows): void
    {
        foreach ($rows as $k => $v) {
            $this->counts[$k] = 1;
            preg_match('/x/', 'y', $k);
        }
    }

    /** @param array<string, int> $rows */
    public function rebindsByAMethodArgument(array $rows): void
    {
        foreach ($rows as $k => $v) {
            $this->counts[$k] = 1;
            $this->takes($k);
        }
    }

    /** @param array<string, int> $rows */
    public function rebindsByAVariableFunction(array $rows, callable $callable): void
    {
        foreach ($rows as $k => $v) {
            $this->counts[$k] = 1;
            $callable($k);
        }
    }

    /** @param array<string, int> $rows */
    public function rebindsByAnUnknownFunction(array $rows): void
    {
        foreach ($rows as $k => $v) {
            $this->counts[$k] = 1;
            killsCNoSuchFunction($k);
        }
    }

    /** @param array<string, int> $rows */
    public function keepsThroughOtherWrites(array $rows, array $list): void
    {
        foreach ($rows as $k => $v) {
            $this->counts[$k] = 1;
            $other = 1;
            $text  = 'a';
            $text .= 'b';
            unset($other);
            static $held;
            global $registry;
            $refs  = [$text];
            $first = $k[0];
            $f     = static function (string $unrelated): void {
            };
            foreach ($list as $inner) {
            }

            foreach ($list as $j => $inner) {
            }
        }
    }

    /** @param array<string, int> $rows */
    public function keepsThroughCalls(array $rows, string $other, callable $callable): void
    {
        foreach ($rows as $k => $v) {
            $this->counts[$k] = 1;
            $this->takes($other);
            self::takesStatic($other);
            $f      = strlen(...);
            $length = strlen($k);
            $callable($other);
            $this->takes($v);
        }
    }

    /** A write before the loop, of the same name as its key, is not the loop's key. */
    public function rebindsBeforeTheLoop(string $k, array $rows): void
    {
        $this->counts[$k] = 1;
        foreach ($rows as $k => $v) {
        }
    }

    private function takes(mixed $value): void
    {
    }

    private static function takesStatic(mixed $value): void
    {
    }
}
