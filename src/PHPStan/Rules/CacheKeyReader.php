<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\Cast\String_ as StringCast;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PHPStan\Analyser\Scope;
use PHPStan\Type\ObjectType;
use PHPStan\Type\TypeCombinator;

/**
 * Reads, for the cache key rules, which calls take a cache key and which characters PSR-6
 * reserves are in the parts of a key the code itself writes. A value that cannot be known
 * (a parameter, a property, what another function returns) is never judged.
 *
 * @internal
 */
final readonly class CacheKeyReader
{
    /** The characters PSR-6 reserves in a key. */
    private const string RESERVED = '{}()/\@:';

    /** A sprintf() conversion, whose own text never reaches the key. */
    private const string CONVERSION = '~%(?:\d+\$)?(?:[-+ 0]|\'.)*(?:\*|\d+)?(?:\.(?:\*|\d+))?[a-zA-Z%]~';

    /** Interface to its methods taking one key (false) or a list of keys (true). */
    private const array METHODS = [
        'Psr\Cache\CacheItemPoolInterface'       => [
            'getitem'     => false,
            'hasitem'     => false,
            'deleteitem'  => false,
            'getitems'    => true,
            'deleteitems' => true,
        ],
        'Psr\SimpleCache\CacheInterface'         => [
            'get'            => false,
            'set'            => false,
            'has'            => false,
            'delete'         => false,
            'getmultiple'    => true,
            'deletemultiple' => true,
        ],
        'Symfony\Contracts\Cache\CacheInterface' => [
            'get'    => false,
            'delete' => false,
        ],
    ];

    /** @return list<Expr> the key expressions the call passes; none when it is no cache call */
    public function keysOf(MethodCall $call, Scope $scope): array
    {
        if (!$call->name instanceof Identifier) {
            return [];
        }

        $method = $call->name->toLowerString();
        $type   = TypeCombinator::removeNull($scope->getType($call->var));
        // Laravel's cache contract extends PSR-16 and accepts these characters in a key.
        if (new ObjectType('Illuminate\Contracts\Cache\Repository')->isSuperTypeOf($type)->yes()) {
            return [];
        }

        foreach (self::METHODS as $interface => $methods) {
            if (!isset($methods[$method]) || !new ObjectType($interface)->isSuperTypeOf($type)->yes()) {
                continue;
            }

            $key = $this->argument($call, $methods[$method] ? 'keys' : 'key');
            if (!$key instanceof Expr) {
                return [];
            }

            if (!$methods[$method]) {
                return [$key];
            }

            $keys = [];
            foreach ($key instanceof Array_ ? $key->items : [] as $item) {
                $keys[] = $item->value;
            }

            return $keys;
        }

        return [];
    }

    /** The reserved characters written into the key, each once; empty when none is. */
    public function reservedIn(Expr $key, Scope $scope): string
    {
        $written = implode('', $this->writtenParts($key, $scope));
        $found   = '';
        foreach (str_split(self::RESERVED) as $character) {
            if (str_contains($written, $character)) {
                $found .= $character;
            }
        }

        return $found;
    }

    private function argument(MethodCall $call, string $name): ?Expr
    {
        if ($call->isFirstClassCallable()) {
            return null;
        }

        foreach ($call->getArgs() as $position => $argument) {
            $passed = $argument->name?->toString();
            if ($passed === $name || (null === $passed && 0 === $position)) {
                return $argument->value;
            }
        }

        return null;
    }

    /** @return list<string> the text the code writes into the value of the expression */
    private function writtenParts(Expr $expr, Scope $scope): array
    {
        $constants = $scope->getType($expr)->getConstantStrings();
        if ([] !== $constants) {
            $values = [];
            foreach ($constants as $constant) {
                $values[] = $constant->getValue();
            }

            return $values;
        }

        if ($expr instanceof InterpolatedString) {
            $parts = [];
            foreach ($expr->parts as $part) {
                $parts = [
                    ...$parts,
                    ...($part instanceof InterpolatedStringPart ? [$part->value] : $this->writtenParts($part, $scope)),
                ];
            }

            return $parts;
        }

        if ($expr instanceof FuncCall) {
            return $this->formattedParts($expr, $scope);
        }

        $parts = [];
        foreach ($this->operands($expr) as $operand) {
            $parts = [...$parts, ...$this->writtenParts($operand, $scope)];
        }

        return $parts;
    }

    /** @return list<Expr> the expressions whose text the expression's value may hold */
    private function operands(Expr $expr): array
    {
        return match (true) {
            $expr instanceof Concat     => [$expr->left, $expr->right],
            $expr instanceof Coalesce   => [$expr->left, $expr->right],
            $expr instanceof Ternary    => [$expr->if ?? $expr->cond, $expr->else],
            $expr instanceof StringCast => [$expr->expr],
            default                     => [],
        };
    }

    /** @return list<string> what a sprintf() writes: its format's own text and its arguments' */
    private function formattedParts(FuncCall $call, Scope $scope): array
    {
        if (!$call->name instanceof Name || $call->isFirstClassCallable()) {
            return [];
        }

        if (!\in_array($call->name->toLowerString(), ['sprintf', 'safe\sprintf'], true)) {
            return [];
        }

        $arguments = $call->getArgs();
        $format    = array_shift($arguments);
        if (!$format instanceof Arg) {
            return [];
        }

        $parts = [];
        foreach ($scope->getType($format->value)->getConstantStrings() as $constant) {
            $parts[] = \Safe\preg_replace(self::CONVERSION, '', $constant->getValue());
        }

        if ([] === $parts) {
            return [];
        }

        foreach ($arguments as $argument) {
            $parts = [...$parts, ...$this->writtenParts($argument->value, $scope)];
        }

        return $parts;
    }
}
