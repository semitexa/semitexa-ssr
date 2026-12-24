<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Async;

use Swoole\Table;

/**
 * Track R · R3 — the per-stream re-run coalescer (the idempotency invariant,
 * design §C.3 "idempotent + lossy-tolerant").
 *
 * The scope-invalidation signal is data-less and lossy-tolerant: it may arrive
 * more than once (a reconnecting subscriber, overlapping subscriptions, or N
 * rapid mutations of the same resource), and — because one coroutine subscribes
 * per worker on a shared cross-worker subscription store — the SAME logical
 * signal can be resolved to the SAME stream by more than one worker's subscriber.
 * A naive "find → deliver" would then RPUSH N `{__ctrl:rerun}` controls for one
 * stream and trigger a re-run storm. This collapses those duplicates to ONE
 * pending re-run per stream.
 *
 * The mechanism is a single atomic {@see \Swoole\Table::incr()} on a `pending`
 * counter keyed by `streaming_id`:
 *  - `requestRerun()` increments and returns `true` only for the caller that
 *    bumped the counter 0→1 (the first signal for that stream while none is
 *    pending). Every subsequent signal sees a value > 1 and returns `false` —
 *    its `{__ctrl:rerun}` is coalesced into the already-enqueued one.
 *  - `incr` is atomic across workers and coroutines (row-level), so the collapse
 *    holds even when two workers' subscribers race on the same stream — no
 *    {@see \Swoole\Lock} needed.
 *
 * The pending mark is cleared by the loop branch (R4) when it DRAINS the
 * `{__ctrl:rerun}` control off the stream's queue, BEFORE it runs the re-run: a
 * mutation committed while the re-run reads then enqueues a fresh one, instead
 * of being coalesced into a re-run that may have read before it.
 * {@see self::clearPending()} is that R4 seam; R3 never calls it (R3 only sets the
 * mark). Until R4 lands, a test simulates the drain by calling it directly.
 *
 * A mark is believed for {@see self::PENDING_SECONDS}. The control it stands for can be lost on its way
 * (the table of frames is full, its worker died), and a stream marked for good would get no update
 * again. A control that is late, not lost, costs one more re-run.
 *
 * R3 is the subscriber + routing ONLY: this coalescer decides whether to enqueue,
 * it does not execute the re-run.
 */
final class RerunCoalescer
{
    /**
     * The complete schema: an integer `pending` counter per stream, when it was marked, and how many
     * signals found it marked with no time yet. The
     * absence of any DTO/object column keeps this tier serializable and
     * cross-worker, consistent with the R1 tier-separation invariant.
     *
     * @var array<string, int>
     */
    private const COLUMNS = [
        'pending' => 8,
        'since' => 8,
        'undated' => 8,
    ];

    /** A stream drains its controls within a second or two; one that took longer is asked again. */
    public const PENDING_SECONDS = 30;

    public function __construct(
        private readonly Table $table,
        /** @var (\Closure(): int)|null the time, for a test */
        private readonly ?\Closure $clock = null,
    ) {}

    /**
     * Build a real, created {@see \Swoole\Table} for the pending-rerun counters
     * and wrap it. The single place the schema is materialised, so a server
     * lifecycle listener (cross-worker shared mmap, created before worker fork)
     * and a unit test stand up byte-identical coalescers.
     *
     * @param (\Closure(): int)|null $clock the time, for a test
     */
    public static function create(int $maxRows, ?\Closure $clock = null): self
    {
        $table = new Table($maxRows);
        $table->column('pending', Table::TYPE_INT, self::COLUMNS['pending']);
        $table->column('since', Table::TYPE_INT, self::COLUMNS['since']);
        $table->column('undated', Table::TYPE_INT, self::COLUMNS['undated']);
        $table->create();

        return new self($table, $clock);
    }

    /**
     * Atomically record a re-run request for `$streamingId`.
     *
     * @return bool TRUE only for the signal that transitions the stream from
     *              "no pending re-run" to "one pending re-run" (counter 0→1) —
     *              the caller that should enqueue exactly one `{__ctrl:rerun}`.
     *              TRUE as well when the mark is too old to be believed, or no room was left for one.
     *              FALSE when a re-run is already pending — the duplicate is
     *              coalesced and MUST NOT enqueue another control.
     */
    public function requestRerun(string $streamingId): bool
    {
        // incr creates the row at `pending = 1` when absent, else returns the
        // incremented value. Atomic (row-level) across workers and coroutines.
        $key = $this->key($streamingId);
        $pending = (int) @$this->table->incr($key, 'pending', 1);
        if ($pending === 0) {
            return true; // no row for the mark: one re-run too many is better than none
        }
        $now = $this->clock === null ? time() : ($this->clock)();
        if ($pending === 1) {
            $this->table->set($key, ['since' => $now]);

            return true;
        }
        $since = $this->table->get($key, 'since');
        if (!is_int($since)) {
            return true; // drained between the two calls: this signal came after it
        }
        if ($since === 0) {
            // The signal that made the row is about to write the time, or its worker died before it
            // could. The two look the same, so the first to find the row so asks in its place.
            $this->table->set($key, ['since' => $now]);

            return (int) @$this->table->incr($key, 'undated', 1) === 1;
        }
        if ($now - $since < self::PENDING_SECONDS) {
            return false;
        }
        // Two workers may both renew an old mark; that is one re-run too many, once.
        $this->table->set($key, ['since' => $now]);

        return true;
    }

    /**
     * Clear the pending mark for `$streamingId` — the R4 seam. Called by the loop
     * branch when it has drained the `{__ctrl:rerun}` control, before the re-run,
     * so a later mutation's signal can enqueue a fresh re-run. R3 itself never
     * calls this.
     */
    public function clearPending(string $streamingId): void
    {
        $this->table->del($this->key($streamingId));
    }

    public function isPending(string $streamingId): bool
    {
        return $this->table->exist($this->key($streamingId));
    }

    public function count(): int
    {
        return count($this->table);
    }

    /**
     * Mirror the existing session-key discipline
     * ({@see AsyncResourceSseServer::sessionTableKey()} / {@see SubscriptionTable})
     * so an over-long streaming_id is hashed rather than truncated.
     */
    private function key(string $streamingId): string
    {
        return strlen($streamingId) > 63 ? md5($streamingId) : $streamingId;
    }
}
