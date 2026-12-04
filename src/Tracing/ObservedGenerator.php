<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use Closure;
use Generator;
use Throwable;

/**
 * A generator that runs another one step by step with an observation active:
 * each resume runs inside it and the caller's context is back at every yield.
 * Values, keys, sent values and exceptions thrown into it pass through
 * unchanged.
 *
 * The observation ends when the generator returns or throws. One abandoned
 * half way stays open and is ended by shutdown; destroying it ends nothing.
 */
final class ObservedGenerator
{
    /**
     * @template TKey
     * @template TValue
     * @template TSend
     * @template TReturn
     *
     * @param Generator<TKey, TValue, TSend, TReturn> $inner
     * @param Closure(Closure(): mixed): mixed $resume runs one step with the observation active
     * @param Closure(?Throwable, mixed): void $finish ends the observation with the failure or the return value
     * @return Generator<TKey, TValue, TSend, TReturn>
     */
    public static function wrap(Generator $inner, Closure $resume, Closure $finish): Generator
    {
        try {
            $resume(static fn(): mixed => $inner->current());

            while ($inner->valid()) {
                try {
                    $next = self::sending($inner, yield $inner->key() => $inner->current());
                } catch (Throwable $thrown) {
                    $next = static fn(): mixed => $inner->throw($thrown);
                }

                $resume($next);
            }
        } catch (Throwable $throwable) {
            $finish($throwable, null);

            throw $throwable;
        }

        $finish(null, $inner->getReturn());

        return $inner->getReturn();
    }

    /**
     * @param Generator<mixed, mixed, mixed, mixed> $inner
     * @return Closure(): mixed
     */
    private static function sending(Generator $inner, mixed $sent): Closure
    {
        return static fn(): mixed => $inner->send($sent);
    }
}
