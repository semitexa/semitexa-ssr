<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Async;

use Semitexa\Core\Support\Row;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Container\SemitexaContainer;
use Semitexa\Core\Pipeline\ReRun\ReRunContext;
use Semitexa\Core\Pipeline\ReRun\ReRunnerInterface;
use Semitexa\Core\Pipeline\RequestTracerInterface;
use Semitexa\Core\Server\SseFrame;
use Semitexa\Core\Server\SseTransportInterface;
use Semitexa\Ssr\Application\Service\DeferredBlockOrchestrator;
use Semitexa\Ssr\Configuration\IsomorphicConfig;
use Semitexa\Ssr\Domain\Contract\SseSessionQueueInterface;
use Semitexa\Ssr\Domain\Contract\SubscriptionFactoryInterface;
use Semitexa\Ssr\Domain\Model\SubscriptionRecord;
use Predis\Client;
use Swoole\Http\Request;
use Semitexa\Ssr\Domain\Contract\FeedStreamSinkInterface;
use Swoole\Http\Response;

/**
 * The SSE serving path as a container-managed, worker-scoped singleton.
 *
 * `tk-facades-sse-server`: this is the former body of the
 * {@see AsyncResourceSseServer} static facade with every `static` dropped —
 * per-worker state (session registries, worker tables, connection caps) now
 * lives on this one instance, wired into the facade slot at worker boot by
 * {@see \Semitexa\Ssr\Application\Service\Server\Lifecycle\WireCoreInstancesListener}.
 * Inject it with `#[InjectAsReadonly]` instead of calling the facade statics;
 * the facade remains only for static-context callers.
 *
 * Collaborators stay nullable/lazy exactly as they were on the facade:
 * {@see SseRuntime} documents why null-until-wired is deliberate.
 */
#[AsService]
final class SseServer implements FeedStreamSinkInterface
{
    /**
     * Strict shape for an anonymous bearer-channel subscriber id.
     *
     * 128 bits of entropy (16 random bytes hex-encoded) with the `sse_` prefix.
     * Platform-UI mints ids of this shape; the KISS endpoint admits anonymous
     * bare GET requests only when the supplied session_id matches.
     *
     * Owned by {@see SseRequestGuard} since `ep-slay-sse-god-class`; aliased here
     * because callers outside this package read it from the facade.
     */
    public const SAFE_BEARER_SESSION_ID_PATTERN = SseRequestGuard::SAFE_BEARER_SESSION_ID_PATTERN;

    /**
     * Stream Lifecycle · Axis 1(b) — the single server-side source of new stream
     * ids. Mints a server-authoritative id of the SAME safe shape every store
     * already keys on (`sse_<32hex>`, 128 bits of CSPRNG entropy), so it satisfies
     * {@see self::SAFE_BEARER_SESSION_ID_PATTERN}, the {@see SubscriptionTable}
     * key discipline, and the anti-injection table-key validator with no other
     * change. The server owns id generation: the held-open resource stream mints
     * here at connect ({@see serveResourceStream()}) and announces it as the first
     * `ui.stream.id` SSE event so a Phase-3 client can adopt it. Lives in `ssr`
     * (not `core`) because the id is meaningful only to the SSE serving path that
     * keys, delivers, and reaps by it.
     */
    public function mintStreamId(): string
    {
        return 'sse_' . bin2hex(random_bytes(16));
    }

    /**
     * Short-lived KISS transport: flush queued frames + close. Default for
     * public/guest pages that opt into the canonical subscriber channel —
     * bounds worker coroutine / FD pressure by not holding the connection
     * open after the queue is drained.
     */
    public const TRANSPORT_MODE_DRAIN = SseTransportModePolicy::MODE_DRAIN;

    /**
     * Long-lived KISS transport: enter the existing while-loop and stay
     * open until max-age / done / disconnect. Reserved for authenticated
     * dashboards, admin/internal tools, monitoring, terminal-like
     * interfaces, and other explicitly trusted deployments.
     */
    public const TRANSPORT_MODE_LIVE = SseTransportModePolicy::MODE_LIVE;

    /**
     * No explicit mode supplied. Behaviour:
     *   - deferred_request_id present, authenticated session, or
     *     SSE_PUBLIC_ANONYMOUS=1 → preserve the existing long-lived loop
     *     (legacy callers, deferred SSR streams);
     *   - safe anonymous bearer (`sse_<32hex>`) only → upgrade to drain so
     *     a guest page that forgot the mode marker does NOT silently open
     *     a long-lived stream.
     */


    /** @see SseTransportModePolicy::HEARTBEAT_INTERVAL_SECONDS */
    private const HEARTBEAT_INTERVAL_SECONDS = SseTransportModePolicy::HEARTBEAT_INTERVAL_SECONDS;

    /**
     * Drain-loop tick while no {@see SseWakeSubscriber} is subscribed (no Redis,
     * a reconnect): short enough that a queued frame leaves promptly.
     */
    private const HELD_OPEN_TICK_SECONDS = 0.2;


    /**
     * Track R · R8a — the set of request paths served by the SSE intercept,
     * keyed for O(1) membership (`path => true`).
     *
     * Populated per worker by {@see WireSseServedPathsListener} from every
     * discovered route whose `transport` is {@see TransportType::Sse} — so the
     * serve dispatch in {@see handle()} keys on the route's declared transport,
     * not on a hardcoded path. `/__semitexa_kiss` is itself a `transport: Sse`
     * route ({@see \Semitexa\Ssr\Application\Payload\Request\SseKissPayload}), so
     * it lands in this set and continues to be served by the same generalized
     * path — no kiss-specific branch survives.
     *
     * @var array<string, true>
     */

    /**
     * Swoole-free SSE write port (core contract). The Swoole adapter binds
     * lazily as a soft runtime dependency, mirroring how the rest of the
     * Swoole runtime adapters are wired. Held here so the byte-writing path
     * goes through the {@see SseTransportInterface} contract rather than
     * touching `Swoole\Http\Response::write()` directly.
     */

    /**
     * Track R · R4 — the loop branch's worker-static collaborators.
     *
     * The re-run unit is core (R2's {@see ReRunnerInterface}); the loop body
     * stays here in ssr, bridged to it by this worker-static reference (design
     * §B.3 "loop body stays in ssr, re-run unit is core, bridged by a
     * worker-static closure"). The coalescer (R3) is the cross-worker
     * idempotency table whose pending mark R4 CLEARS after handling a control,
     * re-arming the next mutation's signal.
     *
     * Both are null until the live binding is wired (R8 / the dispatcher-wiring
     * brick). While null a `{__ctrl:rerun}` is a SAFE no-op — dropped without a
     * re-run and without ever reaching the socket — so R4 is inert until lit up,
     * keeping {@see handleControlFrame()} plain-constructable (no DI binding,
     * mirroring R1/R3/R5).
     */

    /**
     * Track R · Intended Grid Model · Phase 2 (C2) — the view-change coalescer.
     *
     * The cross-worker "latest view wins, collapse pending" table for a
     * `{__ctrl:viewchange}` command (distinct from {@see $rerunCoalescer} so a
     * mutation re-run and a view-change re-run never suppress each other). Wired
     * alongside the rerun coalescer; null until then — while null a view-change is
     * carried inline in the control payload as a best-effort, uncoalesced fallback.
     */

    /**
     * Track R · R8c (C2) — the per-worker connect coordinator (R5) that the
     * held-open resource stream ({@see serveResourceStream()}) drives on
     * connect/disconnect to populate / reap the three-tier subscription store and
     * subscribe-on-first / unsubscribe-on-last. Wired live by
     * {@see \Semitexa\Ssr\Application\Service\Server\Lifecycle\WireTrackRConsumerListener}.
     * Null until wired (and on the kiss path, which has no resource subscription) —
     * a null coordinator makes the consumer-half a safe no-op.
     */

    /**
     * SSE transport unification · Phase 1 — builds a multiplexed subscription
     * (record + re-run context) on this worker from a subscribe control, so one
     * KISS connection can host many subscriptions. Wired by
     * {@see \Semitexa\Ssr\Application\Service\Server\Lifecycle\WireTrackRConsumerListener};
     * until then a subscribe control is a safe no-op.
     */

    /**
     * `ep-slay-sse-god-class` — the extracted admission-control collaborator.
     * Unlike the wired slots above this one is self-creating ({@see requestGuard()}),
     * so it is never null at use and needs no lifecycle listener.
     */
    private ?SseRequestGuard $requestGuard = null;

    /** `ep-slay-sse-god-class` — the extracted stream-lifetime policy. Self-creating, stateless. */
    private ?SseTransportModePolicy $transportModePolicy = null;

    /** `ep-slay-sse-god-class` — the extracted wire-shape factory. Self-creating, stateless. */
    private ?SseFrameFactory $frameFactory = null;

    /**
     * `ep-slay-sse-god-class` — the extracted connection-cap accounting. Unlike
     * its stateless siblings this one HOLDS the per-worker counters, so the
     * single lazily-created instance is what keeps the caps meaningful.
     */
    private ?SseConnectionLimiter $connectionLimiter = null;

    /** `ep-slay-sse-god-class` — the extracted Redis pool + session-queue store. */
    private ?SseRedisPool $redisPoolResolver = null;
    private ?SseSessionQueueInterface $redisSessionQueue = null;

    /** `ep-slay-sse-god-class` — the extracted user<->session index. */
    private ?SseAuthSessionMap $authSessionMap = null;

    /**
     * `ep-slay-sse-god-class` — the extracted coroutine-local re-run depth.
     * {@see SseReRunScope} documents why the locality is load-bearing.
     */
    private ?SseReRunScope $reRunScope = null;

    /** `ep-slay-sse-god-class` — the extracted per-session coroutine tracker. */
    private ?SseSessionCoroutines $sessionCoroutines = null;

    // Session coroutines replay the spawning request's execution context from it.
    #[InjectAsReadonly]
    protected SemitexaContainer $container;

    /** `ep-slay-sse-god-class` — the extracted per-worker session/queue/buffer state. */
    private ?SseSessionRegistry $sessionRegistry = null;

    /** `ep-slay-sse-god-class` — the extracted shared-memory cross-worker transport. */
    private ?SseWorkerTables $workerTables = null;

    /** `ep-slay-sse-god-class` — the eight worker-boot collaborators, gathered. */
    private ?SseRuntime $runtime = null;

    /**
     * {@see handleControlFrame()} outcomes, the two this class still decides
     * between: HANDLED_CONTINUE → the control was consumed (re-run frame
     * written, or a safe no-op), the drain continues; HANDLED_CLOSE → the
     * re-run TERMINATEd (lost access) or the fresh-frame write failed, the
     * stream must close. A control marker is a SIGNAL, never bytes for the
     * wire (§C.4).
     *
     * The NOT_CONTROL alias and the control-KIND aliases (KEY, RERUN,
     * VIEWCHANGE, SUBSCRIBE, UNSUBSCRIBE) left with `ep-slay-sse-god-class`:
     * recognising a kind is SseControlRouter's job now, and it reads them off
     * SseControlFrame directly. The aliases stayed behind pointing at the same
     * constants with nothing using them. Likewise `$controlRouter`, which
     * controlRouter() deliberately does not cache — it builds a fresh router
     * per frame, as its own docblock explains.
     */
    private const CTRL_HANDLED_CONTINUE = SseControlFrame::HANDLED_CONTINUE;
    private const CTRL_HANDLED_CLOSE = SseControlFrame::HANDLED_CLOSE;

    public function handle(Request $request, Response $response): bool
    {
        $server = is_array($request->server) ? $request->server : [];
        $path = is_string($server['path_info'] ?? null) ? $server['path_info'] : '';
        if ($path === '') {
            $uri = is_string($server['request_uri'] ?? null) ? $server['request_uri'] : '/';
            $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        }

        // Track R · R8a — serve any route that DECLARES transport: Sse, not a
        // hardcoded path. The served-path set is built from the discovered
        // routes' transport (see {@see $sseServedPaths} / WireSseServedPathsListener),
        // so /__semitexa_kiss continues to be served via the same generalized
        // dispatch (it declares transport: Sse) while an own-route SSE endpoint
        // declaring transport: Sse is served on equal footing — no path branch.
        // (Two historical reserved-path intercepts were removed here — both were
        // dead/redundant branches retired once all SSE unified on kiss: an
        // unreachable orphaned-client route, and a byte-identical duplicate alias.)
        if ($this->shouldServeAsSse($path)) {
            $this->handleSse($request, $response);
            return true;
        }

        return false;
    }

    /**
     * Track R · R8a — does the resolved route for $path declare transport: Sse?
     *
     * Membership in {@see $sseServedPaths} is equivalent to `transport === Sse`:
     * the set is populated exclusively from routes whose declared transport is
     * {@see TransportType::Sse}. A non-Sse route's path is absent, so it is NOT
     * served as a stream (the dispatch is correct, not over-broad).
     */
    /**
     * Open the HTTP side of an SSE stream and register the session.
     *
     * Shared by the kiss admit path and by a held-open resource stream: both
     * need the same status line, the same four headers, and the same
     * tenant-capturing session open. Written twice before
     * ep-slay-sse-god-class-2, byte for byte.
     *
     * `X-Accel-Buffering: no` is the one header worth knowing about — without it
     * nginx buffers the stream and every frame arrives late, in a batch, which
     * looks exactly like a broken application.
     */
    private function beginSseResponse(Response $response, string $sessionId): void
    {
        \Semitexa\Core\Server\InFlightRequests::streaming(); // a stream from here: the exit drain cancels it at once
        SseStreamHead::send($response);

        // Capture the tenant THIS connection resolved, in its own coroutine where
        // TenantContext is authoritative (TenancyPhase ran before route dispatch),
        // so a later multiplex subscribe scopes its record from the connecting
        // tenant rather than the draining coroutine's ambient one.
        $this->sessionRegistry()->open($sessionId, $response, $this->currentTenantId(), $this->currentTenantBlob());
    }

    /**
     * Arrange for the session to be torn down exactly once, however this
     * connection ends.
     *
     * Registered BEFORE any work that can throw. Without it, a throw from the
     * headers, a frame write, the deferred door or the drain loop unwinds past
     * the teardown and leaves the {@see SseConnectionLimiter} slot held for the
     * worker's entire life; after enough such throws the worker answers 429 to
     * every new SSE connection while serving none. `Coroutine::defer` covers the
     * coroutine path (normal return AND uncaught throw); the returned closure is
     * for callers to invoke on their normal exits, and on the non-coroutine path
     * that Swoole makes impossible for SSE but tests still reach. The captured
     * flag keeps it single-shot either way.
     *
     * Pinned by SseConnectionCounterLeakTest.
     *
     * @return \Closure(SseHeldOpenState|null=): void
     */
    private function registerExactlyOnceTeardown(string $sessionId, Response $response): \Closure
    {
        $closed = false;
        $close = function (?SseHeldOpenState $state = null) use (&$closed, $sessionId, $response): void {
            if ($closed) {
                return;
            }
            $closed = true;
            $this->closeSession($sessionId, $response, $state);
        };

        if (class_exists(\Swoole\Coroutine::class, false) && \Swoole\Coroutine::getCid() > 0) {
            \Swoole\Coroutine::defer(static fn () => $close()); // Swoole gives a deferred function what the coroutine returned
        }

        return $close;
    }

    /**
     * Turn an accepted request into a live stream: 200 + SSE headers, the
     * worker-local session record, the authenticated-session index entry, and
     * the cross-worker ownership claim.
     *
     * Order matters. The session record and its empty queue must exist before
     * any frame is flushed, or a concurrent deliver() on this worker would judge
     * the session unknown and route it cross-worker to a socket that is right
     * here.
     *
     * @return string the authenticated user id, or '' for a guest stream.
     */
    private function openSseStream(Request $request, Response $response, string $sessionId): string
    {
        $this->beginSseResponse($response, $sessionId);

        // Claimed before the auth mapping, so a previous connection's teardown
        // in between already sees it is superseded and leaves that mapping alone.
        if ($this->workerTables()->recordOwnership($sessionId, $response)) {
            $this->redisSessionQueue()->publishWake($sessionId); // the connection this one replaced stands down now, on whichever worker
        }
        $this->sessionRegistry()->wake($sessionId); // as does a predecessor parked on this worker's waker
        $authenticatedUserId = $this->resolveAuthenticatedUserId($request);
        $this->authSessionMap()->opened($sessionId, $authenticatedUserId, $response);
        // After: a guest open clears the previous mapping, liveness key included.
        $this->touchActiveSession($sessionId);

        $this->sessionRegistry()->ensureQueue($sessionId);

        return $authenticatedUserId;
    }

    /**
     * Flush everything that arrived for this session before it had a socket on
     * this worker: first the worker-local buffer, then the cross-worker pending
     * table. That order is arrival order, which is why both stores exist rather
     * than one.
     */
    private function flushBacklog(string $sessionId, Response $response, SseHeldOpenState $state): void
    {
        if (!$this->mayTake($sessionId, $response, $state)) {
            return;
        }

        $waiting = $this->sessionRegistry()->takeBuffered($sessionId);
        foreach ($this->workerTables()->takeWaitingFor($sessionId) as $payload) {
            $waiting[] = SseFrameFactory::decodeQueued($payload);
        }
        $left = [];
        foreach (array_filter($waiting) as $data) {
            if (!$this->pass($sessionId, $response, $data, $state)) {
                $left[] = $data;
                $state->close(); // and those behind it, or the page would get them first
            }
        }
        $this->leaveForNext($sessionId, $left);
    }

    /**
     * What a stream did not get out, in its order, for the one the page opens next: where that one looks first.
     *
     * @param list<array<string, mixed>> $frames
     */
    private function leaveForNext(string $sessionId, array $frames): void
    {
        if ($this->redisSessionQueue()->push($sessionId, $frames)) { // an empty list never reaches Redis
            return;
        }
        foreach ($frames as $frame) {
            $this->handOver($sessionId, $frame, tablesOnly: true);
        }
    }

    /**
     * What a store held for the page goes its way: a control is acted on, the frame the stream ends
     * with is kept for last, any other is written.
     *
     * Track R · R4 — a control marker is caught here before it can be written as a data frame,
     * whichever store it came through (§C.4). Off the session-addressed Redis queue (the canonical
     * X→W seam) or its table fallback the OWNING worker W drains it, so its worker-local tier-2
     * context resolves; a miss, drained on a worker without the record, is the safe no-op edge.
     *
     * @param array<string, mixed> $data
     * @return bool false when it is still to go, and the caller keeps it: the page did not take it, or
     *              is on a newer connection, or the stream is over, and a control asks something of one that goes on
     */
    private function pass(string $sessionId, Response $response, array $data, SseHeldOpenState $state): bool
    {
        if (!$this->mayTake($sessionId, $response, $state) || ($state->isClosed() && SseControlFrame::isControl($data))) {
            return false;
        }
        $ctrl = $this->handleControlFrame($sessionId, $response, $data);
        if ($ctrl === self::CTRL_HANDLED_CLOSE) {
            $state->close();

            return true;
        }
        if ($ctrl !== self::CTRL_HANDLED_CONTINUE) {
            if ($state->keptForLast($data)) {
                return true;
            }
            if (!$this->writeSse($response, $data)) {
                return false;
            }
        }
        $state->markWritten(time());

        return true;
    }

    /** Whether the stream has a use for one more frame. Once a newer connection holds the session, the rest is that one's. */
    private function mayTake(string $sessionId, Response $response, SseHeldOpenState $state): bool
    {
        if ($this->workerTables()->supersededAt($sessionId, $response) !== null) {
            $state->close();
        }

        return $state->goesOn();
    }

    /**
     * Drain-mode ending: flush what landed between admit and here, then end with the canonical
     * close frame, so the client's `close` listener fires instead of the stream going quiet.
     */
    private function completeDrain(string $sessionId, Response $response, SseHeldOpenState $state): void
    {
        $this->drainCrossWorkerTable($sessionId, $response, $state);
        $this->drainSameWorkerQueue($sessionId, $response, $state);
        $state->closeWith(['event' => 'close', 'type' => 'done', 'close' => true, 'live' => false, 'reason' => 'drain_complete']);
    }

    /**
     * Serve a deferred-SSR request, gated on its bind token.
     *
     * The token binds the stream to the page load that asked for it. A mismatch
     * closes with `reconnect: false`, because retrying cannot help — the request
     * id belongs to somebody else's page.
     *
     * @return array<string, mixed>|null the frame to end the stream with, null when the door opened
     */
    private function openDeferredDoor(
        Request $request,
        string $sessionId,
        string $deferredRequestId,
        mixed $lastEventId,
        string $resolvedMode,
    ): ?array {
        return $this->deferredDoor()->open(
            $sessionId,
            $deferredRequestId,
            $this->getSsrBindToken($request),
            $lastEventId,
            $this->canUsePersistentDeferredSse($request),
            $resolvedMode === self::TRANSPORT_MODE_LIVE,
            \Semitexa\Core\RequestFactory::fromSwoole($request), // deferred content renders as this browser's visitor
        );
    }

    private function deferredDoor(): SseDeferredDoor
    {
        return new SseDeferredDoor(
            fn (): DeferredBlockOrchestrator => $this->deferredBlockOrchestrator(),
            /** @param array<string, mixed> $data */
            function (string $session, array $data): void {
                $this->deliver($session, $data);
            },
            /** @param array<string, mixed> $data the door is transport-agnostic; here a Swoole response */
            function (mixed $response, array $data): void {
                assert($response instanceof Response);
                $this->writeSse($response, $data);
            },
            function (callable $task, string $session): void {
                $this->createSessionCoroutine($task, $session);
            },
        );
    }

    private function shouldServeAsSse(string $path): bool
    {
        return $this->runtime()->servesPath($path);
    }

    private function handleSse(Request $request, Response $response): void
    {
        $stream = SseStreamRequest::fromRequest($request);

        // An SSE connection is its own trace, not a continuation of the page that
        // minted the deferred id - that request has usually finished, and reading
        // a finished coroutine context yields nothing. The two are related through
        // the ids recorded below, not through shared span structure.
        //
        // Traced unconditionally in dev, with no marker: the browser builds this
        // URL, so a query parameter can never be on it, and a developer cannot
        // mark the connection after the fact.
        $tracer = $this->tracer();
        $tracer?->begin('sse', [
            'sse' => true,
            // Swoole\Http\Request, not the framework Request - it has no getPath().
            'path' => $this->requestPath($request),
            'session' => $stream->sessionId,
            'deferred_request_id' => $stream->deferredRequestId,
            'mode' => $stream->rawMode,
        ]);

        try {
            $this->handleSseTraced($request, $response, $stream);
        } finally {
            // finally, because this method leaves through several early returns
            // and the held-open loop can throw; a root span closed on only some
            // paths writes a trace that stops mid-sentence.
            $tracer?->end('sse');
        }
    }

    private function handleSseTraced(Request $request, Response $response, SseStreamRequest $stream): void
    {
        $resolvedMode = $this->admitStream($request, $response, $stream);
        if ($resolvedMode === null) {
            $this->tracer()?->mark('sse.not_admitted');
            return;
        }

        $sessionId = $stream->sessionId;

        // Exactly-once teardown for EVERY exit path. The connection the limiter
        // just accounted, and the session/queue/worker-table registration below,
        // must be released even when a later step throws — a throw from writeSse,
        // the deferred door or runHeldOpenLoop otherwise leaves the
        // {@see SseConnectionLimiter} slot held for the worker's whole life, and
        // after enough such throws the worker rejects ALL new SSE with 429
        // despite no live connections. Coroutine::defer
        // runs the cleanup when the request coroutine ends (return OR uncaught
        // throw); the explicit $close() calls below cover the SSE-impossible
        // non-coroutine path and release immediately on normal exits. The
        // $closed flag keeps it single-shot either way.
        $close = $this->registerExactlyOnceTeardown($sessionId, $response);

        $authenticatedUserId = $this->openSseStream($request, $response, $sessionId);

        // What its last connection missed comes first: it was written before anything queued since.
        $replay = ($transport = $this->transport()) instanceof ReplayingSseTransport ? $transport->resume($response, $sessionId, $stream->lastEventId) : [];

        // Flush local buffer for this session only
        $state = new SseHeldOpenState($authenticatedUserId, time());
        $this->flushBacklog($sessionId, $response, $state);
        $this->drainRedisQueueForSession($sessionId, $response, $state);
        if ($state->isClosed()) {
            \Semitexa\Core\Server\InFlightRequests::tearDownAfterDrain(); // a re-run on a draining worker ends here: spare the teardown
            $close($state);
            return;
        }

        // Send initial event so the client receives something immediately (fixes "Connecting..." stuck
        // and ensures response is flushed; some proxies don't send headers until first byte).
        $this->writeSse($response, [
            'event' => 'connected',
            'connected' => true,
            'mode' => $resolvedMode,
        ] + $replay);

        // Drain mode short-circuit. deferred_request_id wins when both are
        // set — its own streamDeferredBlocks() pipeline owns the done/close
        // semantics. Buffer, pending-table, and Redis queue were already
        // drained above; flush any same-worker queue items that landed
        // between admit and here, then emit the canonical close frame so
        // the client's `close` listener fires deterministically.
        if ($resolvedMode === self::TRANSPORT_MODE_DRAIN && !$stream->hasDeferredRequest()) {
            $this->completeDrain($sessionId, $response, $state);
            $close($state);
            return;
        }

        $enableDemoStream = filter_var((string) (\getenv('APP_DEBUG') ?: ''), FILTER_VALIDATE_BOOLEAN);
        if ($stream->hasDemoStream() && $enableDemoStream) {
            $this->startDemoStreamProducer($sessionId, $stream->demoStream);
        }

        // Trigger deferred block streaming if deferred_request_id is present
        $refusal = !$stream->hasDeferredRequest() ? null
            : $this->openDeferredDoor($request, $sessionId, $stream->deferredRequestId, ReplayingSseTransport::isReplayId($stream->lastEventId) ? null : $stream->lastEventId, $resolvedMode);
        if ($refusal !== null) {
            $state->closeWith($refusal);
            $close($state);
            return;
        }

        $this->runtime()->wakeSubscriber?->ensureRunning();
        $close($this->runHeldOpenLoop($sessionId, $request, $response, $authenticatedUserId));
    }

    /**
     * Run the four admission gates in order and hand back the resolved transport
     * mode, or null when the request was turned away.
     *
     * Order is deliberate and not interchangeable:
     *  1. authorization + origin — never spend work on a request that may not stream;
     *  2. transport mode — an unknown `mode=` earns a clean 400 BEFORE any
     *     connection-cap accounting, so a typo cannot consume a client's quota;
     *  3. a deferred request's bind token — a refused redeem holds no connection
     *     slot, supersedes nobody and is sent nothing of the session's;
     *  4. connection caps — per-IP and global, for authenticated and anonymous
     *     alike: what is bounded is worker file descriptors, whoever owns them.
     *
     * Each gate writes its own rejection onto the response before returning.
     */
    private function admitStream(Request $request, Response $response, SseStreamRequest $stream): ?string
    {
        // Auth gate — only persistent streams require a session:
        //  1. demo_stream runs an infinite per-minute producer → auth always.
        //  2. deferred_request_id requests are guest-safe: the orchestrator runs
        //     delivery then sends done/close (canUsePersistentDeferredSse() keeps
        //     the persistent live loop auth-gated), so we let guests through the
        //     gate and rely on the delivery-complete close.
        //  3. a bare kiss stream with no deferred_request_id is long-lived →
        //     auth required, unless SSE_PUBLIC_ANONYMOUS is opt-in.
        $authenticated = $this->hasAuthenticatedSession($request);
        $anonymousAllowed = filter_var((string) (\getenv('SSE_PUBLIC_ANONYMOUS') ?: ''), FILTER_VALIDATE_BOOLEAN);
        $safeBearerSessionId = $this->isSafeBearerSessionId($stream->rawSessionId);

        $rejection = $this->resolveSseRequestRejection(
            sameOrigin: $this->isSameOriginRequest($request),
            authError: $this->resolveSseAuthorizationError(
                authenticated: $authenticated,
                anonymousAllowed: $anonymousAllowed,
                demoStream: $stream->demoStream,
                deferredRequestId: $stream->deferredRequestId,
                safeBearerSessionId: $safeBearerSessionId,
                // An explicit mode=live request is persistent — it must not borrow
                // the deferred door's guest-permissive bypass (see method docblock).
                persistentRequested: $stream->isPersistentRequested(),
            ),
        );
        if ($rejection !== null) {
            // The status and the reason, not just the fact of a refusal: a trace
            // saying only "not admitted" leaves the reader with the same question
            // they opened it to answer, and 401 and 403 arrive here for entirely
            // different causes.
            $reason = $rejection['message'];
            if ($reason === '' && $rejection['status'] === 403) {
                // SseRequestGuard::resolveRejection blanks the message for a
                // cross-origin refusal on purpose - the client is not told why.
                // The trace is not the client, and a developer staring at a bare
                // 403 has no other way to learn which gate closed.
                $reason = 'cross-origin (message withheld from the client by design)';
            }

            $this->tracer()?->mark('sse.rejected', [
                'status' => $rejection['status'],
                'reason' => $reason,
            ]);

            if ($rejection['status'] === 401) {
                $this->rejectUnauthorized($response, $rejection['message']);

                return null;
            }

            $response->status($rejection['status']);
            $response->end();

            return null;
        }

        // Missing mode is legal: the resolver maps it to drain for anonymous
        // bearer channels and to legacy for everything else.
        $resolvedMode = $this->resolveTransportMode(
            rawMode: $stream->rawMode,
            authenticated: $authenticated,
            anonymousAllowed: $anonymousAllowed,
            safeBearerSessionId: $safeBearerSessionId,
            deferredRequestId: $stream->deferredRequestId,
        );
        if ($resolvedMode === null) {
            $this->rejectBadRequest($response, 'Unknown SSE transport mode.');

            return null;
        }

        if ($stream->hasDeferredRequest() && $this->deferredDoor()->turnsAway($response, $stream->deferredRequestId, $this->getSsrBindToken($request))) {
            return null;
        }

        // Per-IP + global connection caps. Apply to every connection (authenticated
        // or anonymous) to bound worker/FD consumption.
        $denial = $this->connectionLimiter()->tryAcquire(
            $this->resolveClientIp($request),
            $stream->sessionId,
            $response,
        );
        if ($denial !== null) {
            $this->rejectTooManyRequests($response, $denial);

            return null;
        }

        return $resolvedMode;
    }

    /**
     * The held-open servicing loop — the single drain loop that keeps an SSE fd
     * open and delivers subsequent frames (queue → cross-worker deliver-table →
     * Redis queue), catches the R4 `{__ctrl:rerun}` control on each path, applies
     * the connection-age cap, and emits the idle keepalive.
     *
     * Extracted from {@see handleSse()} so a non-kiss own-route stream
     * ({@see serveResourceStream()}, the Track R · R8c held-open grid) is serviced
     * by the EXACT same loop — including R4's re-run branch — rather than a parallel
     * copy. It does NOT close the session: the caller owns {@see closeSession()}, and may
     * run teardown hooks around it. It ends when the worker drains (HeldOpenLoopStandsDownOnDrainTest);
     * with a live {@see SseWakeSubscriber} it parks until woken or due (HeldOpenLoopIdleRedisTest).
     */
    private function runHeldOpenLoop(
        string $sessionId,
        Request $request,
        Response $response,
        string $authenticatedUserId,
    ): SseHeldOpenState {
        // The response is out (headers, first frame), the coroutine stays until
        // the connection closes: deferred work stops waiting for that.
        \Semitexa\Core\Server\AfterResponse::holdOpen();
        $state = new SseHeldOpenState($authenticatedUserId, time());
        $maxAgeSeconds = $this->maxConnectionAgeSeconds();
        $deferredRequestId = SseStreamRequest::fromRequest($request)->deferredRequestId; // read once, as is the token
        $bindToken = $this->getSsrBindToken($request);

        // A reconnect takes the session over: from then on its frames are the new connection's.
        while (!$state->isClosed() && !\Semitexa\Core\Lifecycle\WorkerDrainSignal::isDraining() && $this->sessionRegistry()->isOpenWith($sessionId, $response) && $this->workerTables()->supersededAt($sessionId, $response) === null) {
            // Hard connection-age cap — bounds hanging-connection attacks.
            if ($state->hasOutlivedCap(time(), $maxAgeSeconds)) {
                $state->closeWith(['event' => 'close', 'reason' => 'max_age', 'close' => true]);
                break;
            }

            $this->refreshAuthIfDue($sessionId, $request, $response, $state);
            $this->drainSameWorkerQueue($sessionId, $response, $state);

            $wakeHealthy = $this->runtime()->wakeSubscriber?->isHealthy() ?? false;
            if (!$state->isClosed() && (!$wakeHealthy || $state->takeTableRetry() || $this->sessionRegistry()->takeTableDirty($sessionId, $response))) { // healthy: only a session the subscriber's timer marked, a new one, or a row left unwritten
                $this->drainCrossWorkerTable($sessionId, $response, $state);
            }

            // The wake flag is taken BEFORE the pop: one landing during it stays set for the wait below.
            if (!$state->isClosed() && $state->isRedisPollDue($this->sessionRegistry()->takeRedisDirty($sessionId), $wakeHealthy)) {
                $this->drainRedisQueueForSession($sessionId, $response, $state);
            }

            if ($state->isClosed()) {
                break;
            }

            if (function_exists('connection_aborted') && connection_aborted()) {
                break;
            }

            if (!$this->sendHeartbeatIfDue($response, $state)) {
                break;
            }

            \Semitexa\Ssr\Application\Service\Isomorphic\DeferredRequestRegistry::keepAlive($state->claimKeepAlive(time()) ? $deferredRequestId : null, $bindToken); // due after 15 s, so an idle stream renews on its heartbeat pass; a null id is "not this pass"
            if (!$this->sessionRegistry()->waitForWork($sessionId, $wakeHealthy ? $state->nextWaitSeconds(time(), self::HEARTBEAT_INTERVAL_SECONDS, SseAuthSessionMap::TOUCH_INTERVAL_SECONDS, $maxAgeSeconds) : self::HELD_OPEN_TICK_SECONDS, $response)) {
                break; // cancelled (the exit drain): end here, never park again
            }
        }
        \Semitexa\Core\Server\InFlightRequests::tearDownAfterDrain(); // left for the drain: the teardown after this is spared, not cut

        return $state;
    }

    /**
     * Re-authorize the session periodically so a revoked subject stops receiving
     * frames without waiting for the connection to end on its own.
     */
    private function refreshAuthIfDue(string $sessionId, Request $request, Response $response, SseHeldOpenState $state): void
    {
        if (!$state->isAuthTouchDue(time(), SseAuthSessionMap::TOUCH_INTERVAL_SECONDS)) {
            return;
        }

        $state->markAuthTouched(
            $this->refreshAuthenticatedSessionMapping($request, $sessionId, $state->authenticatedUserId(), $response),
            time(),
        );
        $this->touchActiveSession($sessionId);
    }

    /**
     * Flush frames queued on this worker's own in-memory queue.
     */
    private function drainSameWorkerQueue(string $sessionId, Response $response, SseHeldOpenState $state): void
    {
        while ($this->mayTake($sessionId, $response, $state) && ($data = $this->sessionRegistry()->shiftQueued($sessionId)) !== null) {
            if (!$this->pass($sessionId, $response, $data, $state)) {
                $this->leaveForNext($sessionId, [$data]); // the rest of the queue closeSession() leaves behind it
                $state->close();

                return;
            }
        }
    }

    /**
     * Flush frames another worker parked in the shared Swoole table.
     *
     * This is the no-Redis fallback path. Its bookkeeping differs from the
     * same-worker drain in one way that matters: a row is deleted only once its
     * frame actually reached the client, so a failed write leaves the row for the
     * next tick instead of dropping the payload.
     */
    private function drainCrossWorkerTable(string $sessionId, Response $response, SseHeldOpenState $state): void
    {
        $tables = $this->workerTables();
        if (!$tables->canRouteCrossWorker()) {
            return;
        }

        foreach ($tables->readDeliveriesFor($tables->currentWorkerId(), $sessionId) as $row) {
            $data = SseFrameFactory::decodeQueued($row['payload']);
            if ($data === null) {
                continue;
            }
            if (!$state->recordTableWrite($this->pass($sessionId, $response, $data, $state), time())) {
                return; // the row stays, and those behind it: read again a tick from now, or by the newer connection
            }
            $tables->deleteDelivery($row['key']);
        }
    }

    /**
     * Keepalive: emit an inert comment after an idle gap so the connection
     * survives proxy idle timeouts and a dead socket is detected here rather
     * than only on the next data frame.
     *
     * @return bool false when the socket is gone and the loop must stop
     */
    private function sendHeartbeatIfDue(Response $response, SseHeldOpenState $state): bool
    {
        if (!$this->shouldSendHeartbeat(time(), $state->lastWriteAt(), self::HEARTBEAT_INTERVAL_SECONDS)) {
            return true;
        }

        if (!$this->writeSseComment($response)) {
            return false;
        }

        $state->markWritten(time());

        return true;
    }

    /**
     * Track R · R8c (C1/C2) — serve a Protected own-route resource stream as a
     * HELD-OPEN SSE stream serviced by the same drain loop kiss uses.
     *
     * This is the seam R8a/R8b left inert: the grid endpoint declares
     * `transport: Sse` (so its path is in {@see $sseServedPaths}) but R8b served it
     * as a ONE-SHOT frame. Here the OWN handler (it has already flowed the normal
     * Protected pipeline — hydration + the Subject gate — so authorization is DONE
     * upstream and this method does NO auth of its own) hands the live socket to
     * this method, which:
     *
     *   1. applies the per-IP / global connection caps (same bound as kiss);
     *   2. registers the session + worker-table row (so cross-worker
     *      {@see deliver()} of a `{__ctrl:rerun}` control reaches THIS fd);
     *   3. writes the INITIAL frame ({@see writeSse()} → the typed-`_type`
     *      chokepoint, so it is byte-identical to a re-run frame);
     *   4. launches the consumer-half: R5 {@see ConnectCoordinator::onConnect()}
     *      populates tier-1 (cross-worker row) + tier-2 (worker-local
     *      {@see ReRunContext}) and drives R3's subscribe-on-first;
     *   5. enters {@see runHeldOpenLoop()} — the SAME loop as kiss, where R4's
     *      {@see handleControlFrame()} catches a `{__ctrl:rerun}` and writes a
     *      fresh re-queried frame on THIS held-open fd (live update, not reconnect);
     *   6. on teardown (disconnect / age cap / socket death), R5
     *      {@see ConnectCoordinator::onDisconnect()} reaps every tier (no zombie),
     *      then {@see closeSession()} ends the fd.
     *
     * `$record` + `$context` are the consumer-half inputs the owning handler builds
     * (they share `streaming_id`, the linkage R4 follows from a cross-worker control
     * back to the worker-local re-run state). When either is null, or no coordinator
     * is wired, the stream still holds open and is serviced — it just has no live
     * re-run source (the safe degenerate used by the held-open transport test).
     *
     * @param array<array-key, mixed> $initialFrameData the first frame's payload
     *                                                   (already carries its `_type`).
     * @param string $serverStreamId Stream Lifecycle · Axis 1(b) Phase 2 — the
     *        server-authoritative id to ANNOUNCE as the first `ui.stream.id` SSE
     *        event (for forward adoption by a Phase-3 client). This is a SEPARATE
     *        coordinate from `$sessionId`, the ADDRESSING key the stream is keyed
     *        on. The transition rule (back-compat):
     *          - if the caller resolved `$sessionId` from a shape-valid CLIENT id,
     *            THAT remains the addressing key this phase, and `$serverStreamId`
     *            is the distinct server-minted id emitted for adoption (today's
     *            client ignores it, so it is inert until Phase 3);
     *          - if the client sent no id, the caller passes the server-minted id
     *            as BOTH `$sessionId` and `$serverStreamId`, so announced == key.
     *        Either way the announced id never becomes a SECOND live addressing
     *        coordinate this phase: in the only case a client actually adopts it
     *        (no client id sent), it already EQUALS the key. When empty (a caller
     *        that did not opt in), the addressing key is announced as a sane
     *        default. No client/data-frame change — the id rides its own event.
     */
    /** @param array<string, mixed>|\Closure(): array<string, mixed> $initialFrameData resolved after the caps */
    public function serveResourceStream(
        Request $request,
        Response $response,
        string $sessionId,
        array|\Closure $initialFrameData,
        ?SubscriptionRecord $record = null,
        ?ReRunContext $context = null,
        string $serverStreamId = '',
    ): void {
        $sessionId = trim($sessionId);
        if ($sessionId === '') {
            $sessionId = $this->mintStreamId();
        }

        // Per-IP + global connection caps (same bound as the kiss admit path) —
        // a held-open resource stream consumes a worker coroutine + fd just like
        // kiss, so it is accounted the same way, through the same limiter.
        $denial = $this->connectionLimiter()->tryAcquire(
            $this->resolveClientIp($request),
            $sessionId,
            $response,
        );
        if ($denial !== null) {
            $this->rejectTooManyRequests($response, $denial);
            return;
        }

        // Exactly-once teardown for EVERY exit path, registered BEFORE the work
        // below. The try/finally further down only covers the held-open loop, so
        // a throw from the headers, the stream-id frame, the initial frame or the
        // subscription attach would unwind past it and leave the limiter slot held
        // for the worker's whole life — the same leak handleSse() guards against
        // and SseConnectionCounterLeakTest pins.
        $close = $this->registerExactlyOnceTeardown($sessionId, $response);

        $this->beginSseResponse($response, $sessionId);
        $this->sessionRegistry()->ensureQueue($sessionId);
        if ($this->workerTables()->recordOwnership($sessionId, $response)) {
            $this->redisSessionQueue()->publishWake($sessionId); // the connection this one replaced stands down now, on whichever worker
        }
        $this->sessionRegistry()->wake($sessionId); // as does a predecessor parked on this worker's waker
        $this->touchActiveSession($sessionId);

        // Stream Lifecycle · Axis 1(b) Phase 2 — the server-authoritative stream
        // id as a DEDICATED first SSE event, written one line BEFORE the initial
        // data frame. It travels its own one-shot `ui.stream.id` channel (NOT a
        // field on the data frame) precisely so the data frame below stays
        // byte-identical to every re-run frame — the synchrony-pin invariant. A
        // Phase-3 client adopts it; today's client ignores the unknown event
        // (back-compat). Announce the server-minted id when supplied, else fall
        // back to the addressing key so every resource stream still announces one.
        $announcedStreamId = trim($serverStreamId) !== '' ? trim($serverStreamId) : $sessionId;
        $this->writeSse($response, [
            '_type' => \Semitexa\Ssr\Application\Service\UiEvent\UiSseEventType::UiStreamId->value,
            'stream_id' => $announcedStreamId,
        ]);

        // The initial rows frame, immediately — through the typed chokepoint so it
        // matches the re-run frame shape byte-for-byte. Stamp the subscription's
        // streaming_id so a multiplexed connection can demux the frame client-side;
        // the SAME stamp lands on every re-run frame (see dispatchReRun), so the
        // synchrony-pin byte-identity between initial and re-run frames holds.
        $streamingId = $record->streamingId ?? $sessionId;

        // Past the caps on purpose: a first frame can cost as much as the
        // request itself (the graphql one IS a document execution).
        $frame = $initialFrameData instanceof \Closure ? ($initialFrameData)() : $initialFrameData;
        $this->writeSse($response, SseFrameFactory::stampSubscriptionId($frame, $streamingId));

        // Consumer-half launch (R5 · first production caller). Populates both tiers
        // and drives R3 subscribe-on-first; the tier-2 ReRunContext is keyed by
        // streaming_id, the key R4 resolves a cross-worker control back to.
        $coordinator = $this->runtime()->connectCoordinator;
        if ($coordinator !== null && $record !== null && $context !== null) {
            try {
                $coordinator->onConnect($record, $context);
            } catch (\Throwable $e) {
                \Semitexa\Core\Log\StaticLoggerBridge::error('ssr', 'track_r_onconnect_failed', [
                    'streaming_id' => $streamingId,
                    'session_id' => $sessionId,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $state = null;
        try {
            $this->runtime()->wakeSubscriber?->ensureRunning();
            $state = $this->runHeldOpenLoop($sessionId, $request, $response, '');
        } finally {
            if ($coordinator !== null && $record !== null && $context !== null) {
                try {
                    $coordinator->onDisconnect($streamingId);
                } catch (\Throwable $e) {
                    \Semitexa\Core\Log\StaticLoggerBridge::error('ssr', 'track_r_ondisconnect_failed', [
                        'streaming_id' => $streamingId,
                        'session_id' => $sessionId,
                        'exception' => $e::class,
                        'message' => $e->getMessage(),
                    ]);
                }
            }
            $close($state);
        }
    }

    private function deferredBlockOrchestrator(): DeferredBlockOrchestrator
    {
        if ($this->runtime()->deferredBlockOrchestrator === null) {
            throw new \RuntimeException('DeferredBlockOrchestrator is not wired for SseServer.');
        }

        return $this->runtime()->deferredBlockOrchestrator;
    }

    private function drainRedisQueueForSession(string $sessionId, Response $response, SseHeldOpenState $state): void
    {
        $queue = $this->redisSessionQueue();
        if (!$queue->isAvailable()) {
            return;
        }

        while ($this->mayTake($sessionId, $response, $state)) {
            $popped = $queue->pop($sessionId);
            if (!$popped['ok']) {
                $this->sessionRegistry()->retryRedisSoon($sessionId); // the wake was spent on a pop that failed: ask again in a tick

                return;
            }
            $raw = $popped['raw'];
            if (!is_string($raw)) {
                return;
            }

            $data = SseFrameFactory::decodeQueued($raw);
            if ($data !== null && !$this->pass($sessionId, $response, $data, $state)) {
                if (!$queue->pushRaw($sessionId, $raw)) { // back to the head, for the stream that comes next
                    $this->handOver($sessionId, $data, tablesOnly: true); // which reads what is parked before what Redis holds
                }
                $state->close();

                return;
            }
        }
    }

    /** @param array<string, mixed> $data */
    private function writeSse(Response $response, array $data): bool
    {
        return $this->transport()->writeFrame($response, $this->buildFrame($data));
    }

    /**
     * Write an inert SSE keepalive comment. Per the SSE spec a line that
     * begins with ":" is a comment — EventSource ignores it entirely, so
     * no client-side handling is required. Returns false when the socket
     * is gone; the caller treats that as a closed connection.
     */
    private function writeSseComment(Response $response): bool
    {
        return $this->transport()->writeComment($response);
    }

    /**
     * The SSE write port. Binds the Swoole adapter lazily as a soft runtime
     * dependency (mirroring the other Swoole runtime adapters); the transport
     * is stateless, so a single shared instance is sufficient per worker.
     */
    private function transport(): SseTransportInterface
    {
        return $this->runtime()->transport ??= new ReplayingSseTransport(new SwooleSseTransport(), new SseReplayRing($this->redisPool()));
    }

    /**
     * Pure heartbeat decision: should the loop emit a keepalive comment,
     * given the current time, the last outbound-write time, and the
     * configured interval? Extracted so the cadence is unit-testable
     * without a Swoole Response / coroutine runtime. A non-positive
     * interval disables the heartbeat.
     */
    private function shouldSendHeartbeat(int $now, int $lastWriteAt, int $intervalSeconds): bool
    {
        return $this->transportModePolicy()->shouldSendHeartbeat($now, $lastWriteAt, $intervalSeconds);
    }

    /**
     * Pure helper: JSON-encode a session queue into the wire payloads the
     * Redis durability path pushes — preserving order and silently
     * dropping any entry that is not an array or cannot be encoded.
     * Extracted so the close/requeue encoding is unit-testable without a
     * Redis pool or Swoole runtime.
     *
     * @param list<mixed> $queue
     * @return list<string>
     */
    /**
     * Build the SSE wire frame for one payload as a portable {@see SseFrame}.
     *
     * This is the single chokepoint where the canonical `_type` field is
     * resolved (and allow-list-validated) into an SSE `event:` line. The
     * SSR/UI-domain enforcement stays here, on this consumer's own boundary,
     * BEFORE the frame is handed to the transport; the resulting `SseFrame`
     * carries an already-resolved event name and `core` renders it
     * mechanically (no allow-list, only CR/LF hygiene) in {@see SseFrame::toWire()}.
     * Behaviour of the resolution step:
     *
     *   - {@see SsePassthroughEvent::KEY} present (opt-in passthrough mode) →
     *     emit `event: <value>` for a value in the closed graphql-sse
     *     vocabulary and STRIP the key so the body renders bare; an
     *     out-of-vocabulary value is dropped (no `event:` line, key stripped).
     *     This is the ONLY path that produces an `event:` line without an
     *     in-body discriminator. No existing frame sets this key, so all
     *     pre-existing behaviour below is byte-identical (the key is absent and
     *     this branch is skipped).
     *   - `_type` absent → byte-identical to the pre-Phase-2 wire shape:
     *     the existing `event` field (if any, e.g. demo producer's
     *     `event: notification`) is honoured, and no other change is
     *     made.
     *   - `_type` present and on the {@see UiSseEventType} allow-list →
     *     emit `event: <_type>` (the canonical typed mapping overrides
     *     any client-supplied `event`; arbitrary strings MUST NOT escape
     *     the allow-list). The `_type` key remains in the JSON body so
     *     the wire envelope is self-describing.
     *   - `_type` present but unknown → log a warning, strip `_type`
     *     from the body, and fall back to default-message emission. We
     *     do not lose the payload; we only refuse to surface an
     *     unauthorised event name (matches the existing CR/LF-strip
     *     defensive normalise pattern).
     *
     * CR/LF injection on the `event:` line is prevented twice — first by
     * the allow-list (typed `_type` only emits values from a closed
     * enum), then by the `str_replace` on the rendered `event` line.
     * Defence in depth.
     *
     * @param array<string, mixed> $data
     */
    private function buildFrame(array $data): SseFrame
    {
        return $this->frameFactory()->build($data);
    }

    private function startDemoStreamProducer(string $sessionId, string $demoStream): void
    {
        $this->demoStreamProducer()->start($sessionId, $demoStream);
    }

    private function demoStreamProducer(): SseDemoStreamProducer
    {
        return new SseDemoStreamProducer(
            $this->sessionRegistry(),
            function (string $session, array $data): void {
                $this->deliver($session, $data);
            },
            function (callable $task, string $session): void {
                $this->createSessionCoroutine($task, $session);
            },
        );
    }

    /**
     * Deliver payload to session.
     * Paths: same-worker queue -> Redis queue (cross-worker/server) -> Swoole Tables fallback -> pendingTable -> buffer.
     *
     * @param array<string, mixed> $data
     */
    public function deliver(string $sessionId, array $data): void
    {
        $this->handOver($sessionId, $data);
    }

    /**
     * @param array<string, mixed> $data
     * @param bool $tablesOnly leave it in the shared tables, read before what Redis holds
     * @return bool false when it is known to go nowhere: a full table refused it
     */
    private function handOver(string $sessionId, array $data, bool $tablesOnly = false): bool
    {
        $sessionId = trim($sessionId);
        if ($sessionId === '') {
            return false;
        }

        // Same worker has the SSE connection, and it is the session's current one
        // (a dead connection left here after a reconnect elsewhere is not).
        if (!$tablesOnly && $this->sessionRegistry()->isOpen($sessionId) && $this->workerTables()->ownedHere($sessionId)) {
            $this->sessionRegistry()->enqueue($sessionId, $data);
            return true;
        }

        // Cross-worker / cross-server: use the Redis queue when available. Any
        // failure falls through to the Swoole-table path below rather than
        // dropping the frame.
        if (!$tablesOnly && $this->redisSessionQueue()->tryPush($sessionId, $data)) {
            return true;
        }

        // Without Redis: the Swoole tables, of a single server only. The frame goes to the worker that
        // holds the session, this one too: a held stream looks nowhere else, and may have replaced the
        // one that leaves the frame. With no such worker it waits for the page's next connection.
        $tables = $this->workerTables();
        if ($tables->canRouteCrossWorker()) {
            $targetWorkerId = $tables->ownerWorkerId($sessionId);
            // A frame a full table refuses is dropped and said, not parked where only a
            // reconnect reads it, after the frames that followed it.
            if ($targetWorkerId !== null) {
                return $tables->queueForWorker($sessionId, $targetWorkerId, $data);
            }
        }

        // A frame the full pending table refuses is dropped (said): buffered, it would replay before older pending ones.
        $held = $tables->queuePending($sessionId, $data);
        if (!$held && !$tables->pendingWasFull()) {
            $this->sessionRegistry()->buffer($sessionId, $data);

            return true;
        }

        return $held;
    }

    public function broadcast(string $sessionId, string $handlerKey, object $resource): void
    {
        $html = $this->renderResource($resource);
        $data = [
            'handler' => $handlerKey,
            'resource' => (array) $resource,
            'html' => $html,
        ];
        $this->deliver($sessionId, $data);
    }

    public function renderResource(object $resource): string
    {
        if (!method_exists($resource, 'getRenderHandle')) {
            return '';
        }

        $handle = $resource->getRenderHandle();
        if (!is_string($handle) || $handle === '' || $handle === '0') {
            return '';
        }

        $context = method_exists($resource, 'getRenderContext') ? $resource->getRenderContext() : [];
        $context = array_merge(is_array($context) ? $context : [], (array) $resource);

        try {
            return \Semitexa\Ssr\Application\Service\Template\ModuleTemplateRegistry::getTwig()->render(
                $handle . '.html.twig',
                $context
            );
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Reads mutable session state from in-process tables and Redis. The return value
     * can flip between calls within the same request (sessions can end mid-coroutine),
     * so PHPStan must not narrow subsequent calls based on a prior true result.
     *
     * @phpstan-impure
     */
    public function isSessionActive(string $sessionId): bool
    {
        $sessionId = trim($sessionId);
        if ($sessionId === '') {
            return false;
        }

        if ($this->sessionRegistry()->isOpen($sessionId)) {
            return true;
        }

        if ($this->workerTables()->isOwnedSomewhere($sessionId)) {
            return true;
        }

        $pool = $this->redisPool()->get();
        if ($pool !== null) {
            try {
                $isActive = $pool->withConnection(function ($redis) use ($sessionId): bool {
                    /** @var Client $redis */
                    return (string) ($redis->get(SseAuthSessionMap::activeSessionKey($sessionId)) ?? '') === '1';
                });
                if ($isActive) {
                    return true;
                }
            } catch (\Throwable) {
                return false;
            }
        }

        return false;
    }

    public function createSessionCoroutine(callable $callback, string $sessionId): int|false
    {
        // Recorded as a point, not a span: the spawn returns immediately and the
        // work happens in the new coroutine, which records its own spans and finds
        // this trace by walking its parent chain.
        $this->tracer()?->mark('sse.spawn', ['session' => $sessionId]);

        return $this->sessionCoroutines()->create($callback, $sessionId);
    }

    public function setServer(\Swoole\Http\Server $server): void
    {
        $this->workerTables()->setServer($server);
    }

    /**
     * Track R · R8a — register the paths served by the SSE intercept.
     *
     * Called once per worker by {@see WireSseServedPathsListener} with every
     * discovered `transport: Sse` route path. Stored as a `path => true` map so
     * {@see shouldServeAsSse()} is an O(1) lookup. Replaces (verbatim values are
     * supplied, not derived here): the listener owns the transport filter, this
     * setter owns nothing but the index shape.
     *
     * @param list<string> $paths
     */
    public function setSseServedPaths(array $paths): void
    {
        $this->runtime()->setServedPaths($paths);
    }

    public function setTables(
        \Swoole\Table $sessionWorkerTable,
        \Swoole\Table $deliverTable,
        ?\Swoole\Table $pendingDeliverTable = null,
        ?\Swoole\Lock $ownershipLock = null,
    ): void {
        $this->workerTables()->setTables($sessionWorkerTable, $deliverTable, $pendingDeliverTable, $ownershipLock);
    }

    public function setDeferredBlockOrchestrator(?DeferredBlockOrchestrator $orchestrator): void
    {
        $this->runtime()->deferredBlockOrchestrator = $orchestrator;
    }

    /**
     * Wire the optional development tracer. Null in production, where nothing
     * registers one, and every call site below is null-safe.
     */
    public function setRequestTracer(?RequestTracerInterface $tracer): void
    {
        $this->runtime()->requestTracer = $tracer;
    }

    /**
     * The tracer, or null. SSE work runs in spawned coroutines, so this is read
     * per call site rather than captured once - a captured null would stay null
     * for the worker's life if wiring happened to land later.
     */
    /**
     * Path of a raw Swoole request. `$request->server` is untyped, so it is
     * narrowed here rather than indexed blind.
     */
    private function requestPath(Request $request): string
    {
        $server = is_array($request->server) ? $request->server : [];
        $uri = $server['request_uri'] ?? '/';

        return is_string($uri) ? $uri : '/';
    }

    private function tracer(): ?RequestTracerInterface
    {
        return $this->runtime()->requestTracer;
    }

    /**
     * Record a point on the SSE trace from anywhere in the streaming machinery.
     *
     * Public because the work happens in collaborators - the deferred block
     * orchestrator above all - and threading a tracer through them would mean
     * changing signatures that have nothing else to do with diagnostics.
     *
     * @param array<string, mixed> $context
     */
    public function traceMark(string $name, array $context = []): void
    {
        $this->tracer()?->mark($name, $context);
    }

    /**
     * Track R · R4 — wire the core re-run unit (R2) the loop branch calls when it
     * catches a `{__ctrl:rerun}` control. Live binding is the dispatcher-wiring
     * brick / R8; until then it stays null and a control is a safe no-op.
     */
    public function setReRunner(?ReRunnerInterface $reRunner): void
    {
        $this->runtime()->reRunner = $reRunner;
    }

    /**
     * SSE transport unification · Phase 1 — wire the subscription factory the
     * subscribe-control branch uses to attach a feed to a live KISS connection.
     * Set by {@see \Semitexa\Ssr\Application\Service\Server\Lifecycle\WireTrackRConsumerListener};
     * unwired, a subscribe control is a safe no-op.
     */
    public function setSubscriptionFactory(?SubscriptionFactoryInterface $factory): void
    {
        $this->runtime()->subscriptionFactory = $factory;
    }

    /**
     * The tenant discriminator for THIS coroutine, captured at connect admit and
     * later handed to {@see SubscriptionFactoryInterface::build()} so a multiplex
     * record is scoped to the connection's tenant, not the draining coroutine's.
     * Mirrors {@see \Semitexa\Ssr\Application\Service\Async\PipelineSubscriptionFactory}
     * and the standalone handler — defensive, '' / 'default' when no tenancy.
     */
    private function currentTenantId(): string
    {
        $tenant = $this->resolveTenantContext();
        if (is_object($tenant) && method_exists($tenant, 'getTenantId')) {
            $id = trim(Row::asString($tenant->getTenantId()));
            if ($id !== '') {
                return $id;
            }
        }

        return 'default';
    }

    /** The opaque serialized tenant context paired with {@see currentTenantId()}. */
    private function currentTenantBlob(): string
    {
        $tenant = $this->resolveTenantContext();
        $blob = null;
        if (is_object($tenant) && method_exists($tenant, 'forSerialization')) {
            $blob = $tenant->forSerialization();
        }

        try {
            return json_encode(is_array($blob) ? $blob : [], JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return '[]';
        }
    }

    private function resolveTenantContext(): ?object
    {
        $ctx = '\Semitexa\Tenancy\Context\TenantContext';
        if (class_exists($ctx)) {
            $tenant = $ctx::get();

            return is_object($tenant) ? $tenant : null;
        }

        return null;
    }

    /**
     * SSE transport unification · Phase 1 — register one subscription's two tiers
     * on an ALREADY-OPEN connection (the multiplex attach). The loop-free
     * counterpart of {@see serveResourceStream()}'s consumer-half launch: it only
     * runs the R5 {@see ConnectCoordinator::onConnect()} (tier-1 row + tier-2
     * context + subscribe-on-first). The initial frame is written by the caller
     * (the subscribe-control branch) onto the same fd. Distinct `streamingId`s on
     * one `sessionId` coexist natively — the {@see SubscriptionTable} is keyed by
     * `streamingId`.
     */
    public function attachSubscription(SubscriptionRecord $record, ReRunContext $context): void
    {
        $this->controlRouter()->attach($record, $context);
    }

    /**
     * SSE transport unification · Phase 1 — reap ONE subscription (the unsubscribe
     * branch / DOM teardown), leaving any siblings on the same connection intact.
     * Wraps R5 {@see ConnectCoordinator::onDisconnect()} (reap tier-1 + tier-2 +
     * unsubscribe-on-last for the scope channel).
     */
    public function detachSubscription(string $streamingId): void
    {
        $this->controlRouter()->detach($streamingId);
    }

    /**
     * Track R · R4 — wire the cross-worker re-run coalescer (R3) whose pending
     * mark the loop branch CLEARS after handling a control, re-arming the next
     * mutation's signal (the bounded-coalescing window). The shared table is
     * created pre-fork by R5's {@see CreateTrackRTablesListener}.
     */
    public function setRerunCoalescer(?RerunCoalescer $coalescer): void
    {
        $this->runtime()->rerunCoalescer = $coalescer;
    }

    /**
     * Track R · Intended Grid Model · Phase 2 (C2) — wire the cross-worker
     * view-change coalescer the command intake ({@see submitViewChange()}) and the
     * loop branch ({@see handleControlFrame()}) share. The shared table is created
     * pre-fork by R5's {@see \Semitexa\Ssr\Application\Service\Server\Lifecycle\CreateTrackRTablesListener}.
     */
    public function setViewChangeCoalescer(?ViewChangeCoalescer $coalescer): void
    {
        $this->runtime()->viewChangeCoalescer = $coalescer;
    }

    /**
     * Track R · Intended Grid Model · Phase 2 (C2) — the inbound view-change
     * command intake (the browser PRODUCER side).
     *
     * A view-change command (page / limit / sort / filter change) arrives as a
     * SEPARATE request and enqueues a `{__ctrl:viewchange}` control onto the held
     * stream's session-addressed queue — the SAME X→W queue a mutation `{__ctrl:rerun}`
     * rides ({@see deliver()}), reaching the owning worker which re-runs and pushes a
     * fresh frame on the OPEN fd. This NEVER returns rows; the caller (the app's
     * command endpoint) returns only an ack.
     *
     * Coalescing (R3 discipline, latest-view-wins): the coalescer stores the latest
     * params and admits only the 0→1 enqueue, so a rapid burst collapses to one
     * re-run that re-queries the FINAL view. Without a wired coalescer (e.g. before
     * boot wiring) the params ride inline in the control as a best-effort,
     * uncoalesced fallback.
     *
     * @param array<string, mixed> $params the new view params (filter-only is
     *        enforced downstream by the re-run's marker-gated override — see
     *        {@see \Semitexa\Core\Pipeline\ReRun\LiveFilterParamOverride})
     * @return bool whether the command was accepted onto the queue (false only when
     *        the session id is missing/malformed — never a delivery guarantee)
     */
    public function submitViewChange(string $sessionId, array $params, ?string $streamingId = null): bool
    {
        $sessionId = trim($sessionId);
        if ($sessionId === '' || preg_match(self::SAFE_BEARER_SESSION_ID_PATTERN, $sessionId) !== 1) {
            return false;
        }

        // The tier-2 re-run state is keyed by streaming_id. For a standalone
        // held-open own-route stream streaming_id == session_id (one stream per
        // connection), so a caller that only knows the session id addresses it
        // directly (back-compat default). A MULTIPLEXED connection (SSE transport
        // unification) hosts many subscriptions on one session and MUST name the
        // target streaming_id explicitly so the view-change re-runs the right one.
        $streamingId = trim((string) ($streamingId ?? $sessionId));
        if ($streamingId === '') {
            $streamingId = $sessionId;
        }

        if ($this->runtime()->viewChangeCoalescer === null) {
            // Fallback: no coalescer wired — carry params inline, uncoalesced.
            $this->deliver($sessionId, SseControlFrame::viewChange($streamingId, $params));

            return true;
        }

        // Store the latest view + gate the enqueue. Only the 0→1 command enqueues a
        // control; the owner reads the LATEST params from the coalescer when it
        // drains, so a coalesced burst re-queries the final view; the control's own
        // params are read only when the row has none (a consume() raced an unlocked
        // submit(), or a control asked for again came first) and are newer than the
        // view shown. They stay out when they do not encode, or the frame would not
        // be delivered and the pending mark never clear. Coalescing is per
        // streaming_id, so distinct subscriptions on one session never collide.
        $params = [SseControlFrame::VIEW_AT => (int) (microtime(true) * 1_000_000)] + $params;
        if ($this->controlRouter()->submitView($sessionId, $streamingId, $params)) {
            $inline = json_encode($params) === false ? null : $params;
            if (!$this->handOver($sessionId, SseControlFrame::viewChange($streamingId, $inline))) {
                $this->runtime()->viewChangeCoalescer->askAgain($streamingId);
            }
        }

        return true;
    }

    /**
     * SSE transport unification · Phase 1 — submit a SUBSCRIBE command: attach a
     * feed subscription to the caller's live KISS connection. Mirrors
     * {@see submitViewChange()} — the auth-bearing request snapshot rides the
     * control TRANSIENTLY to the fd-owning worker (consumed once, never stored in
     * the cross-worker index, so the tier-separation security boundary holds), and
     * that worker builds the subscription locally (so tier-2 lands where the
     * re-run runs). Returns false only when an id is missing/malformed.
     *
     * @param array<string, mixed> $requestSnapshot the auth-bearing request snapshot
     */
    public function submitSubscribe(
        string $sessionId,
        string $streamingId,
        string $routePath,
        string $routeMethod,
        array $requestSnapshot,
        string $routeName = '',
        ?string $requesterTenantId = null,
        bool $acceptsPatches = false,
    ): bool {
        $sessionId = trim($sessionId);
        $streamingId = trim($streamingId);
        if (
            $sessionId === '' || preg_match(self::SAFE_BEARER_SESSION_ID_PATTERN, $sessionId) !== 1
            || $streamingId === '' || preg_match(self::SAFE_BEARER_SESSION_ID_PATTERN, $streamingId) !== 1
            || $routeName === ''
        ) {
            return false;
        }

        // A HUG subscribe stamps its request's tenant; the owning worker refuses a mismatch.
        $requesterTenantId ??= $this->currentTenantId();
        $this->deliver($sessionId, SseControlFrame::subscribe($streamingId, $routePath, $routeMethod, $requestSnapshot, $routeName, $requesterTenantId, $acceptsPatches));

        return true;
    }

    /**
     * SSE transport unification · Phase 1 — submit an UNSUBSCRIBE command: detach
     * one subscription from the caller's KISS connection (siblings survive).
     */
    public function submitUnsubscribe(string $sessionId, string $streamingId): bool
    {
        $sessionId = trim($sessionId);
        $streamingId = trim($streamingId);
        if (
            $sessionId === '' || preg_match(self::SAFE_BEARER_SESSION_ID_PATTERN, $sessionId) !== 1
            || $streamingId === '' || preg_match(self::SAFE_BEARER_SESSION_ID_PATTERN, $streamingId) !== 1
        ) {
            return false;
        }

        $this->deliver($sessionId, SseControlFrame::unsubscribe($streamingId));

        return true;
    }

    /**
     * Track R · R8c (C2) — wire the per-worker connect coordinator (R5) the
     * held-open resource stream drives. Set live by
     * {@see \Semitexa\Ssr\Application\Service\Server\Lifecycle\WireTrackRConsumerListener}.
     */
    public function setConnectCoordinator(?ConnectCoordinator $coordinator): void
    {
        $this->runtime()->connectCoordinator = $coordinator;
    }

    /**
     * Track R · Gap C-3 — announce worker teardown to R3's blocking subscribe loop
     * so the drop it is about to see is recognised as an OPERATOR ACTION rather
     * than inferred as a Redis failure (issue #100). Driven by
     * {@see \Semitexa\Ssr\Application\Service\Server\Lifecycle\StopTrackRConsumerListener}
     * on {@see \Semitexa\Core\Server\Lifecycle\ServerLifecyclePhase::WorkerExit}.
     *
     * Keeps {@see SseRuntime} encapsulated: the listener never reaches into the
     * runtime slot itself. No-op when no coordinator is wired (no Redis).
     */
    public function shutdownInvalidationSubscriber(): void
    {
        $this->runtime()->connectCoordinator?->shutdown();
        $this->runtime()->wakeSubscriber?->stop();
    }

    /** Wired per worker by WireSseWakeSubscriberListener; it connects with the first held stream. Unwired, streams keep the tick. */
    public function wireWakeSubscriber(RedisSubscribeConnectionFactory $connectionFactory): void
    {
        $this->runtime()->wakeSubscriber ??= new SseWakeSubscriber($this->sessionRegistry(), $connectionFactory, null, $this->workerTables(), new SsePendingSweep($this->sessionRegistry(), $this->redisSessionQueue(), $this->workerTables()));
    }

    /**
     * Track R · R8c — is the current coroutine inside a re-run tick?
     *
     * True only while {@see handleControlFrame()} is re-running the chain on THIS
     * coroutine. An own-route held-open handler consults this to take its JSON-body
     * branch on a re-run (the loop frames the body) instead of grabbing the live
     * socket and entering a second held-open stream.
     */
    public function isReRunInProgress(): bool
    {
        return $this->reRunScope()->isInProgress();
    }

    /**
     * Kept although nothing inside this class calls them any more: they are the
     * seam the graphql streamer's test and the document-feed handler's test use
     * to open the FACADE's re-run scope. A test that built its own SseReRunScope
     * would be invisible to code that asks the facade, so this stays.
     *
     * PHPStan reports both as unused and cannot do otherwise: the callers reach
     * them with `new ReflectionMethod(SseServer::class, ...)`, and one of them
     * lives in semitexa-graphql, which `composer phpstan` does not analyse at
     * all. The ignore is pinned to `method.unused` alone so it cannot mask
     * anything else about these two, and it is here rather than in the baseline
     * because this is a standing fact about the seam, not debt to be burnt down.
     *
     * Do NOT delete them on the analyser's word. Measured 2026-09-13: of eleven
     * members it called unused in this class, nine were and these two were not.
     *
     * @phpstan-ignore method.unused
     */
    private function beginReRunScope(): void
    {
        $this->reRunScope()->begin();
    }

    /** @phpstan-ignore method.unused */
    private function endReRunScope(): void
    {
        $this->reRunScope()->end();
    }

    /**
     * Track R · R4 — the loop branch that catches a `{__ctrl:rerun}` control
     * before it can be written to the client and turns it into a full-chain
     * re-run, closing the push→re-run cycle.
     *
     * A control marker is a SIGNAL, never a data frame (§C.4): it carries
     * `{__ctrl:'rerun', streaming_id, scope_key}` and no row data. On such a
     * marker this:
     *   1. resolves the worker-local {@see ReRunContext} by `streaming_id`
     *      (R1 tier-2, {@see SubscriptionDtoRegistry});
     *   2. clears the coalescer mark BEFORE the re-run reads (a write while it
     *      runs arms another), then re-runs the chain auth-first (R2);
     *   3. on a fresh frame → writes it to this stream; on TERMINATE → returns
     *      HANDLED_CLOSE after emitting a close frame and NO data frame (the
     *      lost-access path, §B.3); on a worker drain → HANDLED_CLOSE too.
     *
     * CROSS-WORKER CORRECTNESS (§C3, the decisive edge): the control rides the
     * session-addressed queue, so the OWNING worker drains it and finds its
     * tier-2 context locally. If a control is drained where no tier-2 record
     * exists — a non-owner worker drained it, or the stream was already torn
     * down — the re-run is a SAFE no-op: no crash, no re-run, no frame. (The
     * tier-2 registry is worker-local; a miss there is exactly that edge.)
     *
     * @param mixed                $response the opaque transport handle (Swoole\Http\Response)
     * @param array<string, mixed> $data
     * @return int one of the CTRL_* outcomes
     */
    private function handleControlFrame(string $sessionId, mixed $response, array $data): int
    {
        return $this->controlRouter()->handle($sessionId, $response, $data);
    }

    /**
     * Fan-out to every active session of one user.
     *
     * @internal FENCED FAIL-CLOSED until Track R. This non-owner-request-scoped
     *           writer does zero content-vs-recipient authorization (it merely
     *           loops owner-scoped {@see self::deliver()} over a recipient list),
     *           so private content could ride it to non-entitled sessions. It is
     *           latent (zero callers); the throw fires BEFORE any deliver()/socket
     *           write so no frame can leak even partially. Track R replaces this
     *           throw with the per-recipient entitlement-gated implementation
     *           preserved below. Do NOT wire a caller before then.
     *
     * @param array<string, mixed> $data
     */
    public function deliverToUser(string $userId, array $data): int
    {
        throw FanOutNotYetGatedException::forFanOut(__METHOD__);

        // Track R restores the entitlement-gated form of the original body:
        //
        //     $userId = trim($userId);
        //     if ($userId === '') {
        //         return 0;
        //     }
        //     $sessionIds = $this->getAuthenticatedUserSessionIds($userId);
        //     $delivered = 0;
        //     foreach ($sessionIds as $sessionId) {
        //         // Track R: per-recipient entitlement check on ($sessionId, $data) here.
        //         $this->deliver($sessionId, $data);
        //         $delivered++;
        //     }
        //     return $delivered;
    }

    /**
     * System-wide fan-out to every authenticated session.
     *
     * @internal FENCED FAIL-CLOSED until Track R. System-wide broadcast with zero
     *           content-vs-recipient authorization; latent (zero callers). The
     *           throw fires BEFORE any deliver()/socket write so no frame can leak.
     *           Track R replaces this throw with the per-recipient entitlement-gated
     *           implementation preserved below. Do NOT wire a caller before then.
     *
     * @param array<string, mixed> $data
     */
    public function deliverToAuthenticatedUsers(array $data): int
    {
        throw FanOutNotYetGatedException::forFanOut(__METHOD__);

        // Track R restores the entitlement-gated form of the original body:
        //
        //     $sessionIds = $this->getAllAuthenticatedSessionIds();
        //     $delivered = 0;
        //     foreach ($sessionIds as $sessionId) {
        //         // Track R: per-recipient entitlement check on ($sessionId, $data) here.
        //         $this->deliver($sessionId, $data);
        //         $delivered++;
        //     }
        //     return $delivered;
    }

    private function closeSession(string $sessionId, Response $response, ?SseHeldOpenState $state = null): void
    {
        // This handler owns the response lifecycle end-to-end. SseKissHandler
        // marks the framework ResourceResponse as alreadySent so the emitter
        // does not also call status/header/end — that double-end pattern
        // SIGSEGV'd Swoole 6.2.1 workers under server-initiated close.
        // Reap every multiplex subscription bound to this session (a KISS
        // connection may host N). A reconnect reuses the session id, so when a
        // newer connection already owns the session (on any worker), only rows
        // subscribed before it opened are this connection's to reap; its
        // ownership, auth mapping and — where they live on this worker — its
        // registry entry and the coroutines started since are left to the new one.
        $supersededAt = $this->workerTables()->supersededAt($sessionId, $response);
        $this->runtime()->connectCoordinator?->reapSession($sessionId, $supersededAt, fn (): ?int => $this->workerTables()->supersededAt($sessionId, $response));
        // Asked again: the reap can yield on Redis, and a reconnect may land meanwhile.
        $nowSupersededAt = $this->workerTables()->supersededAt($sessionId, $response);
        $ownsLocalState = $nowSupersededAt === null || $this->sessionRegistry()->isOpenWith($sessionId, $response);
        // Still-queued payloads go where a reconnect looks — taken now, before the next Redis yield, or a reconnect landing in it inherits them as well.
        $handOff = $ownsLocalState ? $this->sessionRegistry()->takeQueued($sessionId) : [];
        if ($ownsLocalState) {
            // With its queue, before that yield too: deliver() would go on filling a queue nobody writes from.
            $this->sessionRegistry()->closeUnlessReplaced($sessionId, $response);
        }
        if ($nowSupersededAt !== null && $ownsLocalState) {
            // The new connection is on another worker: its renewed ids' re-run contexts here are stale.
            $this->runtime()->connectCoordinator?->releaseLocalContexts($sessionId, $nowSupersededAt);
        }
        // Always: a same-worker reconnect replaced the registry entry, yet the old live loop runs on; the cutoff spares the new one's.
        $this->cancelSessionCoroutines($sessionId, $nowSupersededAt);
        $this->leaveForNext($sessionId, $handOff); // first: what comes from now on is newer
        if ($nowSupersededAt === null && $supersededAt === null) {
            $this->removeSessionWorkerMapping($sessionId, $response);
            $this->unregisterAuthenticatedSession($sessionId, $response);
        }
        $this->connectionLimiter()->release($sessionId, $response);
        // Asked once more: the requeue can yield on Redis, and a reconnect landing meanwhile owns the coroutines it starts.
        $this->sessionCoroutines()->forget($sessionId, $this->workerTables()->supersededAt($sessionId, $response) ?? $nowSupersededAt);
        foreach ($state?->lastFrames() ?? [] as [$frame, $delivered]) {
            if (!$this->writeSse($response, $frame) && $delivered) {
                $this->deliver($sessionId, $frame); // kept like any other the page did not take
            }
        }
        @$response->end();
    }

    private function resolveClientIp(Request $request): string
    {
        return $this->requestGuard()->resolveClientIp($request);
    }

    /**
     * @see SseTransportModePolicy::maxConnectionAgeSeconds()
     */
    public function maxConnectionAgeSeconds(): int
    {
        return $this->transportModePolicy()->maxConnectionAgeSeconds();
    }

    private function rejectUnauthorized(Response $response, string $message): void
    {
        $this->requestGuard()->rejectUnauthorized($response, $message);
    }

    private function resolveSseAuthorizationError(
        bool $authenticated,
        bool $anonymousAllowed,
        string $demoStream,
        string $deferredRequestId,
        bool $safeBearerSessionId,
        bool $persistentRequested = false,
    ): ?string {
        return $this->requestGuard()->resolveAuthorizationError(
            $authenticated,
            $anonymousAllowed,
            $demoStream,
            $deferredRequestId,
            $safeBearerSessionId,
            $persistentRequested,
        );
    }

    /**
     * @return array{status: int, message: string}|null
     */
    private function resolveSseRequestRejection(bool $sameOrigin, ?string $authError): ?array
    {
        return $this->requestGuard()->resolveRejection($sameOrigin, $authError);
    }

    private function rejectTooManyRequests(Response $response, string $message): void
    {
        $this->requestGuard()->rejectTooManyRequests($response, $message);
    }

    private function rejectBadRequest(Response $response, string $message): void
    {
        $this->requestGuard()->rejectBadRequest($response, $message);
    }

    /**
     * @see SseTransportModePolicy::resolveMode() for the full mode table.
     */
    private function resolveTransportMode(
        string $rawMode,
        bool $authenticated,
        bool $anonymousAllowed,
        bool $safeBearerSessionId,
        string $deferredRequestId,
    ): ?string {
        return $this->transportModePolicy()->resolveMode(
            $rawMode,
            $authenticated,
            $anonymousAllowed,
            $safeBearerSessionId,
            $deferredRequestId,
        );
    }

    private function cancelSessionCoroutines(string $sessionId, ?int $before = null): void
    {
        $this->sessionCoroutines()->cancelFor($sessionId, $before);
    }

    private function getSsrBindToken(Request $request): string
    {
        $cookies = is_array($request->cookie) ? $request->cookie : [];

        return \Semitexa\Ssr\Application\Service\Isomorphic\DeferredBindCookie::tokenIn($cookies, SseStreamRequest::fromRequest($request)->deferredRequestId);
    }

    private function removeSessionWorkerMapping(string $sessionId, Response $response): void
    {
        $this->workerTables()->releaseOwnership($sessionId, $response);
    }

    private function unregisterAuthenticatedSession(string $sessionId, Response $response): void
    {
        $this->authSessionMap()->unregister($sessionId, $response);
    }

    private function touchActiveSession(string $sessionId): void
    {
        $this->authSessionMap()->touch($sessionId);
    }

    private function refreshAuthenticatedSessionMapping(
        Request $request,
        string $sessionId,
        string $authenticatedUserId,
        Response $response,
    ): string {
        return $this->authSessionMap()->refresh($request, $sessionId, $authenticatedUserId, $response);
    }

    private function canUsePersistentDeferredSse(Request $request): bool
    {
        $config = IsomorphicConfig::fromEnvironment();
        if (!$config->persistentDeferredSse) {
            return false;
        }

        if (!$config->persistentDeferredSseRequireAuth) {
            return true;
        }

        return $this->hasAuthenticatedSession($request);
    }

    private function hasAuthenticatedSession(Request $request): bool
    {
        return $this->authSessionMap()->isAuthenticated($request);
    }

    private function isSafeBearerSessionId(mixed $rawSessionId): bool
    {
        return $this->requestGuard()->isSafeBearerSessionId($rawSessionId);
    }

    private function resolveAuthenticatedUserId(Request $request): string
    {
        return $this->authSessionMap()->resolveUserId($request);
    }

    /**
     * Publish a DATA-LESS scope-invalidation signal on the SSE Redis bus
     * (Track R · P3 — the cross-instance push origin). The channel name carries
     * the full routing key; the body is intentionally empty, because the
     * subscriber re-runs the recipient's own chain rather than consuming row
     * data. A dropped signal is repaired by the next mutation's signal
     * (idempotent / lossy-tolerant).
     *
     * @see SseRedisSessionQueue::publishInvalidation()
     */
    public function publishScopeInvalidation(string $channel): void
    {
        $this->redisSessionQueue()->publishInvalidation($channel);
    }

    private function isSameOriginRequest(Request $request): bool
    {
        return $this->requestGuard()->isSameOriginRequest($request);
    }

    /**
     * The worker's admission-control collaborator.
     *
     * Lazily created rather than wired by a `Wire*Listener` because the guard is
     * stateless — there is nothing to seed, and nothing for two coroutines to
     * race over. `tk-sse-wire-di` replaces this accessor with a container
     * binding once every collaborator is extracted.
     */
    private function requestGuard(): SseRequestGuard
    {
        return $this->requestGuard ??= new SseRequestGuard();
    }

    private function transportModePolicy(): SseTransportModePolicy
    {
        return $this->transportModePolicy ??= new SseTransportModePolicy();
    }

    private function frameFactory(): SseFrameFactory
    {
        return $this->frameFactory ??= new SseFrameFactory();
    }

    private function connectionLimiter(): SseConnectionLimiter
    {
        return $this->connectionLimiter ??= new SseConnectionLimiter();
    }

    private function redisPool(): SseRedisPool
    {
        return $this->redisPoolResolver ??= new SseRedisPool();
    }

    private function redisSessionQueue(): SseSessionQueueInterface
    {
        return $this->redisSessionQueue ??= new SseRedisSessionQueue($this->redisPool());
    }

    private function authSessionMap(): SseAuthSessionMap
    {
        return $this->authSessionMap ??= new SseAuthSessionMap($this->redisPool());
    }

    private function reRunScope(): SseReRunScope
    {
        return $this->reRunScope ??= new SseReRunScope();
    }

    private function sessionCoroutines(): SseSessionCoroutines
    {
        return $this->sessionCoroutines ??= new SseSessionCoroutines(isset($this->container) ? $this->container : null);
    }

    private function sessionRegistry(): SseSessionRegistry
    {
        return $this->sessionRegistry ??= new SseSessionRegistry();
    }

    private function workerTables(): SseWorkerTables
    {
        return $this->workerTables ??= new SseWorkerTables();
    }

    private function runtime(): SseRuntime
    {
        return $this->runtime ??= new SseRuntime();
    }

    /**
     * Built fresh rather than memoized: the runtime's collaborators are wired
     * late, and a router captured before the lifecycle listeners ran would hold
     * the same holder anyway — but rebuilding keeps the dependency explicit and
     * costs one small object per control frame, which is not a hot path.
     */
    private function controlRouter(): SseControlRouter
    {
        return new SseControlRouter(
            $this->runtime(),
            $this->frameFactory(),
            $this->sessionRegistry(),
            $this->reRunScope(),
        );
    }
}
