<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Async;

use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\Support\Row;
use Swoole\Http\Server;
use Swoole\Lock;
use Swoole\Table;

/**
 * Cross-worker delivery over shared memory — the single-server fallback used
 * when Redis is unavailable.
 *
 * Three {@see Table}s, each a distinct hop in the delivery chain:
 *
 *  - **session → worker** answers "which worker holds this session's socket";
 *  - **deliver queue** carries a frame to that worker, which drains it on its
 *    own loop tick;
 *  - **pending queue** holds a frame whose session has no known worker yet, so a
 *    connection that arrives moments later still receives it.
 *
 * Swoole tables are shared memory rather than per-worker state, which is exactly
 * why they can bridge workers at all — and also why every write must survive a
 * reader on another worker with no coordination beyond the table itself.
 *
 * Wired at worker boot and **null until then**. Every method degrades to a safe
 * no-op or a negative answer while unwired, so the SSE path works before the
 * lifecycle listener runs and in tests that never stand up a Swoole server.
 *
 * Note the key discipline: a Swoole table key is capped at 63 bytes, so a longer
 * session id is hashed. {@see tableKey()} is the ONE place that decides this —
 * a second copy that forgot the cap would silently write to a truncated key and
 * deliver to the wrong session, or to none.
 */
final class SseWorkerTables
{
    private const MAX_KEY_LENGTH = 63;

    private ?Server $server = null;
    private ?Table $sessionWorker = null;
    private ?Table $deliver = null;
    private ?Table $pending = null;

    /**
     * Makes a claim and a release exclusive across workers. A release reads the
     * row and then deletes it; a reconnect's claim on another worker between
     * the two was erased (1 882 of 2 000 simultaneous pairs), leaving the tab
     * with no owner row, so deliveries for it were not routed to its worker.
     * Created before the fork with the tables; null where none was wired.
     */
    private ?Lock $ownershipLock = null;

    private const LOCK_WAIT_SECONDS = 0.1;

    /** A session that connects later than this renders its page anew. */
    private const FRAMES_KEPT_SECONDS = 600;

    /** @var array<string, int> when each table was last swept, by the prefix of its frames' keys */
    private array $sweptAt = [];

    /** Releases a lock timeout deferred, kept per worker; past this the oldest stays stale. */
    private const MAX_DEFERRED_RELEASES = 1024;

    /**
     * Releases the lock was not taken for: table key => the releasing
     * connection's token. Finished under the lock by this worker's next
     * claim or release, and only while the row still carries that token.
     *
     * @var array<string, string>
     */
    private array $deferredReleases = [];

    #[WorkerState('Records that this process has warned about a lock it could not take; holds no request data.')]
    private static bool $warnedUnlocked = false;

    /**
     * The token each open connection on this worker wrote into the session
     * table, keyed by its response, so its own teardown can tell whether the
     * session still belongs to it. Weak: a closed response takes its entry.
     *
     * @var \WeakMap<object, string>|null
     */
    private ?\WeakMap $connections = null;

    public function setServer(Server $server): void
    {
        $this->server = $server;
    }

    public function setTables(Table $sessionWorker, Table $deliver, ?Table $pending = null, ?Lock $ownershipLock = null): void
    {
        $this->sessionWorker = $sessionWorker;
        $this->deliver = $deliver;
        $this->pending = $pending;
        $this->ownershipLock = $ownershipLock;
    }

    public function server(): ?Server
    {
        return $this->server;
    }

    /**
     * A Swoole table key is capped at 63 bytes; anything longer is hashed so the
     * key stays unique instead of being truncated into a collision.
     */
    public static function tableKey(string $sessionId): string
    {
        return strlen($sessionId) > self::MAX_KEY_LENGTH ? md5($sessionId) : $sessionId;
    }

    /**
     * This worker's id, or `-1` when there is no server to ask — which callers
     * read as "no worker identity", never as worker zero.
     */
    public function currentWorkerId(): int
    {
        if ($this->server === null) {
            return -1;
        }

        return (int) $this->server->getWorkerId();
    }

    public function canRouteCrossWorker(): bool
    {
        return $this->sessionWorker !== null && $this->deliver !== null && $this->server !== null;
    }

    public function canRecordOwnership(): bool
    {
        return $this->sessionWorker !== null && $this->server !== null;
    }

    public function hasPendingTable(): bool
    {
        return $this->pending !== null;
    }

    /**
     * Claim this session's socket for the current worker. With the connection
     * (its response), the claim also names that connection and when it opened:
     * a reconnect reuses the page's session id, so the previous connection's
     * late teardown must be able to see the session is no longer its own.
     *
     * @return bool whether the claim replaced another connection's: that
     *              connection's loop, on whichever worker, is superseded and the
     *              caller wakes it so it stands down at once
     */
    public function recordOwnership(string $sessionId, ?object $connection = null): bool
    {
        // Table::set merges columns, so a claim that names no connection clears the token.
        $row = ['worker_id' => $this->currentWorkerId(), 'connection' => '', 'opened_seq' => 0];
        // This connection's token before the claim renews it: a connection claiming again replaces nobody.
        $mine = $connection === null ? null : ($this->connections[$connection] ?? null);
        if ($connection !== null) {
            $token = bin2hex(random_bytes(8));
            $this->connections ??= new \WeakMap();
            $this->connections[$connection] = $token;
            $row = ['connection' => $token, 'opened_seq' => SseOrder::next()] + $row;
        }
        $key = self::tableKey($sessionId);
        $replaced = false;
        // Without the lock a claim is still written: a set alone strands nothing.
        $this->exclusively(function () use ($key, $row, $mine, $connection, &$replaced): void {
            $previous = $this->sessionWorker?->get($key);
            $holder = is_array($previous) ? Row::of($previous)->string('connection') : '';
            $replaced = $connection !== null && $holder !== '' && $holder !== $mine;
            $this->sessionWorker?->set($key, $row);
        });

        return $replaced;
    }

    /**
     * When a newer connection took this session over, its {@see SseOrder}
     * number; null while the session is still this connection's, or when
     * nothing recorded who owns it. A superseded connection's teardown reaps
     * only rows numbered before it and leaves the session's
     * ownership, auth mapping and live state to the connection holding them.
     */
    public function supersededAt(string $sessionId, object $connection): ?int
    {
        $mine = $this->connections[$connection] ?? null;
        $row = $mine === null ? false : $this->sessionWorker?->get(self::tableKey($sessionId));
        if (!is_array($row)) {
            return null;
        }
        $owner = Row::of($row);
        $current = $owner->string('connection');

        return $current === '' || $current === $mine ? null : $owner->int('opened_seq');
    }

    /**
     * Drop the claim — unless a named connection releases it and the session
     * has meanwhile been claimed by another one, whose claim it would erase.
     */
    public function releaseOwnership(string $sessionId, ?object $connection = null): void
    {
        $ran = $this->exclusively(function () use ($sessionId, $connection): void {
            if ($connection !== null && $this->supersededAt($sessionId, $connection) !== null) {
                return;
            }
            $this->sessionWorker?->del(self::tableKey($sessionId));
        }, runUnlocked: false);
        // Never deleted unlocked: that read-then-delete is the race the lock
        // closes. Finished later, under the lock, if the claim is still ours.
        $token = $connection !== null ? ($this->connections[$connection] ?? null) : null;
        if (!$ran && $token !== null) {
            unset($this->deferredReleases[self::tableKey($sessionId)]);
            $this->deferredReleases[self::tableKey($sessionId)] = $token;
            if (count($this->deferredReleases) > self::MAX_DEFERRED_RELEASES) {
                unset($this->deferredReleases[array_key_first($this->deferredReleases)]);
            }
        }
    }

    /** Under the lock: drop each deferred release's row that its connection still holds. */
    private function finishDeferredReleases(): void
    {
        foreach ($this->deferredReleases as $key => $token) {
            $key = (string) $key; // a session id of digits only is an int by now
            $row = $this->sessionWorker?->get($key);
            if (is_array($row) && Row::of($row)->string('connection') === $token) {
                $this->sessionWorker?->del($key);
            }
        }
        $this->deferredReleases = [];
    }

    /**
     * Run $section under the ownership lock, waiting at most LOCK_WAIT_SECONDS:
     * the section is two table operations, so a longer wait means the holder
     * died inside it and the process-shared mutex will never be released.
     * Then $section runs unlocked or not at all, as $runUnlocked says, and
     * this process says so once, instead of every worker blocking on every
     * connection until the server restarts. Whether $section ran is returned.
     */
    private function exclusively(\Closure $section, bool $runUnlocked = true): bool
    {
        $lock = $this->ownershipLock;
        if ($lock === null) {
            $section();

            return true;
        }
        // @phpstan-ignore arguments.count (the stubs predate Swoole 6's lock(int $operation, float $timeout))
        if ($lock->lock(LOCK_EX, self::LOCK_WAIT_SECONDS) !== true) {
            if (!self::$warnedUnlocked) {
                self::$warnedUnlocked = true;
                StaticLoggerBridge::warning('ssr', 'SSE ownership lock not acquired in time (a worker may have died holding it)', [
                    'wait_seconds' => self::LOCK_WAIT_SECONDS,
                    'section' => $runUnlocked ? 'ran unlocked' : 'skipped',
                ]);
            }
            if ($runUnlocked) {
                $section();
            }

            return $runUnlocked;
        }
        try {
            $this->finishDeferredReleases();
            $section();
        } finally {
            $lock->unlock();
        }

        return true;
    }

    /** Whether this worker holds the session's current connection, or nothing records who does. */
    public function ownedHere(string $sessionId): bool
    {
        $owner = $this->ownerWorkerId($sessionId);

        return $owner === null || $owner === $this->currentWorkerId();
    }

    public function isOwnedSomewhere(string $sessionId): bool
    {
        return $this->sessionWorker !== null
            && $this->sessionWorker->get(self::tableKey($sessionId)) !== false;
    }

    /**
     * Which worker holds this session, or `null` when nothing claims it.
     */
    public function ownerWorkerId(string $sessionId): ?int
    {
        if ($this->sessionWorker === null) {
            return null;
        }

        $row = $this->sessionWorker->get(self::tableKey($sessionId));

        return is_array($row) ? Row::of($row)->int('worker_id') : null;
    }

    /**
     * Hand a frame to another worker.
     *
     * @param array<string, mixed> $data
     * @return bool `false` when there is no deliver table or the payload cannot
     *              be encoded, so the caller keeps walking the fallback chain.
     */
    public function queueForWorker(string $sessionId, int $targetWorkerId, array $data): bool
    {
        $payload = self::encode($data);
        if ($this->deliver === null || $payload === null) {
            return false;
        }

        // A full table refuses a row: the frame was reported queued and lost.
        // The target's signal row is made first (an incr of 0), so the bump
        // after the frame never needs a row the full table cannot give: a
        // frame parked with no signal moved is one its worker never reads.
        $signal = self::DELIVERY_SIGNAL_PREFIX . $targetWorkerId;
        $row = ['session_id' => $sessionId, 'worker_id' => $targetWorkerId, 'payload' => $payload];
        do {
            if (!$this->deliver->exists($signal)) {
                @$this->deliver->incr($signal, 'worker_id', 0);
            }
            $parked = $this->deliver->exists($signal) && @$this->deliver->set(uniqid('d_', true), $row);
        } while (!$parked && $this->forgetOld($this->deliver, 'd_'));
        if (!$parked) {
            $this->saidFull('deliver');

            return false;
        }
        // After the row, so a reader that sees the signal move finds the frame.
        $this->deliver->incr($signal, 'worker_id', 1);

        return true;
    }

    /**
     * One row per worker in the deliver table, whose `worker_id` column is
     * not a worker but a counter: bumped by every {@see queueForWorker()} for
     * that worker. It has no session, so no drain reads it as a frame.
     *
     * WHY: this path is taken exactly when Redis refused the frame, so no wake
     * can be published for it, and the target's loop may be parked for seconds
     * on a subscription that still reads healthy. The target reads this one
     * cell on a timer and looks at the table only when it moved — an idle
     * worker never scans, and no stream does any work of its own.
     */
    private const DELIVERY_SIGNAL_PREFIX = 'sig_';

    /** This worker's delivery counter: it moved when a frame was parked here since the last read. */
    public function deliverySignal(): int
    {
        $value = $this->deliver?->get(self::DELIVERY_SIGNAL_PREFIX . $this->currentWorkerId(), 'worker_id');

        return is_int($value) ? $value : 0;
    }

    /**
     * The sessions that have a frame parked for this worker — one table scan,
     * made only after {@see deliverySignal()} moved.
     *
     * @return list<string>
     */
    public function sessionsWithDeliveries(): array
    {
        $workerId = $this->currentWorkerId();
        $sessions = [];
        foreach ($this->deliver ?? [] as $row) {
            $values = is_array($row) ? Row::of($row) : null;
            $sessionId = trim($values?->string('session_id') ?? '');
            if ($values !== null && $sessionId !== '' && $values->int('worker_id', -1) === $workerId) {
                $sessions[$sessionId] = true;
            }
        }

        // Sorted: the table iterates in hash order, and the keys are uniqid()s.
        $ids = array_map(strval(...), array_keys($sessions));
        sort($ids);

        return $ids;
    }

    /**
     * Park a frame for a session with no known owner yet.
     *
     * @param array<string, mixed> $data
     */
    public function queuePending(string $sessionId, array $data): bool
    {
        $this->pendingWasFull = false;
        $payload = self::encode($data);
        if ($this->pending === null || $payload === null) {
            return false;
        }

        $row = ['session_id' => $sessionId, 'payload' => $payload];
        do {
            $held = @$this->pending->set(uniqid('p_', true), $row);
        } while (!$held && $this->forgetOld($this->pending, 'p_'));
        if (!$held) {
            $this->saidFull('pending');
            // After the log, which may yield: set last, nothing runs before deliver() reads it.
            $this->pendingWasFull = true;

            return false;
        }

        return true;
    }

    /**
     * Drops the frames of sessions that never came back: only a connection of the same session took
     * them, so they gathered until the table was full for good. A key is a uniqid(), which begins with
     * the second it was made. At most once a second: a full table refuses thousands of frames.
     *
     * @return bool whether any row was freed
     */
    private function forgetOld(Table $table, string $prefix): bool
    {
        $now = time();
        if ($now === ($this->sweptAt[$prefix] ?? null)) {
            return false;
        }
        $this->sweptAt[$prefix] = $now;
        $old = [];
        foreach ($table as $key => $row) {
            if (is_string($key) && str_starts_with($key, $prefix) && hexdec(substr($key, 2, 8)) < $now - self::FRAMES_KEPT_SECONDS) {
                $old[] = $key;
            }
        }
        foreach ($old as $key) {
            $table->del($key);
        }

        return $old !== [];
    }

    /**
     * Whether the last {@see queuePending()} was refused for want of room,
     * not for want of a table or a payload JSON can write: only that frame
     * is dropped rather than buffered (the buffer replays before pending).
     */
    public function pendingWasFull(): bool
    {
        return $this->pendingWasFull;
    }

    private bool $pendingWasFull = false;

    /** @var array<string, array{refused: int, saidAt: float}> per table: frames refused since it was last said, and when */
    private array $saidFull = [];

    private const SAY_FULL_EVERY = 60.0;

    /**
     * Said at the first refusal, then at most once a minute with the count:
     * a full table under load refuses thousands of frames, and a second
     * incident days later is said too.
     */
    private function saidFull(string $table): void
    {
        $state = $this->saidFull[$table] ?? ['refused' => 0, 'saidAt' => -INF];
        $state['refused']++;
        if (microtime(true) - $state['saidAt'] >= self::SAY_FULL_EVERY) {
            StaticLoggerBridge::warning('ssr', "SSE {$table} table is full: {$state['refused']} frame(s) refused since last said", [
                'table' => $table,
                'refused' => $state['refused'],
                'worker_id' => $this->currentWorkerId(),
            ]);
            $state = ['refused' => 0, 'saidAt' => microtime(true)];
        }
        $this->saidFull[$table] = $state;
    }

    /**
     * Take every payload that waits for a session's new connection, deleting the rows: the pending
     * ones, and those parked for a worker, also for one that held the session before and reads them
     * no more.
     *
     * Take-all is right here, unlike {@see readDeliveriesFor()}: a row is
     * consumed by the act of being handed to a connection that has just opened,
     * and a payload that fails to decode is dropped rather than left to be
     * re-read forever. Keys are not returned because the caller has nothing left
     * to do with them.
     *
     * @return list<string> encoded payloads, in the order they came
     */
    public function takeWaitingFor(string $sessionId): array
    {
        $payloads = [];
        foreach (array_filter([$this->pending, $this->deliver]) as $table) {
            foreach ($this->rowsOf($table, $sessionId) as $key => $row) {
                $payloads[substr($key, 2)] = $row->string('payload');
                $table->del($key);
            }
        }
        ksort($payloads, SORT_STRING);

        return array_values($payloads);
    }

    /**
     * Rows addressed to one worker AND one session, WITHOUT deleting them.
     *
     * Read and delete are deliberately separate here, unlike the pending table.
     * The deliver drain consumes a row only if it actually got the frame out: a
     * failed socket write must LEAVE the row for the next tick, and a stream that
     * closes mid-drain must leave everything after it untouched. A take-all API
     * would silently drop exactly those frames.
     *
     * @return list<array{key: string, payload: string}> in the order they came
     */
    public function readDeliveriesFor(int $workerId, string $sessionId): array
    {
        $rows = [];
        foreach ($this->rowsOf($this->deliver, $sessionId) as $key => $row) {
            if ($row->int('worker_id', -1) === $workerId) {
                $rows[] = ['key' => $key, 'payload' => $row->string('payload')];
            }
        }

        return $rows;
    }

    /**
     * The frames a table holds for a session, in the order they came: a table is read in the order of
     * its keys' hashes, and a key is a uniqid(), which begins with the time it was made.
     *
     * @return array<string, Row> by key
     */
    private function rowsOf(?Table $table, string $sessionId): array
    {
        $rows = [];
        foreach ($table ?? [] as $key => $row) {
            $values = is_array($row) ? Row::of($row) : null;
            if ($values !== null && is_string($key) && trim($values->string('session_id')) === $sessionId) {
                $rows[$key] = $values;
            }
        }
        ksort($rows, SORT_STRING);

        return $rows;
    }

    /** Consume one deliver row, once the caller knows the frame is out. */
    public function deleteDelivery(string $key): void
    {
        $this->deliver?->del($key);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function encode(array $data): ?string
    {
        $payload = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($payload) ? $payload : null;
    }
}
