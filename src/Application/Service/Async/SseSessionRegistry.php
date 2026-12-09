<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Async;

use Semitexa\Core\Support\Row;
use Semitexa\Core\Log\StaticLoggerBridge;

/**
 * Which SSE sessions this worker holds, and the frames waiting for each.
 *
 * Three maps, each keyed by session id, each answering a different question:
 *
 *  - **open sessions** — does this worker own the socket for that session, and
 *    what did the connection capture at connect time;
 *  - **queue** — frames waiting for a session this worker DOES hold, drained by
 *    the held-open loop;
 *  - **buffer** — frames for a session that has not connected here yet, flushed
 *    on admit. The distinction matters: a queued frame has a socket to go to, a
 *    buffered one is speculative.
 *
 * Both frame maps are BOUNDED, because both are worker-local PHP arrays holding
 * rendered HTML. `SSE_SESSION_QUEUE_MAX` (256) caps a session with a socket: on
 * overflow the backlog is replaced by one rerun control per live subscription
 * of the session ({@see SseOverflowCollapse}), so each feed re-queries instead
 * of receiving a stream with a hole in it. `SSE_SESSION_BUFFER_MAX` (64)
 * caps a session with no socket here yet, keeping the NEWEST frames — there is no
 * stream to resync on, and a late connector wants current state.
 * `SSE_BUFFERED_SESSIONS_MAX` (512) caps how many SESSIONS may hold a buffer at
 * all, evicting the least recently written, because a session that never
 * connects here is never drained by anything. All three log when they fire, at
 * most once a minute per session; none is a number to raise when it does, since
 * it firing means a consumer is not keeping up and a bigger buffer only
 * postpones that.
 *
 * Keyed per-worker state, and that is correct rather than a coroutine hazard: a
 * coroutine serving session A legitimately pushes into session B's queue — that
 * is how same-worker delivery works — and no entry is ever shared between two
 * connections.
 *
 * The captured tenant is the subtle part. It is resolved in the connecting
 * coroutine, where `TenantContext` is authoritative because `TenancyPhase` ran
 * before route dispatch, and stored here so a multiplex subscribe control can
 * scope its record to the tenant that CONNECTED rather than to whatever ambient
 * tenant the draining coroutine happens to carry.
 */
final class SseSessionRegistry
{
    /**
     * @var array<string, array<string, mixed>> session id → connect-time record.
     *
     * `response` and `connected_at` are written but never read today; they are
     * preserved verbatim rather than dropped, because pruning a record shape is
     * a decision of its own and not something a call-site migration should make
     * on the side.
     */
    private array $sessions = [];

    /** @var array<string, list<array<string, mixed>>> frames awaiting a held socket. */
    private array $queues = [];

    /** @var array<string, \Swoole\Coroutine\Channel> sessionId => the held-open loop's wake-up */
    private array $wakers = [];

    /**
     * Sessions a wake arrived for since their loop last asked Redis. A flag
     * beside the waker, because a wake has to survive the moments the loop is
     * not parked: it is set here and taken by the loop BEFORE its pop, so one
     * landing during the pop is still there afterwards.
     *
     * @var array<string, true>
     */
    private array $redisDirty = [];

    /**
     * Sessions with a frame parked for them in the shared deliver table (or
     * that may have one: a session opens marked). The loop scans that table
     * only for a marked session while the wake subscriber is healthy; the
     * subscriber's timer marks it when this worker's delivery signal moves.
     *
     * @var array<string, true>
     */
    private array $tableDirty = [];

    /**
     * Sessions whose last Redis pop failed. Not the wake flag: that one skips
     * the wait, and a loop skipping its wait while Redis refuses every pop
     * would spin. This one shortens the wait to a tick and makes the next
     * pass ask again.
     *
     * @var array<string, true>
     */
    private array $redisRetry = [];

    /** How long a session whose pop failed waits before it asks again. */
    public const REDIS_RETRY_SECONDS = 0.2;

    /** @var array<string, list<array<string, mixed>>> frames for a not-yet-connected session. */
    private array $buffers = [];

    /**
     * Last time an overflow was logged for a session, so a stuck consumer
     * reports once an interval instead of once a frame.
     *
     * @var array<string, int>
     */
    private array $bufferWarnedAt = [];

    /** How often one session may report an overflow. */
    private const WARN_INTERVAL_SECONDS = 60;

    /** @var array<string, true> sessions with a demo producer already running. */
    private array $demoProducers = [];

    /**
     * @param mixed $response opaque connect-time handle. Stored verbatim and
     *        never read by this class — typing it would imply a contract the
     *        registry does not have and does not enforce.
     */
    public function open(string $sessionId, mixed $response, string $tenantId, string $tenantBlob): void
    {
        $this->sessions[$sessionId] = [
            'response' => $response,
            'connected_at' => time(),
            'tenant_id' => $tenantId,
            'tenant_blob' => $tenantBlob,
        ];
        // The waker exists from here, not from the loop's first wait, and the
        // session starts dirty: whatever is published between this line and
        // the first park is kept. A same-worker reconnect keeps the channel
        // its predecessor is parked on, so a wake still reaches that loop.
        if (class_exists(\Swoole\Coroutine\Channel::class, false) && \Swoole\Coroutine::getCid() > 0) {
            $this->wakers[$sessionId] ??= new \Swoole\Coroutine\Channel(1);
        }
        $this->redisDirty[$sessionId] = true;
        // And table-marked: a frame parked for this worker before the entry
        // existed woke nobody, and its signal has already been read.
        $this->tableDirty[$sessionId] = true;
    }

    /**
     * Another worker queued something in Redis for this session, or took the
     * session over: its loop here, if there is one, goes round now. A session
     * this worker does not hold is not remembered — every worker hears every
     * wake, and a flag per stranger would grow for the worker's whole life.
     *
     * `$redis` false is a wake for a frame that is NOT in Redis (the shared
     * deliver table, read on every pass): the loop goes round without asking
     * a Redis that has just refused that very frame.
     */
    public function wake(string $sessionId, bool $redis = true): bool
    {
        if (!isset($this->sessions[$sessionId])) {
            return false;
        }
        if ($redis) {
            $this->redisDirty[$sessionId] = true;
        } else {
            $this->tableDirty[$sessionId] = true;
        }
        $waker = $this->wakers[$sessionId] ?? null;
        if ($waker !== null && $waker->isEmpty()) {
            $waker->push(true, 0.001);
        }

        return true;
    }

    /**
     * Wake every session held here: the subscriber just (re)subscribed, and
     * what was published while it was not listening is unknown. With `$only`,
     * every session held here that it accepts.
     *
     * @param (\Closure(string): bool)|null $only
     * @return int how many sessions were woken
     */
    public function wakeAll(?\Closure $only = null): int
    {
        $woken = 0;
        foreach (array_keys($this->sessions) as $sessionId) {
            $woken += ($only === null || $only((string) $sessionId)) && $this->wake((string) $sessionId) ? 1 : 0;
        }

        return $woken;
    }

    /**
     * Read the session's wake flag and clear it — in that order and before the
     * Redis pop, never after: cleared afterwards, a wake that landed while the
     * pop was in flight would be wiped with the frame still in the list.
     */
    public function takeRedisDirty(string $sessionId): bool
    {
        $dirty = isset($this->redisDirty[$sessionId]) || isset($this->redisRetry[$sessionId]);
        unset($this->redisDirty[$sessionId], $this->redisRetry[$sessionId]);

        return $dirty;
    }

    /**
     * Read the session's deliver-table mark and clear it, before the scan it
     * allows (as {@see self::takeRedisDirty()}). Only for the connection that
     * holds the entry: a loop a same-worker reconnect replaced must not spend
     * the mark its successor opened with.
     */
    public function takeTableDirty(string $sessionId, mixed $connection): bool
    {
        $dirty = isset($this->tableDirty[$sessionId]) && $this->isOpenWith($sessionId, $connection);
        if (!$dirty) {
            return false;
        }
        unset($this->tableDirty[$sessionId]);

        return $dirty;
    }

    /**
     * The session's Redis pop failed (the breaker is open, the pool timed
     * out). The wake that asked for it is spent and the poll clock has moved,
     * so without this nothing would bring the loop back to it: the session
     * asks again after one tick instead, and again each tick while Redis keeps
     * refusing — the pace every loop had before wakes existed.
     */
    public function retryRedisSoon(string $sessionId): void
    {
        if (isset($this->sessions[$sessionId])) {
            $this->redisRetry[$sessionId] = true;
        }
    }

    /** Whether the session's entry is still the one this connection opened (a same-worker reconnect replaces it). */
    public function isOpenWith(string $sessionId, mixed $response): bool
    {
        return ($this->sessions[$sessionId]['response'] ?? null) === $response;
    }

    public function isOpen(string $sessionId): bool
    {
        return isset($this->sessions[$sessionId]);
    }

    /**
     * The tenant this connection resolved at connect time, or `null` when there
     * is no captured record — in which case the subscription factory falls back
     * to the ambient tenant.
     */
    public function capturedTenantId(string $sessionId): ?string
    {
        return $this->captured($sessionId, 'tenant_id');
    }

    public function capturedTenantBlob(string $sessionId): ?string
    {
        return $this->captured($sessionId, 'tenant_blob');
    }

    /**
     * One captured column, or null when the session never recorded it.
     *
     * Null and absent stay the SAME answer here — the subscription factory
     * reads either as "fall back to the ambient tenant" — but a column holding
     * something that is not a string now yields null rather than whatever
     * `(string)` made of it.
     */
    private function captured(string $sessionId, string $column): ?string
    {
        $session = $this->sessions[$sessionId] ?? null;
        if (!is_array($session) || !Row::of($session)->has($column)) {
            return null;
        }

        $value = $session[$column];

        return $value === null ? null : Row::of($session)->string($column);
    }

    /**
     * The held-open loop's pause — cut short the moment a frame is queued for
     * the session on this worker (tk-ls-kiss-wakeup) or a wake arrives for it
     * from another one (tk-idle-sse-stream-polls-redis).
     *
     * With `$connection`, a loop whose session entry was replaced by a
     * same-worker reconnect does not park at all: the waker is the new
     * connection's now, and a superseded loop parked on it would swallow the
     * wake meant for its successor.
     *
     * @return bool false when the wait was cancelled (the worker's exit drain):
     *              the caller ends its loop instead of waiting again
     */
    public function waitForWork(string $sessionId, float $seconds, mixed $connection = null): bool
    {
        if (!class_exists(\Swoole\Coroutine\Channel::class, false) || \Swoole\Coroutine::getCid() < 0) {
            usleep((int) ($seconds * 1_000_000));

            return true;
        }
        if ($connection !== null && !$this->isOpenWith($sessionId, $connection)) {
            return true;
        }
        if (($this->queues[$sessionId] ?? []) !== [] || isset($this->redisDirty[$sessionId])) {
            return true; // work is already waiting
        }
        $waker = $this->wakers[$sessionId] ??= new \Swoole\Coroutine\Channel(1);
        $waker->pop(isset($this->redisRetry[$sessionId]) ? min($seconds, self::REDIS_RETRY_SECONDS) : $seconds);

        return $waker->errCode !== SWOOLE_CHANNEL_CANCELED;
    }

    /**
     * Create an empty queue for a session that has just connected, so a later
     * `deliver()` on this worker appends rather than deciding the session is
     * unknown and taking the cross-worker path.
     */
    public function ensureQueue(string $sessionId): void
    {
        $this->queues[$sessionId] ??= [];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function enqueue(string $sessionId, array $data): void
    {
        $this->queues[$sessionId][] = $data;
        $waker = $this->wakers[$sessionId] ?? null;
        if ($waker !== null && $waker->isEmpty()) {
            $waker->push(true, 0.001); // the held-open loop writes it now, not on its next tick
        }

        $depth = count($this->queues[$sessionId]);
        if ($depth <= self::queueCap()) {
            return;
        }

        // Backpressure. The queue is a worker-local PHP array and every frame
        // carries rendered HTML, so a consumer that stops reading — a throttled
        // tab, a stalled socket, a laptop that slept — grows worker memory with
        // nothing to stop it until the socket closes.
        //
        // The backlog is replaced by re-runs rather than trimmed. Dropping the
        // oldest frames would leave the client a stream with a hole in it and no
        // way to know; a re-run re-queries, which is the state it would have
        // reached by applying the whole backlog anyway. It is the same collapse
        // RerunCoalescer already performs on signal storms, applied to the data
        // path.
        $collapsed = SseOverflowCollapse::backlog($sessionId, $this->queues[$sessionId], self::queueCap());
        $this->queues[$sessionId] = $collapsed;

        StaticLoggerBridge::warning('sse', 'SSE queue overflowed; backlog collapsed to re-runs', [
            'session' => $sessionId,
            'depth' => $depth,
            'cap' => self::queueCap(),
            'kept' => count($collapsed),
        ]);
    }

    /**
     * How many frames may wait for one session before the backlog collapses.
     *
     * A cap, not a tuning knob to raise when it fires: it firing means a
     * consumer is not keeping up, and a larger number only delays the same
     * outcome while holding more memory. The Redis queue of a session
     * ({@see SseRedisSessionQueue}) is held to the same number.
     */
    public static function queueCap(): int
    {
        return max(1, SseEnv::int('SSE_SESSION_QUEUE_MAX', 256));
    }

    public function hasQueued(string $sessionId): bool
    {
        return ($this->queues[$sessionId] ?? []) !== [];
    }

    /**
     * @return array<string, mixed>|null the next frame, or `null` when empty.
     */
    public function shiftQueued(string $sessionId): ?array
    {
        if (!$this->hasQueued($sessionId)) {
            return null;
        }

        return array_shift($this->queues[$sessionId]);
    }

    /**
     * Read the queue without consuming it. A close hands it to Redis with
     * {@see self::takeQueued()} instead, so a reconnect cannot inherit it too.
     *
     * @return list<array<string, mixed>>
     */
    public function queued(string $sessionId): array
    {
        return $this->queues[$sessionId] ?? [];
    }

    /**
     * Take everything queued and drop the queue in one step — the drain-mode
     * flush, where every frame is written and nothing may be left behind.
     *
     * @return list<array<string, mixed>>
     */
    public function takeQueued(string $sessionId): array
    {
        $queued = $this->queues[$sessionId] ?? [];
        unset($this->queues[$sessionId]);

        return $queued;
    }

    /**
     * Hold a frame for a session that has not connected to this worker yet.
     *
     * @param array<string, mixed> $data
     */
    public function buffer(string $sessionId, array $data): void
    {
        // Re-inserted, not appended in place: PHP keeps insertion order, so
        // moving the key to the end makes the FIRST key the least recently
        // written one — which is what the session budget below evicts.
        $existing = $this->buffers[$sessionId] ?? [];
        unset($this->buffers[$sessionId]);
        $existing[] = $data;
        $this->buffers[$sessionId] = $existing;

        $this->evictOrphanedBuffers($sessionId);

        $depth = count($this->buffers[$sessionId]);
        if ($depth <= self::bufferCap()) {
            return;
        }

        // A buffered frame is speculative: there is no socket for it here, and
        // if the session never connects to THIS worker nothing ever drains it —
        // close() only fires for a session that did connect. So this map could
        // grow for the worker's whole life on the fallback path alone.
        //
        // The oldest go, not the newest: what a late-connecting client most
        // needs is the most recent state. Nothing is resynced because there is
        // no stream to send a control on yet.
        $this->buffers[$sessionId] = array_slice($this->buffers[$sessionId], -self::bufferCap());

        // Throttled per session: once a disconnected session is over its cap,
        // EVERY later frame trims and would log again, so a steady publisher
        // turned one stuck client into a flood of identical warnings. The
        // first one carries the information; the rest only cost log volume.
        // Raised in review of semitexa-ssr#113.
        $now = time();
        if (($now - ($this->bufferWarnedAt[$sessionId] ?? 0)) < self::WARN_INTERVAL_SECONDS) {
            return;
        }
        $this->bufferWarnedAt[$sessionId] = $now;

        StaticLoggerBridge::warning('sse', 'SSE buffer overflowed for a session that has not connected here', [
            'session' => $sessionId,
            'depth' => $depth,
            'cap' => self::bufferCap(),
        ]);
    }

    /**
     * Cap how many SESSIONS may hold a buffer, not just how deep each one is.
     *
     * Per-session depth alone still leaks: deliver() reaches the fallback for
     * any session id it has a frame for, and an entry is removed only by
     * takeBuffered() or close() — neither of which ever fires for a session
     * that does not connect to THIS worker. The connection limiter caps open
     * sockets, which these are not. So the map grew one entry per unconnected
     * session for the worker's whole life. Raised in review of
     * semitexa-ssr#113.
     *
     * The least recently written entry goes first, and never the session being
     * written right now.
     */
    private function evictOrphanedBuffers(string $keep): void
    {
        $budget = self::bufferedSessionsCap();
        if (count($this->buffers) <= $budget) {
            return;
        }

        $evicted = 0;
        foreach (array_keys($this->buffers) as $sessionId) {
            if (count($this->buffers) <= $budget) {
                break;
            }
            if ($sessionId === $keep) {
                continue;
            }
            unset($this->buffers[$sessionId], $this->bufferWarnedAt[$sessionId]);
            $evicted++;
        }

        if ($evicted > 0) {
            StaticLoggerBridge::warning('sse', 'SSE buffered-session budget exceeded; oldest orphaned buffers dropped', [
                'evicted' => $evicted,
                'budget' => $budget,
            ]);
        }
    }

    /**
     * How many sessions may hold buffered frames on one worker.
     *
     * Like the depth caps, a ceiling rather than a knob: reaching it means
     * frames are being produced for sessions that never arrive, and a larger
     * number only holds more of them.
     */
    private static function bufferedSessionsCap(): int
    {
        return max(1, SseEnv::int('SSE_BUFFERED_SESSIONS_MAX', 512));
    }

    /** @see self::queueCap() — same reasoning, for frames with no socket yet. */
    private static function bufferCap(): int
    {
        return max(1, SseEnv::int('SSE_SESSION_BUFFER_MAX', 64));
    }

    /**
     * Read what is buffered without consuming it.
     *
     * @return list<array<string, mixed>>
     */
    public function buffered(string $sessionId): array
    {
        return $this->buffers[$sessionId] ?? [];
    }

    /**
     * Take everything buffered for a session and clear it — called once on
     * admit, so the frames land on the socket in arrival order.
     *
     * @return list<array<string, mixed>>
     */
    public function takeBuffered(string $sessionId): array
    {
        $buffered = $this->buffers[$sessionId] ?? [];
        unset($this->buffers[$sessionId], $this->bufferWarnedAt[$sessionId]);

        return $buffered;
    }

    /**
     * Claim the demo producer slot for a session.
     *
     * @return bool `true` when the caller now owns the producer; `false` when one
     *              is already running and the caller must not start a second.
     */
    public function tryStartDemoProducer(string $sessionId): bool
    {
        if (isset($this->demoProducers[$sessionId])) {
            return false;
        }

        $this->demoProducers[$sessionId] = true;

        return true;
    }

    public function stopDemoProducer(string $sessionId): void
    {
        unset($this->demoProducers[$sessionId]);
    }

    /**
     * Close the session's entry unless a same-worker reconnect replaced it
     * meanwhile: then the entry, its queue and its waker are the new
     * connection's. A session with no entry at all still has its leftovers cleared.
     */
    public function closeUnlessReplaced(string $sessionId, mixed $response): void
    {
        if ($this->isOpenWith($sessionId, $response) || !$this->isOpen($sessionId)) {
            $this->close($sessionId);
        }
    }

    /**
     * Forget a session entirely. Callers flush the queue to Redis first when
     * durability matters — this drops whatever is left.
     *
     * The buffer goes too. Leaving it behind would let a reconnect on the same
     * session id drain frames from a connection that is already gone, and a
     * session that never reconnects would keep its buffer for the worker's whole
     * life. Cross-reconnect durability is the Redis queue's job, not this map's.
     */
    public function close(string $sessionId): void
    {
        $waker = $this->wakers[$sessionId] ?? null;
        unset(
            $this->wakers[$sessionId],
            $this->sessions[$sessionId],
            $this->redisDirty[$sessionId],
            $this->redisRetry[$sessionId],
            $this->tableDirty[$sessionId],
            $this->queues[$sessionId],
            $this->buffers[$sessionId],
            $this->bufferWarnedAt[$sessionId],
            $this->demoProducers[$sessionId],
        );
        // Last, with the entry already gone: closing the channel resumes a loop
        // parked on it at once, inside this call. Resumed while the session
        // still read as open, it went round, found the closed channel, and span
        // on it without yielding until something else in its pass did.
        $waker?->close();
    }
}
