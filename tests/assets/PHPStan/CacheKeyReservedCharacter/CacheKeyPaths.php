<?php

declare(strict_types=1);

// Analysed after CacheKeys.php, which declares the cache interfaces.

namespace LTS\PHPQA\Tests\Assets\PHPStan\CacheKeyReservedCharacter {

    use Psr\Cache\CacheItemPoolInterface;
    use Psr\SimpleCache\CacheInterface as SimpleCache;
    use Symfony\Contracts\Cache\CacheInterface;

    class CacheKeyPaths
    {
        public function reportedAsWritten(
            CacheItemPoolInterface $pool,
            SimpleCache $simple,
            string $name,
            bool $flag,
        ): void {
            $simple->set(value: 1, key: 'a:b'); // reported :
            $pool->getItem("a:{$name}@b{$name}}c"); // reported }@:
            $either = $flag ? 'a:' : 'b@';
            $pool->getItem($either); // reported @:
            $pool->getItem(\sprintf('%s.%s', $name . ':', $name . '@')); // reported @:
            $pool->getItem($this->maybe() ?? 'a:b'); // reported :
            $pool->getItem(\sprintf('a@%s', $name) ?? 'z'); // reported @
            $pool->getItem(\sprintf('a/%s', $name) ?: 'z'); // reported /
            $pool->getItem($flag ? $name . '@' : $name); // reported @
            $pool->getItem($flag ? $name : $name . '{'); // reported {
            $pool->getItem((string) ($name . ':')); // reported :
            $pool->getItems(keys: ['a:b', 'c@d:e']); // reported :@
        }

        public function notReportedAsWritten(
            CacheItemPoolInterface $pool,
            SimpleCache $simple,
            Unrelated $unrelated,
            string $name,
            string $method,
        ): void {
            $simple->set(value: 'x:y', key: 'ok');
            $simple->set('ok', 'x:y');
            $pool->getItem(($name . ':') ? 'p.' . $name : 'ok');
            $pool->getItem(\sprintf($name, 'a:b'));
            $pool->getItem(\sprintf());
            $pool->getItem(implode(':', [$name]));
            $pool->getItem(...);
            $pool->getItem();
            $pool->{$method}('a:b');
            $unrelated->get('a:b');
        }

        public function forgottenByAWriteThatCannotBeRead(CacheInterface $cache, array $keys, string $name): void
        {
            $source = 'a:' . $name;
            $alias = &$source;
            $cache->delete($source);

            $index = 'a:' . $name;
            $value = 'a:' . $name;
            foreach ($keys as $index => $value) {
            }
            $cache->delete($index);
            $cache->delete($value);

            $first = 'a:' . $name;
            $second = 'a:' . $name;
            foreach ($keys as [$first, $second]) {
            }
            $cache->delete($first);
            $cache->delete($second);

            $one = 'a:' . $name;
            $two = 'a:' . $name;
            [$one, , $two] = $keys;
            $cache->delete($one);
            $cache->delete($two);

            $offset = 'a:' . $name;
            [$offset['x']] = $keys;
            $cache->delete($offset);

            $left = 'a:' . $name;
            $right = 'a:' . $name;
            $overwrite = static function () use (&$left, &$right): void {};
            $cache->delete($left);
            $cache->delete($right);
        }

        public function forgottenByAReferenceParameter(CacheInterface $cache, string $name): void
        {
            $named = 'a:' . $name;
            $this->fill(key: $named);
            $cache->delete($named);

            $static = 'a:' . $name;
            self::fillStatically($static);
            $cache->delete($static);

            $kept = 'a:' . $name; // write:kept
            $spread = 'a:' . $name;
            $again = 'a:' . $name;
            $this->fillRest($kept, $spread, $again);
            $cache->delete($kept); // variable: : kept kept
            $cache->delete($spread);
            $cache->delete($again);
        }

        public function keptThroughACallThatTakesNoReference(
            CacheInterface $cache,
            \Closure $callback,
            string $class,
            string $method,
            string $name,
        ): void {
            $value = 'a:' . $name; // write:value
            $this->nothing($value);
            $cache->delete($value); // variable: : value value

            $passedToAMethod = 'a:' . $name;
            $this->{$method}($passedToAMethod);
            $cache->delete($passedToAMethod);

            $passedToAStatic = 'a:' . $name;
            $class::fillStatically($passedToAStatic);
            $cache->delete($passedToAStatic);

            $passedToAClass = 'a:' . $name;
            new $class($passedToAClass);
            $cache->delete($passedToAClass);

            $passedToACallback = 'a:' . $name;
            $callback($passedToACallback);
            $cache->delete($passedToACallback);

            $used = 'a:' . $name; // write:used
            $reader = static function () use ($used): void {};
            $used .= $name;
            $cache->delete($used); // variable: : used used

            $cache->{$method}($used);
        }

        public function judgedByLine(CacheInterface $cache, string $name, bool $flag): void
        {
            $same = 'a:' . $name; $cache->delete($same); // write:same variable: : same same

            $replaced = 'a:' . $name; $replaced = 'ok';
            $cache->delete($replaced);

            $inner = static function () use ($cache, $name): void {
                $later = 'a@' . $name;
            };
            $later = 'a:' . $name; // write:later
            $cache->delete($later); // variable: : later later

            $closed = static function () use ($cache, $name): void {
                $own = 'a:' . $name; // write:own
                $cache->delete($own); // variable: : own own
            };

            if ($flag) { $line = 'a:' . $name; $cache->delete($line); } // write:line variable: : line line

            if ($flag) {
                $edge = 'a:' . $name; // write:edge
                $cache->delete($edge); // variable: : edge edge
            }

            if ($flag) {
                if ($name !== '') {
                    $nested = 'a:' . $name;
                }
                $cache->delete($nested);
            }

            if ($flag) {
                $cache->delete($name);
                $tail = 'a:' . $name;
            }
            $cache->delete($tail);
        }

        public function notSureToHaveRun(CacheInterface $cache, array $keys, string $name, int $kind): void
        {
            if ($kind === 1) {
                $inIf = 'a:' . $name;
            } elseif ($kind === 2) {
                $inElseIf = 'a:' . $name;
            } else {
                $inElse = 'a:' . $name;
            }
            $cache->delete($inIf);
            $cache->delete($inElseIf);
            $cache->delete($inElse);

            for ($i = 0; $i < $kind; ++$i) {
                $inFor = 'a:' . $name;
            }
            $cache->delete($inFor);

            foreach ($keys as $ignored) {
                $inForeach = 'a:' . $name;
            }
            $cache->delete($inForeach);

            while ($kind > 5) {
                $inWhile = 'a:' . $name;
            }
            $cache->delete($inWhile);

            do {
                $inDo = 'a:' . $name;
            } while ($kind > 5);
            $cache->delete($inDo);

            switch ($kind) {
                case 1:
                    $inFirstCase = 'a:' . $name;
                    break;
                case 2:
                    $inSecondCase = 'a:' . $name;
                    break;
            }
            $cache->delete($inFirstCase);
            $cache->delete($inSecondCase);

            try {
                $inTry = 'a:' . $name;
            } catch (\RuntimeException $exception) {
                $inCatch = 'a:' . $name;
            }
            $cache->delete($inTry);
            $cache->delete($inCatch);
        }

        private function maybe(): ?string
        {
            return null;
        }

        private function nothing(): void {}

        private function fill(string &$key): void {}

        private static function fillStatically(string &$key): void {}

        private function fillRest(string $first, string &...$rest): void {}
    }
}
