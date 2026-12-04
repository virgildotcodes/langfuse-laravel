<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use Closure;
use Generator;
use Illuminate\Support\Facades\Log;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ScopeInterface;

/**
 * The OpenTelemetry contexts the package has made current, most recent last.
 * They are detached in the reverse order they were attached; one detached
 * early has the contexts attached after it detached and attached again, so
 * the current context stays the most recent one still open and, once that is
 * detached too, goes back to the one that was current before the early one.
 *
 * A generator's contexts are set aside while it is suspended: see stepping().
 *
 * One stack serves the whole unit of work - every client and the middleware -
 * so contexts attached by different clients still unwind in order. Each
 * context records who attached it, so one client can detach its own alone.
 */
final class ScopeStack
{
    /** @var array<int, array{context: ContextInterface, scope: ScopeInterface, owner: ?object}> */
    private array $attached = [];

    /** @var array<int, array{context: ContextInterface, owner: ?object}> contexts set aside while their generator is suspended */
    private array $suspended = [];

    private int $nextId = 0;

    /**
     * Makes the context current until detach() is called with the id returned.
     *
     * @param object|null $owner who attaches it, for detachOwnedBy()
     */
    public function attach(ContextInterface $context, ?object $owner = null): int
    {
        $id = $this->nextId++;
        $this->attached[$id] = ['context' => $context, 'scope' => $context->activate(), 'owner' => $owner];

        return $id;
    }

    /**
     * Runs the callback with the context current, and detaches it however the
     * callback ends.
     *
     * @template T
     *
     * @param callable(): T $fn
     * @return T
     */
    public function run(ContextInterface $context, callable $fn, ?object $owner = null): mixed
    {
        $id = $this->attach($context, $owner);

        try {
            return $fn();
        } finally {
            $this->detach($id);
        }
    }

    /**
     * Runs each step of a generator with the context current. What a step
     * leaves attached - an observation the generator started and has not ended
     * yet - is set aside with the context when the generator yields, so the
     * caller gets back exactly the context it had, and is attached again, in
     * order, when the next step runs. Once the generator is done, its contexts
     * are detached as run() detaches them.
     *
     * @param Generator<mixed, mixed, mixed, mixed> $generator
     * @return Closure(Closure(): mixed): mixed
     */
    public function stepping(ContextInterface $context, Generator $generator, ?object $owner = null): Closure
    {
        $id = null;
        $suspended = [];

        return function (Closure $step) use ($context, $generator, $owner, &$id, &$suspended): mixed {
            $id = $this->enterStep($context, $owner, $id, $suspended);

            try {
                return $step();
            } finally {
                $suspended = $this->leaveStep($generator, $id);
            }
        };
    }

    /**
     * Restores the context that was current before this one was attached. An
     * id that is no longer attached is ignored; one set aside is dropped.
     */
    public function detach(int $id): void
    {
        $later = $this->remove($id);

        if ($later > 0) {
            Log::warning('Langfuse active observation ended before the ones started inside it', ['open' => $later]);
        }
    }

    /**
     * Detaches the contexts one owner attached, most recent first, and drops
     * the ones it set aside. Every other context stays attached, in order.
     */
    public function detachOwnedBy(object $owner): void
    {
        foreach (array_reverse(array_keys($this->attached)) as $id) {
            if ($this->attached[$id]['owner'] === $owner) {
                $this->remove($id);
            }
        }

        $this->suspended = array_filter($this->suspended, static fn(array $suspended): bool => $suspended['owner'] !== $owner);
    }

    /**
     * Detaches every context, most recent first, and drops the ones set aside.
     */
    public function detachAll(): void
    {
        $this->detachMostRecent(count($this->attached));
        $this->attached = [];
        $this->suspended = [];
    }

    /**
     * @return int how many contexts attached after it were attached again
     */
    private function remove(int $id): int
    {
        unset($this->suspended[$id]);

        $ids = array_keys($this->attached);
        $position = array_search($id, $ids, true);

        if ($position === false) {
            return 0;
        }

        $later = array_slice($ids, $position + 1);

        $this->detachMostRecent(count($later) + 1);
        unset($this->attached[$id]);

        foreach ($later as $reattached) {
            $this->reattach($reattached, $this->attached[$reattached]);
        }

        return count($later);
    }

    /**
     * @param array{context: ContextInterface, owner: ?object} $attached
     */
    private function reattach(int $id, array $attached): void
    {
        $this->attached[$id] = ['context' => $attached['context'], 'scope' => $attached['context']->activate(), 'owner' => $attached['owner']];
    }

    /**
     * Attaches the generator's context for its first step, and what was set
     * aside at its last yield for every later one.
     *
     * @param list<int> $suspended
     */
    private function enterStep(ContextInterface $context, ?object $owner, ?int $id, array $suspended): int
    {
        if ($id === null) {
            return $this->attach($context, $owner);
        }

        $this->restore($suspended);

        return $id;
    }

    /**
     * @param Generator<mixed, mixed, mixed, mixed> $generator
     * @return list<int> what was set aside, to restore at the next step
     */
    private function leaveStep(Generator $generator, int $id): array
    {
        if ($generator->valid()) {
            return $this->suspend($id);
        }

        $this->detach($id);

        return [];
    }

    /**
     * Detaches the context attached under the id and every one attached after
     * it, most recent first, and sets them aside for restore().
     *
     * @return list<int> the ids set aside, in the order they were attached
     */
    private function suspend(int $id): array
    {
        $position = array_search($id, array_keys($this->attached), true);

        if ($position === false) {
            return [];
        }

        $suspended = array_slice($this->attached, $position, null, true);
        $this->detachMostRecent(count($suspended));

        foreach ($suspended as $suspendedId => $attached) {
            unset($this->attached[$suspendedId]);
            $this->suspended[$suspendedId] = ['context' => $attached['context'], 'owner' => $attached['owner']];
        }

        return array_keys($suspended);
    }

    /**
     * Attaches again, in order and under their ids, the contexts set aside that
     * nothing detached in the meantime.
     *
     * @param list<int> $ids
     */
    private function restore(array $ids): void
    {
        foreach ($ids as $id) {
            if (isset($this->suspended[$id])) {
                $suspended = $this->suspended[$id];
                unset($this->suspended[$id]);
                $this->reattach($id, $suspended);
            }
        }
    }

    private function detachMostRecent(int $count): void
    {
        foreach (array_slice(array_reverse($this->attached), 0, $count) as $attached) {
            $attached['scope']->detach();
        }
    }
}
