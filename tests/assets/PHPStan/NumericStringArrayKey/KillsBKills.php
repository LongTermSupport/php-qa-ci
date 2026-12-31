<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\NumericStringArrayKey;

/** A write that replaces the whole of a variable, in each kind of statement list. */
final class KillsBKills
{
    /** @var array<string, int> */
    private array $byName = [];

    public function inADoWhile(string $json, bool $c): void
    {
        do {
            $map = json_decode($json, true);
            $map = $this->byName;
            /** @var array<string, int> $map */
            $this->takes($map);
        } while ($c);
    }

    public function inAWhile(string $json, bool $c): void
    {
        while ($c) {
            $map = json_decode($json, true);
            $map = $this->byName;
            /** @var array<string, int> $map */
            $this->takes($map);
        }
    }

    public function inABlock(string $json): void
    {
        {
            $map = json_decode($json, true);
            $map = $this->byName;
            /** @var array<string, int> $map */
            $this->takes($map);
        }
    }

    public function inASwitch(string $json, int $i): void
    {
        switch ($i) {
            case 1:
                $map = json_decode($json, true);
                $map = $this->byName;
                /** @var array<string, int> $map */
                $this->takes($map);
        }
    }

    public function inAnIf(string $json, bool $c, bool $d): void
    {
        if ($c) {
            $map = json_decode($json, true);
            $map = $this->byName;
            /** @var array<string, int> $map */
            $this->takes($map);
        } elseif ($d) {
            $map = json_decode($json, true);
            $map = $this->byName;
            /** @var array<string, int> $map */
            $this->takes($map);
        } else {
            $map = json_decode($json, true);
            $map = $this->byName;
            /** @var array<string, int> $map */
            $this->takes($map);
        }
    }

    public function inATry(string $json): void
    {
        try {
            $map = json_decode($json, true);
            $map = $this->byName;
            /** @var array<string, int> $map */
            $this->takes($map);
        } catch (\Throwable) {
            $map = json_decode($json, true);
            $map = $this->byName;
            /** @var array<string, int> $map */
            $this->takes($map);
        } finally {
            $map = json_decode($json, true);
            $map = $this->byName;
            /** @var array<string, int> $map */
            $this->takes($map);
        }
    }

    public function aBranchThatContinuesOrBreaks(string $json, bool $c): void
    {
        foreach ([1, 2] as $i) {
            $map = json_decode($json, true);
            if ($c) {
                continue;
            } else {
                $map = $this->byName;
            }

            /** @var array<string, int> $map */
            $this->takes($map);
        }
    }

    public function onlyTheElseWrites(string $json, bool $c): void
    {
        $map = json_decode($json, true);
        if ($c) {
            $this->takes(1);
        } else {
            $map = $this->byName;
        }

        /** @var array<string, int> $map */
        $this->takes($map);
    }

    public function anAssignmentOperatorReplacesNothing(string $json): void
    {
        $map = json_decode($json, true);
        $map .= 'x';
        /** @var array<string, int> $map */
        $this->takes($map);
    }

    public function anAssignmentIteratedReplacesNothing(string $json): void
    {
        $map = json_decode($json, true);
        foreach ($map = $this->byName as $value) {
        }

        /** @var array<string, int> $map */
        $this->takes($map);
    }

    public function twoIteratorsBothChanged(string $dir): void
    {
        $first  = new \FilesystemIterator($dir);
        $second = new \FilesystemIterator($dir);
        $first->setFlags(\FilesystemIterator::KEY_AS_FILENAME);
        $second->setFlags(\FilesystemIterator::KEY_AS_FILENAME);
        foreach (iterator_to_array($first) as $name => $file) {
            $this->takesName($name);
        }

        foreach (iterator_to_array($second) as $name => $file) {
            $this->takesName($name);
        }
    }

    public function anIteratorNamedByAVariable(\Iterator $held, string $pointer): void
    {
        $all = iterator_to_array($$pointer);
    }

    private function takes(mixed $value): void
    {
    }

    private function takesName(string $name): void
    {
    }
}
