<?php

declare(strict_types=1);

namespace Psr\Cache {
    /** The owners of the judged methods, declared here because this package requires none of them. */
    interface CacheItemPoolInterface
    {
        public function getItem(string $key): mixed;

        /** @param array<int, string> $keys */
        public function getItems(array $keys = []): mixed;

        public function hasItem(string $key): bool;

        public function deleteItem(string $key): bool;
    }
}

namespace Psr\SimpleCache {
    interface CacheInterface
    {
        public function get(string $key, mixed $default = null): mixed;

        public function set(string $key, mixed $value): bool;
    }
}

namespace Illuminate\Contracts\Cache {
    interface Repository extends \Psr\SimpleCache\CacheInterface {}
}

namespace Symfony\Contracts\Cache {
    interface CacheInterface
    {
        public function get(string $key, callable $callback): mixed;

        public function delete(string $key): bool;
    }
}

namespace LTS\PHPQA\Tests\Assets\PHPStan\CacheKeyReservedCharacter {

    use Psr\Cache\CacheItemPoolInterface;
    use Psr\SimpleCache\CacheInterface as SimpleCache;
    use Symfony\Contracts\Cache\CacheInterface;

    class Unrelated
    {
        public function get(string $key): void {}
    }

    class Filler
    {
        public function __construct(string &$key) {}
    }

    class CacheKeys
    {
        private const string PREFIX = 'user:';

        public function reported(CacheItemPoolInterface $pool, SimpleCache $simple, ?CacheInterface $cache, string $name): void
        {
            $pool->getItem('user:1'); // reported :
            $pool->hasItem('path/' . $name); // reported /
            $pool->deleteItem("a.{$name}@b"); // reported @
            $pool->getItems(['ok', 'not(ok)']); // reported ()
            $simple->set(self::PREFIX . $name, 1); // reported :
            $simple->get(\sprintf('%s|%s:%d', $name, $name, 1)); // reported :
            $cache?->delete(self::class . '.x'); // reported \
            $cache->delete($name === '' ? $name : 'a}b'); // reported }
        }

        public function reportedThroughAVariable(CacheInterface $cache, string $prefix, string $name): void
        {
            $key = $prefix . ':' . $name;
            $cache->delete($key); // variable : key 67
            $appended = 'a';
            $appended .= '@' . $name;
            $appended .= $name;
            $cache->delete($appended); // variable @ appended 70
        }

        public function notReported(
            CacheItemPoolInterface $pool,
            CacheInterface $cache,
            Unrelated $unrelated,
            object $untyped,
            string $name,
        ): void {
            $pool->getItem($name);
            $pool->getItem('user.' . rawurlencode($name) . '_1-2~3');
            $pool->getItem(str_replace(':', '.', $name));
            $pool->getItem($this->build('a:b'));
            $pool->getItem(\sprintf('%1$s.%2$05d %%', $name, 1));
            $pool->getItems([$name, 'ok']);
            $unrelated->get('a:b');
            $untyped->get('a:b');

            $key = 'a:' . $name;
            $key = str_replace(':', '.', $key);
            $cache->delete($key);

            $later = $name;
            $cache->delete($later);
            $later = 'a:b';
        }

        /** @param list<string> $keys */
        public function overwrittenOrAnotherScope(
            CacheInterface $cache,
            \Illuminate\Contracts\Cache\Repository $laravel,
            array $keys,
        ): void {
            $laravel->get('user:1');

            $key = 'a:b';
            foreach ($keys as $key) {
                $cache->delete($key);
            }

            $listed = 'a:b';
            [$listed] = $keys;
            $cache->delete($listed);

            $referred = 'a:b';
            $referred = &$keys[0];
            $cache->delete($referred);

            $filled = 'a:b';
            $this->fill($filled);
            $cache->delete($filled);

            $matched = 'a:b';
            preg_match('~x~', 'x', $matched);
            $cache->delete($matched);

            $shadowed = 'a:b';
            array_map(
                static fn (string $shadowed): bool => $cache->delete($shadowed),
                $keys,
            );
        }

        public function reportedFromAList(CacheItemPoolInterface $pool, string $first, string $suffix): void
        {
            $second = 'a:' . $suffix;
            $pool->getItems([$first, $second]); // variable : second 142
        }

        public function overwrittenOrNotSurelyRun(CacheInterface $cache, string $key, bool $flag, string $name): void
        {
            if ($flag) {
                $key = 'a:' . $name;

                return;
            }

            $cache->delete($key);

            $constructed = 'a:' . $name;
            new Filler($constructed);
            $cache->delete($constructed);

            $captured = 'a:' . $name;
            $overwrite = static function () use (&$captured): void {
                $captured = 'ok';
            };
            $overwrite();
            $cache->delete($captured);
        }

        public function writtenInACaseThatReturns(CacheInterface $cache, string $key, int $kind): void
        {
            switch ($kind) {
                case 1:
                    $key = 'a:' . $kind;

                    return;
            }

            $cache->delete($key);
        }

        private function fill(string &$key): void {}

        private function build(string $part): string
        {
            return $part;
        }
    }
}
