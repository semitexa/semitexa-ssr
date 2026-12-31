<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Async;

use Semitexa\Core\Support\Row;
use Swoole\Table;

/**
 * Track R · Intended Grid Model · Phase 2 (C2) — the per-stream view-change
 * coalescer: the "latest view wins, collapse pending" discipline for a
 * `{__ctrl:viewchange}` command, the direct analogue of {@see RerunCoalescer}.
 *
 * A grid that holds ONE open stream turns every paging / filter / sort change into
 * a view-change COMMAND on a separate request. A rapid burst (type-ahead search,
 * fast pager clicks) must NOT storm one re-run per keystroke. This collapses a
 * burst to ONE pending re-run per stream AND keeps the LATEST view's params, so the
 * single re-run that drains re-queries the final view — not the first.
 *
 * Two differences from {@see RerunCoalescer}, both essential to a view-change:
 *  1. **A params slot.** A mutation-driven re-run is data-less (re-query the same
 *     view); a view-change re-run carries NEW params. The latest params are written
 *     into a cross-worker `params` column each command, so a coalesced burst keeps
 *     the final view (last-write-wins) rather than the first.
 *  2. **A separate counter.** Kept distinct from {@see RerunCoalescer} so a
 *     mutation re-run and a view-change re-run never suppress each other — a lead
 *     arriving mid-search and a search keystroke are independent signals.
 *
 * The mechanism mirrors R3: an atomic {@see \Swoole\Table::incr()} `pending`
 * counter gates the enqueue (only the 0→1 transition enqueues a control; later
 * commands in the window coalesce). The command intake
 * ({@see AsyncResourceSseServer::submitViewChange()}) calls {@see self::submit()};
 * the owning worker's loop branch ({@see AsyncResourceSseServer::handleControlFrame()})
 * calls {@see self::consume()} which atomically reads the latest params and marks
 * them taken, re-arming the next burst. Cross-worker by construction (shared
 * {@see \Swoole\Table} mmap, created pre-fork alongside the R3 coalescer), because
 * the command request and the held-open stream are usually on different workers.
 *
 * A mark is believed for {@see self::PENDING_SECONDS}, as in {@see RerunCoalescer}: the control it
 * stands for can be lost on its way (a full table or queue drops it, its worker dies), and a grid
 * marked for good answered no page and no search again. A control that was late and not lost comes
 * after the one asked for in its place: the row says that its view is taken ({@see self::isTaken()}),
 * and stays until the subscription goes ({@see self::forget()}).
 */
final class ViewChangeCoalescer
{
    /**
     * `pending` — the atomic 0→1 enqueue gate (mirrors {@see RerunCoalescer}).
     * `params` — the latest view's params as a JSON string (last-write-wins). 4 KB
     * is far above any grid's flat filter/paging/sort set; an over-long encode is
     * truncated → decode fails → an empty override (a safe no-op re-run), never a
     * crash.
     * `since` — when the control was last asked for.
     *
     * @var array<string, int>
     */
    private const COLUMNS = [
        'pending' => 8,
        'since' => 8,
        'params' => 4096,
    ];

    /** Shorter than {@see RerunCoalescer::PENDING_SECONDS}: a person waits for this one, and presses again. */
    public const PENDING_SECONDS = 5;

    public function __construct(
        private readonly Table $table,
        /** @var (\Closure(): int)|null the time, for a test */
        private readonly ?\Closure $clock = null,
    ) {}

    /**
     * Build a real, created {@see \Swoole\Table} for the view-change counters +
     * params slot and wrap it. The single place the schema is materialised, so the
     * server-lifecycle listener (cross-worker shared mmap, created before worker
     * fork) and a unit test stand up byte-identical coalescers.
     *
     * @param (\Closure(): int)|null $clock the time, for a test
     */
    public static function create(int $maxRows, ?\Closure $clock = null): self
    {
        $table = new Table($maxRows);
        $table->column('pending', Table::TYPE_INT, self::COLUMNS['pending']);
        $table->column('since', Table::TYPE_INT, self::COLUMNS['since']);
        $table->column('params', Table::TYPE_STRING, self::COLUMNS['params']);
        $table->create();

        return new self($table, $clock);
    }

    /**
     * Record a view-change command for `$streamingId`: store its params as the
     * latest view (overwrite) and atomically gate the enqueue.
     *
     * @param array<string, mixed> $params the command's new view params
     * @return bool TRUE only for the command that transitions the stream from "no
     *              pending view-change" to "one pending" (counter 0→1) — the caller
     *              that should enqueue exactly one `{__ctrl:viewchange}` control.
     *              TRUE as well when the mark is too old to be believed, or no room was left for one.
     *              FALSE when one is already pending — the command is coalesced (its
     *              params still overwrote the slot, so the LATEST view wins) and MUST
     *              NOT enqueue another control.
     */
    public function submit(string $streamingId, array $params): bool
    {
        $key = $this->key($streamingId);

        // The params first, then the atomic gate. set() with only `params` keeps
        // an existing row's counter and creates a missing row at pending=0, so
        // a pending >= 1 row is only ever made by the incr that returns 1, whose
        // caller enqueues the control that will consume it. A consume() between
        // the two cannot leave a pending row with no control in flight (the other
        // order did, in 247 of 300 bursts of 4 workers): at worst this command
        // asks for one re-run too many. So the class needs no lock.
        $params = self::encode($params);
        $now = $this->clock === null ? time() : ($this->clock)();
        // No row, and one whose view was taken, read as a mark of long ago. Nor is there a row
        // when the table is full, where set() and incr() warn: one re-run too many is better than none.
        $old = $now - $this->number($key, 'since') >= self::PENDING_SECONDS;
        @$this->table->set($key, ['params' => $params] + ($old ? ['since' => $now] : []));

        return (int) @$this->table->incr($key, 'pending', 1) === 1 || $old;
    }

    /**
     * The control went nowhere, as far as its sender knows: the next command is to ask for another at once. The view
     * stays, for a control that got through after all reads the latest one here.
     */
    public function askAgain(string $streamingId): void
    {
        $key = $this->key($streamingId);
        if ($this->table->exist($key)) {
            $this->table->set($key, ['since' => 0]);
        }
    }

    /**
     * Whether the latest view was read and none came after it: a control of a view put here is a late one now.
     * A row without params gave no view to anybody ({@see self::consume()}).
     */
    public function isTaken(string $streamingId): bool
    {
        $row = $this->table->get($this->key($streamingId)); // at once: a forget() between two reads is no taken view

        return is_array($row) && ($row['pending'] ?? null) === 0 && ($row['params'] ?? '') !== '';
    }

    /** The subscription is gone, and its row with it. */
    public function forget(string $streamingId): void
    {
        $this->table->del($this->key($streamingId));
    }

    /**
     * The rows no subscription has: its worker died before {@see forget()}, or another one wrote right after
     * it. A stream that found the table of subscriptions full goes on without a row there, so a view that
     * waits for its control is only taken when it is older than any open stream can be.
     *
     * @param int $oldest when the oldest stream still open may have begun
     */
    public function forgetWithout(SubscriptionTable $subscriptions, int $oldest): void
    {
        $gone = [];
        foreach ($this->table as $key => $row) {
            $waits = is_array($row) && Row::of($row)->int('since') >= $oldest;
            if (is_scalar($key) && !$waits && !$subscriptions->has((string) $key)) {
                $gone[] = (string) $key;
            }
        }
        array_map($this->table->del(...), $gone);
    }

    /** 0 when there is no row. */
    private function number(string $key, string $column): int
    {
        $value = $this->table->get($key, $column);

        return is_int($value) ? $value : 0;
    }

    /**
     * Atomically read the latest view's params for `$streamingId` and mark them taken
     * (re-arming the next burst). Called by the loop branch (R4) when it drains a
     * `{__ctrl:viewchange}` control. Returns null when nothing is pending (the
     * decisive cross-worker / torn-down edge — a safe no-op re-run is skipped),
     * and when the row holds no params (a forget() raced a submit();
     * the control carries that command's params inline).
     *
     * @return array<string, mixed>|null
     */
    public function consume(string $streamingId): ?array
    {
        $key = $this->key($streamingId);
        if ($this->number($key, 'pending') === 0) {
            return null;
        }
        // First the mark, then the view: a submit() between the two is either read here or sends
        // a control of its own. Taken regardless: a present-but-undecodable row is consumed too,
        // so a later command can re-arm rather than coalesce into a dead mark.
        $this->table->set($key, ['pending' => 0, 'since' => 0]);
        $row = $this->table->get($key);
        if (!is_array($row)) {
            return null;
        }
        // A row the gate made alone: a forget() took the params
        // between a submit()'s set and its incr. That submit's control carries
        // its params inline; null sends the caller to them.
        $params = Row::of($row)->string('params');
        if ($params === '') {
            return null;
        }

        return self::decode($params);
    }

    public function isPending(string $streamingId): bool
    {
        return $this->number($this->key($streamingId), 'pending') > 0;
    }

    /**
     * Peek the latest stored params WITHOUT consuming (tests / introspection).
     *
     * @return array<string, mixed>|null
     */
    public function peek(string $streamingId): ?array
    {
        $row = $this->table->get($this->key($streamingId));
        if (!is_array($row)) {
            return null;
        }

        return self::decode(Row::of($row)->string('params'));
    }

    public function count(): int
    {
        return count($this->table);
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function encode(array $params): string
    {
        try {
            return json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return '';
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $json): array
    {
        if ($json === '') {
            return [];
        }
        $decoded = json_decode($json, true);

        return is_array($decoded) ? Row::keyedByName($decoded) : [];
    }

    /**
     * Mirror the existing session-key discipline ({@see RerunCoalescer::key()} /
     * {@see SubscriptionTable}) so an over-long streaming_id is hashed rather than
     * truncated past the {@see \Swoole\Table} key limit.
     */
    private function key(string $streamingId): string
    {
        return strlen($streamingId) > 63 ? md5($streamingId) : $streamingId;
    }
}
