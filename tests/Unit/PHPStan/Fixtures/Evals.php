<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures;

final class Evals
{
    public function sum(string $expression): mixed
    {
        return eval('return ' . $expression . ';');
    }

    public function fixed(): mixed
    {
        return (static fn (): mixed => EVAL('return 1;'))();
    }

    /** Redis runs Lua under this name: a method, not the construct. */
    public function lua(\Redis $redis): mixed
    {
        return $redis->eval('return 1');
    }
}

eval('return 1;');

/** No class uses it: a payload part, which the factory of payloads joins. */
trait EvalsInAPart
{
    public function sum(string $expression): mixed
    {
        return eval($expression);
    }
}

final class UsesAnEval
{
    use EvalsForItsUser;
}

trait EvalsForItsUser
{
    public function sum(string $expression): mixed
    {
        return eval($expression);
    }
}
