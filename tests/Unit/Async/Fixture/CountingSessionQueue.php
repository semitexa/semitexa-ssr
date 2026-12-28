<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Async\Fixture;

use Semitexa\Ssr\Domain\Contract\SseSessionQueueInterface;

/**
 * A session queue with no Redis behind it: holds the encoded frames a test or
 * the server puts in it, and counts how often it is asked for one.
 */
final class CountingSessionQueue implements SseSessionQueueInterface
{
    public int $pops = 0;

    /** False: there is no store, as on a server without Redis. */
    public bool $stores = true;

    /** False: a frame is taken and the answer says it is not, as when Redis fails right after the push. */
    public bool $admits = true;

    /** Runs inside {@see tryPush()}, once the frame is taken: what another worker did before the answer was here. */
    public ?\Closure $duringPush = null;

    /** False: what was popped is not taken back, as when Redis goes away in between. */
    public bool $takesBack = true;

    /** How many of the next pops fail, as they do with the breaker open or the pool exhausted. */
    public int $failNextPops = 0;

    /** From this pop on every one fails, as when Redis goes away in the middle of a drain. */
    public ?int $failFromPop = null;

    /** Runs inside {@see pop()}, once the frame is taken: what another worker did before the answer was here. */
    public ?\Closure $duringPop = null;

    /** @var array<string, list<string>> */
    public array $frames = [];

    /** @var list<string> */
    public array $wakes = [];

    /** @var list<string> what a push by another worker left in the pending set */
    public array $pending = [];

    /** How often the pending set was read. */
    public int $pendingReads = 0;

    /** Runs inside {@see clearPending()}, before the marks go: what another worker did while the removal was in flight. */
    public ?\Closure $duringClearPending = null;

    /** How many of the next wakes fail before they mark anything, as with the breaker open. */
    public int $failNextWakes = 0;

    /** The pending set cannot be read, as with the breaker open. */
    public bool $failPendingRead = false;

    public function isAvailable(): bool
    {
        return $this->stores;
    }

    public function push(string $sessionId, array $payloads): bool
    {
        foreach ($payloads as $data) {
            $this->tryPush($sessionId, (array) $data);
        }

        return $this->stores || $payloads === [];
    }

    public function tryPush(string $sessionId, array $data): bool
    {
        if ($this->stores) {
            $this->frames[$sessionId][] = json_encode($data, JSON_THROW_ON_ERROR);
            if ($this->duringPush !== null) {
                ($this->duringPush)();
            }
        }

        return $this->stores && $this->admits;
    }

    public function pushRaw(string $sessionId, string $raw): bool
    {
        if ($this->takesBack) {
            $this->frames[$sessionId] = [$raw, ...$this->frames[$sessionId] ?? []];
        }

        return $this->takesBack;
    }

    public function pop(string $sessionId): array
    {
        $this->pops++;
        if ($this->failNextPops > 0) {
            $this->failNextPops--;

            return ['ok' => false, 'raw' => null];
        }
        if ($this->failFromPop !== null && $this->pops >= $this->failFromPop) {
            return ['ok' => false, 'raw' => null];
        }
        $frames = $this->frames[$sessionId] ?? [];
        $raw = array_shift($frames);
        $this->frames[$sessionId] = $frames;
        ($this->duringPop)?->__invoke();

        return ['ok' => true, 'raw' => $raw];
    }

    public function publishWake(string $sessionId): bool
    {
        if ($this->failNextWakes > 0) {
            $this->failNextWakes--;

            return false;
        }
        $this->wakes[] = $sessionId;
        // As the store does: a wake marks its session pending first.
        if (!in_array($sessionId, $this->pending, true)) {
            $this->pending[] = $sessionId;
        }

        return true;
    }

    public function pendingSessions(): ?array
    {
        $this->pendingReads++;

        return $this->failPendingRead ? null : $this->pending;
    }

    public function clearPending(array $sessionIds): void
    {
        ($this->duringClearPending)?->__invoke();
        $this->pending = array_values(array_diff($this->pending, $sessionIds));
    }

    public function publishInvalidation(string $channel): void
    {
    }
}
