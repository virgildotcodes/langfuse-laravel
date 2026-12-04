<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Objects;

use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;
use VirgilDotCodes\Langfuse\Contracts\EndsOnShutdownInterface;

/**
 * Tracks the observations built during one request or job. Nothing reaches
 * Langfuse until an observation ends, so the end of the unit of work ends
 * whatever is still open instead of dropping it.
 *
 * One registry serves every client of the unit - each Langfuse project's, and
 * a fake beside a real one. Each client registers through its own view (see
 * ownedBy()), which sees, ends and forgets only the observations registered
 * through it; the registry itself sees, ends and forgets them all, in the
 * order they were opened across every client.
 */
class OpenObservationRegistry
{
    /** @var array<int, array{observation: EndsOnShutdownInterface, owner: ?self}> */
    private array $open = [];

    /** @var array<int, EndsOnShutdownInterface> */
    private array $all = [];

    /** @var array<int, list<Closure(): void>> */
    private array $whenEnded = [];

    /** The registry a view registers in; null for the registry itself. */
    private ?self $shared = null;

    /**
     * A view for one client: what it registers is tracked here, and it sees,
     * ends and forgets only that. What it registered is remembered until the
     * view is reset, even after the registry forgets it.
     */
    public function ownedBy(): self
    {
        $view = new self();
        $view->shared = $this->store();

        return $view;
    }

    public function register(EndsOnShutdownInterface $observation): void
    {
        $key = spl_object_id($observation);
        $store = $this->store();

        $store->open[$key] = ['observation' => $observation, 'owner' => $this->shared === null ? null : $this];
        $store->all[$key] = $observation;
        $this->all[$key] = $observation;
    }

    /**
     * Runs the callback once the observation ends, however it ends: what an
     * active observation uses to restore the context it replaced.
     *
     * @param Closure(): void $callback
     */
    public function whenEnded(EndsOnShutdownInterface $observation, Closure $callback): void
    {
        $this->store()->whenEnded[spl_object_id($observation)][] = $callback;
    }

    public function unregister(EndsOnShutdownInterface $observation): void
    {
        $key = spl_object_id($observation);
        $store = $this->store();
        $callbacks = $store->whenEnded[$key] ?? [];

        unset($store->open[$key], $store->whenEnded[$key]);

        foreach ($callbacks as $callback) {
            $callback();
        }
    }

    /**
     * Ends the open observations this sees, most recently opened first, so
     * children end before their traces and a root observation still covers
     * the work nested inside it. One that fails to end is logged and the rest
     * are still ended.
     */
    public function endAll(bool $failed = false): void
    {
        $open = $this->openEntries();

        foreach (array_reverse($open, true) as $observation) {
            try {
                // Skips one ended along with one ended before it in this loop.
                if (! $observation->hasEnded()) {
                    $observation->endOnShutdown($failed);
                }
            } catch (Throwable $throwable) {
                Log::warning('Langfuse observation could not be ended by shutdown', [
                    'observation' => $observation::class,
                    'message' => $throwable->getMessage(),
                ]);
            }
        }

        $store = $this->store();
        $store->open = array_diff_key($store->open, $open);
    }

    /**
     * @return array<int, EndsOnShutdownInterface>
     */
    public function open(): array
    {
        return array_values($this->openEntries());
    }

    /**
     * Everything registered since the last reset, ended or not. Used by the
     * testing fake to assert on observations that were created but never ended.
     *
     * @return array<int, EndsOnShutdownInterface>
     */
    public function all(): array
    {
        return array_values($this->all);
    }

    public function count(): int
    {
        return count($this->openEntries());
    }

    /**
     * Forgets what this sees without ending it, so a long-running process does
     * not accumulate references. A view's observations are forgotten by the
     * registry too; the registry's reset leaves what each view remembers.
     */
    public function reset(): void
    {
        if ($this->shared === null) {
            $this->open = [];
            $this->all = [];
            $this->whenEnded = [];

            return;
        }

        $forgotten = $this->openEntries() + $this->all;

        $this->shared->open = array_diff_key($this->shared->open, $forgotten);
        $this->shared->whenEnded = array_diff_key($this->shared->whenEnded, $forgotten);
        $this->shared->all = array_diff_key($this->shared->all, $forgotten);
        $this->all = [];
    }

    /**
     * The open observations this sees, keyed as registered, in opening order.
     *
     * @return array<int, EndsOnShutdownInterface>
     */
    private function openEntries(): array
    {
        $open = [];

        foreach ($this->store()->open as $key => $entry) {
            if ($this->shared === null || $entry['owner'] === $this) {
                $open[$key] = $entry['observation'];
            }
        }

        return $open;
    }

    private function store(): self
    {
        return $this->shared ?? $this;
    }
}
