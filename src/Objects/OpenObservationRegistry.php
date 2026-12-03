<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Objects;

use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;
use VirgilDotCodes\Langfuse\Contracts\EndsOnShutdownInterface;

/**
 * Tracks the observations built during one request or job. Nothing reaches
 * Langfuse until an observation ends, so the shutdown hook ends whatever is
 * still open instead of dropping it.
 */
class OpenObservationRegistry
{
    /** @var array<int, EndsOnShutdownInterface> */
    private array $open = [];

    /** @var array<int, EndsOnShutdownInterface> */
    private array $all = [];

    /** @var array<int, list<Closure(): void>> */
    private array $whenEnded = [];

    public function register(EndsOnShutdownInterface $observation): void
    {
        $key = spl_object_id($observation);

        $this->open[$key] = $observation;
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
        $this->whenEnded[spl_object_id($observation)][] = $callback;
    }

    public function unregister(EndsOnShutdownInterface $observation): void
    {
        $key = spl_object_id($observation);
        $callbacks = $this->whenEnded[$key] ?? [];

        unset($this->open[$key], $this->whenEnded[$key]);

        foreach ($callbacks as $callback) {
            $callback();
        }
    }

    /**
     * Ends children before their traces, so a root observation still covers the
     * work nested inside it. One that fails to end is logged and the rest are
     * still ended.
     */
    public function endAll(bool $failed = false): void
    {
        foreach (array_reverse($this->open, true) as $observation) {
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

        $this->open = [];
    }

    /**
     * @return array<int, EndsOnShutdownInterface>
     */
    public function open(): array
    {
        return array_values($this->open);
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
        return count($this->open);
    }

    /**
     * Forgets everything without ending it. `LangfuseClient::shutdown()` calls this
     * after the flush, so a long-running process does not accumulate references.
     */
    public function reset(): void
    {
        $this->open = [];
        $this->all = [];
        $this->whenEnded = [];
    }
}
