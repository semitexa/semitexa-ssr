<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Async;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Semitexa\Core\Discovery\DiscoveredRoute;
use Semitexa\Core\Pipeline\ReRun\ReRunContext;
use Semitexa\Core\Pipeline\ReRun\ReRunnerInterface;
use Semitexa\Core\Pipeline\ReRun\ReRunResult;
use Semitexa\Core\Redis\RedisConnectionPool;
use Semitexa\Ssr\Application\Service\Async\AsyncResourceSseServer;
use Semitexa\Ssr\Application\Service\Async\SseAuthSessionMap;
use Semitexa\Ssr\Application\Service\Async\SseConnectionLimiter;
use Semitexa\Ssr\Application\Service\Async\SseHeldOpenState;
use Semitexa\Ssr\Application\Service\Async\SseRedisPool;
use Semitexa\Ssr\Application\Service\Async\SseRedisSessionQueue;
use Semitexa\Ssr\Application\Service\Async\SseRuntime;
use Semitexa\Ssr\Application\Service\Async\SseServer;
use Semitexa\Ssr\Application\Service\Async\SseSessionCoroutines;
use Semitexa\Ssr\Application\Service\Async\SseSessionRegistry;
use Semitexa\Ssr\Application\Service\Async\SseWorkerTables;
use Semitexa\Ssr\Application\Service\Async\SubscriptionDtoRegistry;
use Semitexa\Ssr\Application\Service\Async\SwooleSseTransport;
use Semitexa\Ssr\Application\Service\Isomorphic\DeferredBindCookie;
use Semitexa\Ssr\Application\Service\Isomorphic\DeferredRequestRegistry;
use Semitexa\Ssr\Configuration\IsomorphicConfig;
use Semitexa\Ssr\Tests\Unit\Async\Fixture\CountingSessionQueue;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Http\Server;
use Swoole\Table;

/**
 * tk-answer-lost-while-a-stream-closes. A page without a live stream opens one for every answer that
 * went to its stream, and opens the next on the close frame of the last ("drain"). To the end of its
 * teardown a connection still read as the one that holds the session. The answer to the next action,
 * when the same worker had it ready in that moment, went into the queue of a connection that wrote
 * nothing more: it came with a later answer, or never. A form then said nothing of its submit.
 *
 * So the frame a stream ends with goes out last, when the session is given up: the page reads no
 * further than that frame, and may open its next stream on it.
 */
#[RequiresPhpExtension('swoole')]
final class AnAnswerThatComesWhileAStreamClosesTest extends TestCase
{
    private const SLOTS = ['sessionRegistry', 'workerTables', 'redisSessionQueue', 'connectionLimiter', 'authSessionMap', 'runtime', 'sessionCoroutines'];

    private const SESSION = 'sse_0123456789abcdef0123456789abcdef';

    private const EARLIER = ['type' => 'ui.patch', 'n' => 1];

    private const ANSWER = ['type' => 'ui.patch', 'n' => 2];

    /** Asks something of the stream that takes it, and is never written to the page. */
    private const CONTROL = ['__ctrl' => 'unsubscribe', 'streaming_id' => 'stream_gone'];

    /** A feed the visitor may see no more ends the stream. */
    private const LOST = ['__ctrl' => 'rerun', 'streaming_id' => 'feed'];

    /** What the deferred part of a page ends with when nothing keeps its stream open. */
    private const DONE = ['type' => 'done', 'live' => false, 'close' => true, 'reconnect' => false];

    private const CONNECTED = '{"event":"connected","connected":true,"mode":"drain"}';

    private const CONNECTED_LIVE = '{"event":"connected","connected":true,"mode":"live"}';

    private const CLOSE = '{"event":"close","type":"done","close":true,"live":false,"reason":"drain_complete"}';

    /** @var array<string, mixed> */
    private array $saved = [];

    /** @var array<class-string, array<string, mixed>> what they hold for others, set aside: they are the process's */
    private array $registries = [DeferredRequestRegistry::class => [], SubscriptionDtoRegistry::class => []];

    private SseSessionRegistry $registry;

    private SseWorkerTables $tables;

    /** The same tables as another worker of the server sees them. */
    private SseWorkerTables $elsewhere;

    private CountingSessionQueue $queue;

    private SseConnectionLimiter $limiter;

    private string|false $maxAge = false;

    /** Runs once, while a connection that opens waits on Redis for its auth mapping. */
    private ?\Closure $whileItOpens = null;

    protected function setUp(): void
    {
        $this->maxAge = getenv('SSE_MAX_CONNECTION_AGE_SECONDS');
        foreach (self::SLOTS as $name) {
            $this->saved[$name] = (new \ReflectionProperty(SseServer::class, $name))->getValue(AsyncResourceSseServer::instance());
        }
        foreach (array_keys($this->registries) as $class) {
            $registry = new \ReflectionClass($class);
            $this->registries[$class] = $registry->getStaticProperties();
            foreach (array_intersect_key($registry->getDefaultProperties(), $this->registries[$class]) as $name => $empty) {
                $registry->setStaticPropertyValue($name, $empty);
            }
        }
        $sessions = new Table(64);
        $sessions->column('worker_id', Table::TYPE_INT, 8);
        $sessions->column('connection', Table::TYPE_STRING, 16);
        $sessions->column('opened_seq', Table::TYPE_INT, 8);
        $sessions->create();
        $deliver = new Table(64);
        $deliver->column('session_id', Table::TYPE_STRING, 64);
        $deliver->column('worker_id', Table::TYPE_INT, 8);
        $deliver->column('payload', Table::TYPE_STRING, 256);
        $deliver->create();
        $pending = new Table(64);
        $pending->column('session_id', Table::TYPE_STRING, 64);
        $pending->column('payload', Table::TYPE_STRING, 256);
        $pending->create();
        [$this->tables, $this->elsewhere] = array_map(function (int $worker) use ($sessions, $deliver, $pending): SseWorkerTables {
            $server = $this->createStub(Server::class);
            $server->method('getWorkerId')->willReturn($worker);
            $tables = new SseWorkerTables();
            $tables->setServer($server);
            $tables->setTables($sessions, $deliver, $pending);

            return $tables;
        }, [0, 1]);
        $this->registry = new SseSessionRegistry();
        $this->queue = new CountingSessionQueue();
        $this->limiter = new SseConnectionLimiter();
        $runtime = new SseRuntime();
        $runtime->transport = new SwooleSseTransport(); // the default one keeps what it wrote in Redis
        $runtime->reRunner = new class implements ReRunnerInterface {
            public function reRun(ReRunContext $context, array $filterOverride = []): ReRunResult
            {
                return ReRunResult::terminate('access_revoked');
            }
        };
        $route = new DiscoveredRoute('/feed', ['GET'], 'feed', \stdClass::class, \stdClass::class, [], 'http_request', 'sse', null, null, 'demo');
        SubscriptionDtoRegistry::set('feed', new ReRunContext(new \stdClass(), $route, [], self::SESSION, ''));
        $this->put('sessionRegistry', $this->registry);
        $this->put('workerTables', $this->tables);
        $this->put('redisSessionQueue', $this->queue);
        $this->put('connectionLimiter', $this->limiter);
        $this->put('sessionCoroutines', new SseSessionCoroutines());
        $this->put('runtime', $runtime);
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            $this->put($name, $value);
        }
        putenv('SSE_MAX_CONNECTION_AGE_SECONDS' . ($this->maxAge === false ? '' : '=' . $this->maxAge));
        DeferredRequestRegistry::reset(); // ends what this test's own one started
        foreach ($this->registries as $class => $values) {
            foreach ($values as $name => $value) {
                (new \ReflectionClass($class))->setStaticPropertyValue($name, $value);
            }
        }
    }

    #[Test]
    public function an_answer_ready_on_the_close_frame_of_a_drain_is_where_the_next_one_looks(): void
    {
        $waiting = null;
        $first = $this->drain(function (string $written) use (&$waiting): bool {
            if ($written === self::CLOSE) {
                AsyncResourceSseServer::deliver(self::SESSION, self::ANSWER);
                $waiting = $this->queue->frames[self::SESSION] ?? [];
            }

            return true;
        });
        $next = $this->drain();

        self::assertSame([self::CONNECTED, self::CLOSE], $first);
        self::assertSame([self::json(self::ANSWER)], $waiting, 'at once, not when the connection has ended');
        self::assertSame([self::json(self::ANSWER), self::CONNECTED, self::CLOSE], $next);
    }

    #[Test]
    public function without_redis_the_next_drain_finds_it_on_any_worker(): void
    {
        $this->queue->stores = false;
        $first = $this->drain(function (string $written): bool {
            match ($written) {
                // Another worker saw this connection hold the session, and gave it a frame of its own.
                self::CONNECTED => $this->elsewhere->queueForWorker(self::SESSION, 0, self::EARLIER),
                self::CLOSE => AsyncResourceSseServer::deliver(self::SESSION, self::ANSWER),
                default => null,
            };

            return true;
        });
        $this->put('workerTables', $this->elsewhere);
        $this->put('sessionRegistry', new SseSessionRegistry());
        $next = $this->drain();

        self::assertSame([self::CONNECTED, self::json(self::EARLIER), self::CLOSE], $first);
        self::assertSame([self::json(self::ANSWER), self::CONNECTED, self::CLOSE], $next);
    }

    #[Test]
    public function without_redis_a_frame_the_closing_stream_was_left_goes_to_the_next(): void
    {
        $this->queue->stores = false;
        $first = $this->drain(function (string $written): bool {
            match ($written) {
                self::CONNECTED => AsyncResourceSseServer::deliver(self::SESSION, self::EARLIER),
                // By now it has read the table for the last time, and still holds the session.
                self::json(self::EARLIER) => $this->elsewhere->queueForWorker(self::SESSION, 0, self::ANSWER),
                default => null,
            };

            return true;
        });
        $this->put('workerTables', $this->elsewhere);
        $this->put('sessionRegistry', new SseSessionRegistry());

        self::assertSame([self::CONNECTED, self::json(self::EARLIER), self::CLOSE], $first);
        self::assertSame([self::json(self::ANSWER), self::CONNECTED, self::CLOSE], $this->drain());
    }

    /** @return iterable<string, array{\Closure(self): void, string, 2?: int}> what ends a held stream, the frame it ends with, the longest life of one in seconds */
    public static function ends(): iterable
    {
        yield 'a frame from this worker' => [static fn (self $t) => AsyncResourceSseServer::deliver(self::SESSION, self::DONE), self::json(self::DONE)];
        yield 'a frame from another worker, without Redis' => [static function (self $t): void {
            $t->queue->stores = false;
            $t->elsewhere->queueForWorker(self::SESSION, 0, self::DONE);
        }, self::json(self::DONE)];
        yield 'a frame in Redis' => [static fn (self $t) => $t->queue->push(self::SESSION, [self::DONE]), self::json(self::DONE)];
        yield 'its age' => [static fn (self $t) => null, '{"event":"close","reason":"max_age","close":true}', 1];
    }

    #[Test]
    #[DataProvider('ends')]
    public function an_answer_ready_on_the_last_frame_of_a_held_stream_is_where_the_next_one_looks(\Closure $end, string $last, int $maxAge = 10): void
    {
        $held = null;
        $first = $this->connect(['mode' => 'live'], function (string $written) use ($end, $last, &$held): bool {
            if ($written === self::CONNECTED_LIVE) {
                $end($this);
            } elseif ($written === $last) {
                $held = $this->registry->isOpen(self::SESSION);
                AsyncResourceSseServer::deliver(self::SESSION, self::ANSWER);
            }

            return true;
        }, $maxAge);

        self::assertSame([self::CONNECTED_LIVE, $last], $first);
        self::assertFalse($held, 'the session was given up by then');
        self::assertSame([self::json(self::ANSWER), self::CONNECTED, self::CLOSE], $this->drain());
    }

    #[Test]
    public function an_answer_ready_on_the_last_frame_of_a_stream_with_a_route_of_its_own_is_where_the_next_one_looks(): void
    {
        $last = '{"event":"close","reason":"max_age","close":true}';
        $held = null;
        $first = $this->serve(static function (Request $request, Response $response): void {
            AsyncResourceSseServer::instance()->serveResourceStream($request, $response, self::SESSION, ['n' => 0]);
        }, [], function (string $written) use ($last, &$held): bool {
            if ($written === $last) {
                $held = $this->registry->isOpen(self::SESSION);
                AsyncResourceSseServer::deliver(self::SESSION, self::ANSWER);
            }

            return true;
        }, 1);

        self::assertSame(['{"_type":"ui.stream.id","stream_id":"' . self::SESSION . '"}', '{"n":0,"streaming_id":"' . self::SESSION . '"}', $last], $first);
        self::assertFalse($held, 'the session was given up by then');
        self::assertSame([self::json(self::ANSWER), self::CONNECTED, self::CLOSE], $this->drain());
    }

    /** The page's deferred request runs out in the moment between the two times it is asked for. */
    #[Test]
    public function an_answer_ready_on_the_refusal_of_a_deferred_stream_is_where_the_next_one_looks(): void
    {
        DeferredRequestRegistry::initialize(new IsomorphicConfig(enabled: true, deferredContextSize: 8192, requestSnapshotSize: 4096));
        DeferredRequestRegistry::store('dr_1', 'demo.home', [], ['slot'], 'token');
        $held = null;
        $first = $this->connect(['mode' => 'drain', 'deferred_request_id' => 'dr_1'], function (string $written) use (&$held): bool {
            if ($written === self::CONNECTED) {
                DeferredRequestRegistry::remove('dr_1');
            } else {
                $held = $this->registry->isOpen(self::SESSION);
                AsyncResourceSseServer::deliver(self::SESSION, self::ANSWER);
            }

            return true;
        });

        self::assertSame([self::CONNECTED, self::json(self::DONE)], $first);
        self::assertFalse($held, 'the session was given up by then');
        self::assertSame([self::json(self::ANSWER), self::CONNECTED, self::CLOSE], $this->drain());
    }

    /** The page is gone by then. The next stream is another one, and that refusal was about this one's request. */
    #[Test]
    public function a_refusal_the_page_did_not_take_does_not_end_its_next_stream(): void
    {
        DeferredRequestRegistry::initialize(new IsomorphicConfig(enabled: true, deferredContextSize: 8192, requestSnapshotSize: 4096));
        DeferredRequestRegistry::store('dr_1', 'demo.home', [], ['slot'], 'token');
        $refused = [];
        $this->connect(['mode' => 'drain', 'deferred_request_id' => 'dr_1'], static function (string $written) use (&$refused): bool {
            if ($written === self::CONNECTED) {
                DeferredRequestRegistry::remove('dr_1');

                return true;
            }
            $refused[] = $written;

            return false;
        });

        self::assertSame([self::json(self::DONE)], $refused);
        self::assertSame([self::CONNECTED, self::CLOSE], $this->drain());
    }

    /** @return iterable<string, array{\Closure(self, list<array<string, mixed>>): void}> what a held stream takes its frames from */
    public static function sources(): iterable
    {
        yield 'this worker' => [static function (self $t, array $frames): void {
            foreach ($frames as $frame) {
                AsyncResourceSseServer::deliver(self::SESSION, $frame);
            }
        }];
        yield 'another worker, without Redis' => [static function (self $t, array $frames): void {
            foreach ($frames as $frame) {
                $t->elsewhere->queueForWorker(self::SESSION, 0, $frame);
            }
        }];
        yield 'Redis' => [static fn (self $t, array $frames) => $t->queue->push(self::SESSION, $frames)];
    }

    #[Test]
    #[DataProvider('sources')]
    public function what_stands_behind_the_last_frame_of_a_held_stream_goes_out_before_it(\Closure $give): void
    {
        $written = $this->connect(['mode' => 'live'], function (string $written) use ($give): bool {
            if ($written === self::CONNECTED_LIVE) {
                $give($this, [self::EARLIER, self::DONE, self::ANSWER]);
            }

            return true;
        });

        self::assertSame([self::CONNECTED_LIVE, self::json(self::EARLIER), self::json(self::ANSWER), self::json(self::DONE)], $written);
        self::assertSame([self::CONNECTED, self::CLOSE], $this->drain(), 'nothing is left for the next one');
    }

    /** A subscription taken by a stream that is over would be reaped with it, and the page would wait for its feed. */
    #[Test]
    #[DataProvider('sources')]
    public function what_is_asked_of_a_stream_that_is_over_is_left_to_the_next(\Closure $give): void
    {
        $written = $this->connect(['mode' => 'live'], function (string $written) use ($give): bool {
            if ($written === self::CONNECTED_LIVE) {
                $give($this, [self::DONE, self::CONTROL, self::ANSWER]);
            }

            return true;
        });

        self::assertSame([self::CONNECTED_LIVE, self::json(self::DONE)], $written);
        $waiting = fn (): array => [...$this->queue->frames[self::SESSION] ?? [], ...array_column($this->tables->readDeliveriesFor(0, self::SESSION), 'payload')];
        self::assertSame([self::json(self::CONTROL), self::json(self::ANSWER)], $waiting());
        self::assertSame([self::json(self::ANSWER), self::CONNECTED, self::CLOSE], $this->drain());
        self::assertSame([], $waiting(), 'the next stream took it');
    }

    /** @return iterable<string, array{\Closure(self, list<array<string, mixed>>): void}> */
    public static function queues(): iterable
    {
        foreach (self::sources() as $name => $source) {
            if ($name !== 'another worker, without Redis') { // there a refused frame stays, and is tried again
                yield $name => $source;
            }
        }
    }

    /** What follows it would be drawn first. */
    #[Test]
    #[DataProvider('queues')]
    public function after_a_frame_the_page_did_not_take_a_held_stream_offers_no_other(\Closure $give): void
    {
        $offered = [];
        $this->connect(['mode' => 'live'], function (string $written) use ($give, &$offered): bool {
            $offered[] = $written;
            if ($written === self::CONNECTED_LIVE) {
                $give($this, [self::EARLIER, self::ANSWER]);
            }

            return $written !== self::json(self::EARLIER);
        });

        self::assertSame([self::CONNECTED_LIVE, self::json(self::EARLIER)], $offered);
        self::assertSame([self::json(self::EARLIER), self::json(self::ANSWER), self::CONNECTED, self::CLOSE], $this->drain());
    }

    /** In a table it stays, and the stream tries again. */
    #[Test]
    public function without_redis_a_frame_the_page_did_not_take_at_once_still_comes_before_those_behind_it(): void
    {
        $this->queue->stores = false;
        $offered = [];
        $written = $this->connect(['mode' => 'live'], function (string $written) use (&$offered): bool {
            $offered[] = $written;
            if ($written === self::CONNECTED_LIVE) {
                $this->elsewhere->queueForWorker(self::SESSION, 0, self::EARLIER);
                $this->elsewhere->queueForWorker(self::SESSION, 0, self::ANSWER);
            }

            return $offered !== [self::CONNECTED_LIVE, self::json(self::EARLIER)];
        }, 1);

        self::assertSame([self::CONNECTED_LIVE, self::json(self::EARLIER), self::json(self::ANSWER), '{"event":"close","reason":"max_age","close":true}'], $written);
        self::assertCount(5, $offered);
    }

    /** Which keeps the connection awake as well as a heartbeat does. */
    #[Test]
    #[DataProvider('passed')]
    public function what_a_stream_did_puts_its_next_heartbeat_off(array $frame): void
    {
        $long = time() - 100;
        $state = new SseHeldOpenState('', $long);
        self::assertSame(1, (int) $state->nextWaitSeconds($long + 14, 15, 1000, 1000));
        (new \ReflectionMethod(SseServer::class, 'pass'))->invoke(AsyncResourceSseServer::instance(), self::SESSION, $this->response(static fn (): bool => true), $frame, $state);

        self::assertGreaterThan(10, $state->nextWaitSeconds(time(), 15, 1000, 1000));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function passed(): iterable
    {
        yield 'a frame written' => [self::ANSWER];
        yield 'a control acted on' => [self::CONTROL];
    }

    /** The visitor was signed out: nothing that stands behind the word of it is shown. */
    #[Test]
    #[DataProvider('sources')]
    public function a_held_stream_that_lost_its_access_writes_nothing_more(\Closure $give): void
    {
        $offered = [];
        $this->connect(['mode' => 'live'], function (string $written) use ($give, &$offered): bool {
            $offered[] = $written;
            if ($written === self::CONNECTED_LIVE) {
                $give($this, [self::LOST, self::EARLIER, self::ANSWER]);
            }

            return true;
        });

        self::assertSame([self::CONNECTED_LIVE, '{"event":"close","reason":"access_revoked","close":true}'], $offered);
        self::assertSame([self::json(self::EARLIER), self::json(self::ANSWER), self::CONNECTED, self::CLOSE], $this->drain());
    }

    #[Test]
    #[DataProvider('places')]
    public function a_stream_that_opens_without_the_access_writes_nothing_of_what_waited(\Closure $give): void
    {
        $give($this, [self::LOST, self::EARLIER, self::ANSWER]);

        self::assertSame(['{"event":"close","reason":"access_revoked","close":true}'], $this->connect(['mode' => 'live'], null));
        self::assertSame([self::json(self::EARLIER), self::json(self::ANSWER), self::CONNECTED, self::CLOSE], $this->drain());
    }

    /** Without Redis it waits in a table. */
    #[Test]
    public function what_was_asked_while_the_page_had_no_stream_is_not_written_to_it(): void
    {
        $this->queue->stores = false;
        AsyncResourceSseServer::deliver(self::SESSION, self::CONTROL);
        AsyncResourceSseServer::deliver(self::SESSION, self::ANSWER);

        self::assertSame([self::json(self::ANSWER), self::CONNECTED, self::CLOSE], $this->drain());
    }

    /** The page is back on another worker while its old connection is still being opened. */
    #[Test]
    #[DataProvider('stores')]
    public function a_connection_that_was_replaced_takes_nothing_of_the_new_one(bool $redis): void
    {
        $this->queue->stores = $redis;
        AsyncResourceSseServer::deliver(self::SESSION, self::EARLIER);
        $new = $this->createStub(Response::class);
        $this->whileItOpens = function () use ($new): void {
            $this->elsewhere->recordOwnership(self::SESSION, $new);
            AsyncResourceSseServer::deliver(self::SESSION, self::ANSWER);
        };

        self::assertSame([], $this->drain());
        self::assertSame([self::json(self::EARLIER), self::json(self::ANSWER)], $redis ? $this->queue->frames[self::SESSION] : $this->elsewhere->takeWaitingFor(self::SESSION));
        self::assertNull($this->elsewhere->supersededAt(self::SESSION, $new));
    }

    /** What was parked while Redis was away stays in its table: handed over through Redis it would come after what is newer. */
    #[Test]
    public function a_connection_that_was_replaced_leaves_each_frame_in_its_store(): void
    {
        $this->tables->queuePending(self::SESSION, self::EARLIER);
        $this->queue->push(self::SESSION, [self::ANSWER]);
        $new = $this->createStub(Response::class);
        $this->whileItOpens = fn (): bool => $this->elsewhere->recordOwnership(self::SESSION, $new);

        self::assertSame([], $this->drain());
        self::assertSame([self::json(self::ANSWER)], $this->queue->frames[self::SESSION]);
        self::assertSame([self::json(self::EARLIER)], $this->elsewhere->takeWaitingFor(self::SESSION));
    }

    /** @return iterable<string, array{array<string, string>, list<string>}> */
    public static function drains(): iterable
    {
        yield 'what waited before it' => [['mode' => 'drain'], []];
        yield 'what comes while it is held' => [['mode' => 'live'], [self::CONNECTED_LIVE]];
    }

    /**
     * @param array<string, string> $query
     * @param list<string> $before
     */
    #[Test]
    #[DataProvider('drains')]
    public function a_stream_replaced_between_two_frames_leaves_the_second_to_the_new_one(array $query, array $before): void
    {
        $fill = fn () => $this->queue->push(self::SESSION, [self::EARLIER, self::ANSWER]);
        if ($before === []) {
            $fill();
        }
        $new = $this->createStub(Response::class);
        $written = $this->connect($query, function (string $written) use ($fill, $new): bool {
            match ($written) {
                self::CONNECTED_LIVE => $fill(),
                self::json(self::EARLIER) => $this->elsewhere->recordOwnership(self::SESSION, $new),
                default => null,
            };

            return true;
        });

        self::assertSame([...$before, self::json(self::EARLIER)], $written);
        self::assertSame([self::json(self::ANSWER)], $this->queue->frames[self::SESSION]);
        self::assertSame(count($before) + 1, $this->queue->pops, 'taken and put back, it could come after the one behind it');
    }

    /** @return iterable<string, array{string, list<string>, list<string>}> */
    public static function connections(): iterable
    {
        yield 'a drain' => ['drain', [self::CONNECTED], [self::CLOSE]];
        yield 'a held stream' => ['live', [self::CONNECTED_LIVE], []];
    }

    /**
     * The page is back on the same worker, and both its streams are on one queue.
     *
     * @param list<string> $first
     * @param list<string> $last
     */
    #[Test]
    #[DataProvider('connections')]
    public function a_stream_replaced_on_its_own_worker_leaves_the_rest_of_the_queue_to_the_new_one(string $mode, array $first, array $last): void
    {
        $new = $this->createStub(Response::class);
        $written = $this->connect(['mode' => $mode], function (string $written) use ($first, $new): bool {
            if ([$written] === $first) {
                AsyncResourceSseServer::deliver(self::SESSION, self::EARLIER);
                AsyncResourceSseServer::deliver(self::SESSION, self::ANSWER);
            } elseif ($written === self::json(self::EARLIER)) {
                $this->registry->open(self::SESSION, $new, '', '');
                $this->tables->recordOwnership(self::SESSION, $new);
            }

            return true;
        });

        self::assertSame([...$first, self::json(self::EARLIER), ...$last], $written);
        self::assertSame([self::ANSWER], $this->registry->queued(self::SESSION));
    }

    /**
     * The page is back on another worker, and has found the rows of the old one.
     *
     * @param list<string> $first
     * @param list<string> $last
     */
    #[Test]
    #[DataProvider('connections')]
    public function without_redis_a_stream_replaced_between_two_rows_leaves_the_second_to_the_new_one(string $mode, array $first, array $last): void
    {
        $this->queue->stores = false;
        $new = $this->createStub(Response::class);
        $found = [];
        $written = $this->connect(['mode' => $mode], function (string $written) use ($first, $new, &$found): bool {
            if ([$written] === $first) {
                $this->elsewhere->queueForWorker(self::SESSION, 0, self::EARLIER);
                $this->elsewhere->queueForWorker(self::SESSION, 0, self::ANSWER);
            } elseif ($written === self::json(self::EARLIER)) {
                $this->elsewhere->recordOwnership(self::SESSION, $new);
                $found = $this->elsewhere->takeWaitingFor(self::SESSION);
            }

            return true;
        });

        self::assertSame([...$first, self::json(self::EARLIER), ...$last], $written);
        self::assertContains(self::json(self::ANSWER), $found);
    }

    /** The page is back while the old stream still writes what had waited for it. */
    #[Test]
    public function without_redis_a_stream_replaced_in_its_backlog_leaves_the_rest_to_the_new_one(): void
    {
        $this->queue->stores = false;
        AsyncResourceSseServer::deliver(self::SESSION, self::EARLIER);
        AsyncResourceSseServer::deliver(self::SESSION, self::ANSWER);
        $new = $this->createStub(Response::class);
        $written = $this->drain(function () use ($new): bool {
            $this->elsewhere->recordOwnership(self::SESSION, $new);

            return true;
        });

        self::assertSame([self::json(self::EARLIER)], $written);
        self::assertSame([self::json(self::ANSWER)], array_column($this->elsewhere->readDeliveriesFor(1, self::SESSION), 'payload'));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function asked(): iterable
    {
        yield 'a frame' => [self::EARLIER];
        yield 'what is asked of the stream' => [self::LOST];
    }

    /**
     * The page is back while Redis was giving the old stream a frame.
     *
     * @param array<string, mixed> $frame
     */
    #[Test]
    #[DataProvider('asked')]
    public function what_redis_gave_to_a_stream_replaced_meanwhile_goes_back(array $frame): void
    {
        $this->queue->push(self::SESSION, [$frame, self::ANSWER]);
        $new = $this->createStub(Response::class);
        $this->queue->duringPop = function () use ($new): void {
            $this->elsewhere->recordOwnership(self::SESSION, $new);
        };

        self::assertSame([], $this->drain());
        self::assertSame([self::json($frame), self::json(self::ANSWER)], $this->queue->frames[self::SESSION]);
    }

    /** One was parked for this worker while the last stream closed here, the other came when there was none. */
    #[Test]
    public function without_redis_what_waits_in_both_tables_comes_in_its_order(): void
    {
        $this->queue->stores = false;
        $this->elsewhere->queueForWorker(self::SESSION, 0, self::EARLIER);
        AsyncResourceSseServer::deliver(self::SESSION, self::ANSWER);

        self::assertSame([self::json(self::EARLIER), self::json(self::ANSWER), self::CONNECTED, self::CLOSE], $this->drain());
    }

    /** They were parked in a table: there is no Redis, or it was away. */
    #[Test]
    #[DataProvider('stores')]
    public function what_waited_and_was_not_taken_waits_on(bool $redis): void
    {
        $this->queue->stores = $redis;
        $this->tables->queuePending(self::SESSION, self::EARLIER);
        $this->tables->queuePending(self::SESSION, self::ANSWER);

        $offered = [];
        $this->drain(static function (string $written) use (&$offered): bool {
            $offered[] = $written;

            return $written !== self::json(self::EARLIER);
        });

        self::assertSame([self::json(self::EARLIER)], $offered);
        self::assertSame([self::json(self::EARLIER), self::json(self::ANSWER), self::CONNECTED, self::CLOSE], $this->drain());
    }

    /** @return iterable<string, array{\Closure(self, list<array<string, mixed>>): void}> where the frames of a page without a stream wait for one */
    public static function places(): iterable
    {
        yield 'Redis' => [static fn (self $t, array $frames) => $t->queue->push(self::SESSION, $frames)];
        yield 'the table, without Redis' => [static function (self $t, array $frames): void {
            $t->queue->stores = false;
            foreach ($frames as $frame) {
                AsyncResourceSseServer::deliver(self::SESSION, $frame);
            }
        }];
        yield 'the memory of this worker' => [static function (self $t, array $frames): void {
            foreach ($frames as $frame) {
                $t->registry->buffer(self::SESSION, $frame);
            }
        }];
    }

    /** The page went away in the middle of its deferred part, and an answer came behind that part's end. */
    #[Test]
    #[DataProvider('places')]
    public function what_waited_behind_the_last_frame_of_an_earlier_stream_goes_out_before_it(\Closure $give): void
    {
        $give($this, [self::EARLIER, self::DONE, self::ANSWER]);

        self::assertSame([self::json(self::EARLIER), self::json(self::ANSWER), self::json(self::DONE)], $this->drain());
        self::assertSame([self::CONNECTED, self::CLOSE], $this->drain(), 'nothing is left for the next one');
    }

    /** Redis goes away between two frames. */
    #[Test]
    public function a_last_frame_ends_the_stream_also_when_the_next_frame_cannot_be_read(): void
    {
        $this->queue->push(self::SESSION, [self::EARLIER, self::DONE, self::ANSWER]);
        $this->queue->failFromPop = 3;
        self::assertSame([self::json(self::EARLIER), self::json(self::DONE)], $this->connect(['mode' => 'live'], null));

        $this->queue->failFromPop = null;
        self::assertSame([self::json(self::ANSWER), self::CONNECTED, self::CLOSE], $this->drain());
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> what the stream has no use for, and all the next one writes */
    public static function givenBack(): iterable
    {
        yield 'a frame the page did not take' => [self::EARLIER, [self::json(self::EARLIER), self::json(self::ANSWER), self::CONNECTED, self::CLOSE]];
        yield 'what is asked of a stream that is over' => [self::LOST, ['{"event":"close","reason":"access_revoked","close":true}']];
    }

    /**
     * Redis goes away right after it gave the frame.
     *
     * @param array<string, mixed> $frame
     * @param list<string> $next
     */
    #[Test]
    #[DataProvider('givenBack')]
    public function what_redis_does_not_take_back_still_comes_before_what_it_holds(array $frame, array $next): void
    {
        $this->queue->push(self::SESSION, [self::DONE, $frame, self::ANSWER]);
        $this->queue->takesBack = false;

        self::assertSame([self::json(self::DONE)], $this->connect(['mode' => 'live'], static fn (string $written): bool => $written !== self::json(self::EARLIER)));
        self::assertSame($next, $this->drain());
    }

    /** @return iterable<string, array{bool}> */
    public static function stores(): iterable
    {
        yield 'with Redis' => [true];
        yield 'without Redis' => [false];
    }

    /** A frame somebody delivered waits until a page takes it. What a stream says of its own end is of no use to another. */
    #[Test]
    #[DataProvider('stores')]
    public function a_last_frame_the_page_did_not_take_waits_for_the_next_stream_if_it_was_delivered(bool $redis): void
    {
        $this->queue->stores = $redis;
        $this->drain(static function (string $written): bool {
            if ($written === self::CONNECTED) {
                AsyncResourceSseServer::deliver(self::SESSION, self::DONE);
            }

            return $written === self::CONNECTED; // then the page is gone
        });

        self::assertSame([self::json(self::DONE)], $this->drain());
        self::assertSame([self::CONNECTED, self::CLOSE], $this->drain());
    }

    #[Test]
    public function what_comes_while_a_drain_writes_goes_out_before_its_close_frame(): void
    {
        $written = $this->drain(static function (string $written): bool {
            match ($written) {
                self::CONNECTED => AsyncResourceSseServer::deliver(self::SESSION, self::EARLIER),
                self::json(self::EARLIER) => AsyncResourceSseServer::deliver(self::SESSION, self::ANSWER),
                default => null,
            };

            return true;
        });

        self::assertSame([self::CONNECTED, self::json(self::EARLIER), self::json(self::ANSWER), self::CLOSE], $written);
        self::assertSame([], $this->queue->frames[self::SESSION] ?? [], 'nothing is left for the next one');
    }

    #[Test]
    #[DataProvider('stores')]
    public function a_frame_the_page_did_not_take_waits_for_the_next_drain_with_those_after_it(bool $redis): void
    {
        $this->queue->stores = $redis;
        $this->drain(static function (string $written): bool {
            if ($written !== self::CONNECTED) {
                return false; // the page is gone
            }
            AsyncResourceSseServer::deliver(self::SESSION, self::EARLIER);
            AsyncResourceSseServer::deliver(self::SESSION, self::ANSWER);

            return true;
        });

        self::assertSame([self::json(self::EARLIER), self::json(self::ANSWER), self::CONNECTED, self::CLOSE], $this->drain());
    }

    #[Test]
    public function an_answer_that_comes_while_the_teardown_waits_is_kept_behind_what_waited_before(): void
    {
        $waited = false;
        $inCoroutine = function () use (&$waited): void {
            // The one Redis client of the auth map is out: the teardown waits for it.
            $clients = new Channel(1);
            $this->put('authSessionMap', new SseAuthSessionMap(self::pool($clients)));
            $response = $this->createStub(Response::class);
            $this->registry->open(self::SESSION, $response, '', '');
            $this->tables->recordOwnership(self::SESSION, $response);
            $this->registry->enqueue(self::SESSION, self::EARLIER);
            $closed = new Channel(1);
            Coroutine::create(function () use ($response, $closed): void {
                $this->closeSession($response);
                $closed->push(true);
            });
            $waited = $closed->isEmpty();

            AsyncResourceSseServer::deliver(self::SESSION, self::ANSWER);

            $clients->push(self::client());
            self::assertTrue($closed->pop(1.0), 'the teardown ends');
        };
        Coroutine\run($inCoroutine);

        self::assertTrue($waited, 'the answer came in the middle of the teardown');
        self::assertSame([self::json(self::EARLIER), self::json(self::ANSWER)], $this->queue->frames[self::SESSION] ?? []);
        self::assertFalse($this->registry->isOpen(self::SESSION));
    }

    #[Test]
    public function an_answer_that_comes_while_the_waiting_frames_are_handed_over_goes_behind_them(): void
    {
        $sent = $done = [];
        Coroutine\run(function () use (&$sent, &$done): void {
            // The one Redis client of the queue is out: the hand-over waits for it, and so does the answer.
            $clients = new Channel(1);
            $this->put('redisSessionQueue', new SseRedisSessionQueue(self::pool($clients)));
            $this->put('authSessionMap', new SseAuthSessionMap(self::pool(self::filled())));
            $response = $this->createStub(Response::class);
            $this->registry->open(self::SESSION, $response, '', '');
            $this->tables->recordOwnership(self::SESSION, $response);
            $this->registry->enqueue(self::SESSION, self::EARLIER);
            $ended = new Channel(2);
            Coroutine::create(function () use ($response, $ended): void {
                $this->closeSession($response);
                $ended->push('the teardown');
            });
            Coroutine::create(static function () use ($ended): void {
                AsyncResourceSseServer::deliver(self::SESSION, self::ANSWER);
                $ended->push('the answer');
            });

            $clients->push(self::client(static function (string $command, array $arguments) use (&$sent): void {
                // The frames come last, after the script, two keys and six values.
                if ($command === 'eval' && $arguments[4] === 'RPUSH') {
                    array_push($sent, ...array_slice($arguments, 10));
                }
            }));
            $done = [$ended->pop(1.0), $ended->pop(1.0)];
        });

        self::assertEqualsCanonicalizing(['the answer', 'the teardown'], $done);
        self::assertSame([self::json(self::EARLIER), self::json(self::ANSWER)], $sent);
    }

    /** @return iterable<string, array{bool}> */
    public static function claims(): iterable
    {
        yield 'and holds the session' => [true];
        yield 'and is about to claim the session' => [false];
    }

    /** The page is back on the same worker before its old stream has ended. */
    #[Test]
    #[DataProvider('claims')]
    public function a_stream_that_was_replaced_closes_nothing_of_the_new_one(bool $claimed): void
    {
        $old = $this->createStub(Response::class);
        $new = $this->createStub(Response::class);
        $this->registry->open(self::SESSION, $old, '', '');
        $this->tables->recordOwnership(self::SESSION, $old);
        $this->registry->open(self::SESSION, $new, '', '');
        if ($claimed) {
            $this->tables->recordOwnership(self::SESSION, $new);
        }
        $this->registry->enqueue(self::SESSION, self::EARLIER);

        Coroutine\run(function () use ($old): void {
            $this->put('authSessionMap', new SseAuthSessionMap(self::pool(self::filled())));
            $this->closeSession($old);
        });

        self::assertTrue($this->registry->isOpenWith(self::SESSION, $new));
        // The new stream has the frame in its own queue, or finds it in Redis when it has claimed the session.
        self::assertSame($claimed ? [self::EARLIER] : [], $this->registry->queued(self::SESSION));
        self::assertSame($claimed ? [] : [self::json(self::EARLIER)], $this->queue->frames[self::SESSION] ?? []);
    }

    /** The page is back, on the same worker, while its old stream still writes to the socket it has left. */
    #[Test]
    #[DataProvider('stores')]
    public function what_a_stream_replaced_on_its_own_worker_did_not_get_out_goes_to_the_new_one(bool $redis): void
    {
        $this->queue->stores = $redis;
        $new = $this->createStub(Response::class);
        $this->connect(['mode' => 'live'], function (string $written) use ($new): bool {
            if ($written === self::CONNECTED_LIVE) {
                AsyncResourceSseServer::deliver(self::SESSION, self::EARLIER);

                return true;
            }
            $this->registry->open(self::SESSION, $new, '', '');
            $this->tables->recordOwnership(self::SESSION, $new);

            return false;
        });

        self::assertTrue($this->registry->isOpenWith(self::SESSION, $new));
        self::assertNull($this->tables->supersededAt(self::SESSION, $new));
        // Where a held stream looks: the pending table is read only by one that opens.
        self::assertSame([self::json(self::EARLIER)], $redis ? $this->queue->frames[self::SESSION] : array_column($this->tables->readDeliveriesFor(0, self::SESSION), 'payload'));
    }

    /** The page is back on another worker, and the old stream still had a frame for it. */
    #[Test]
    #[DataProvider('stores')]
    public function what_a_replaced_stream_did_not_get_out_goes_to_the_new_one(bool $redis): void
    {
        $this->queue->stores = $redis;
        $old = $this->createStub(Response::class);
        $new = $this->createStub(Response::class);
        $this->registry->open(self::SESSION, $old, '', '');
        $this->tables->recordOwnership(self::SESSION, $old);
        $this->registry->enqueue(self::SESSION, self::EARLIER);
        $this->elsewhere->recordOwnership(self::SESSION, $new);

        Coroutine\run(function () use ($old): void {
            $this->put('authSessionMap', new SseAuthSessionMap(self::pool(self::filled())));
            $this->closeSession($old);
        });

        // Where a held stream looks, too: in Redis, or in the row of its own worker.
        self::assertSame([self::json(self::EARLIER)], $redis ? $this->queue->frames[self::SESSION] : array_column($this->elsewhere->readDeliveriesFor(1, self::SESSION), 'payload'));
    }

    #[Test]
    public function the_last_frame_is_sent_when_the_session_is_given_up(): void
    {
        $response = $this->createStub(Response::class);
        $at = null;
        $response->method('write')->willReturnCallback(function (string $chunk) use (&$at): bool {
            $at = [self::payload($chunk), $this->queue->frames[self::SESSION] ?? [], $this->registry->isOpen(self::SESSION), $this->tables->isOwnedSomewhere(self::SESSION), $this->limiter->totalOpenConnections()];

            return true;
        });
        $this->limiter->tryAcquire('203.0.113.7', self::SESSION, $response);
        $this->registry->open(self::SESSION, $response, '', '');
        $this->tables->recordOwnership(self::SESSION, $response);
        $this->registry->enqueue(self::SESSION, self::EARLIER);

        Coroutine\run(function () use ($response): void {
            $this->put('authSessionMap', new SseAuthSessionMap(self::pool(self::filled())));
            $state = new SseHeldOpenState('', time());
            $state->closeWith(['event' => 'close', 'reason' => 'drain_complete']);
            $this->closeSession($response, $state);
        });

        self::assertSame(['{"event":"close","reason":"drain_complete"}', [self::json(self::EARLIER)], false, false, 0], $at);
    }

    /**
     * One whole connection of a page that asks for what waits.
     *
     * @param (\Closure(string): bool)|null $onWrite
     * @return list<string>
     */
    private function drain(?\Closure $onWrite = null): array
    {
        return $this->connect(['mode' => 'drain'], $onWrite);
    }

    /**
     * One whole connection of a page.
     *
     * @param array<string, string> $query
     * @param (\Closure(string): bool)|null $onWrite
     * @return list<string>
     */
    private function connect(array $query, ?\Closure $onWrite, int $maxAge = 10): array
    {
        return $this->serve(static function (Request $request, Response $response): void {
            (new \ReflectionMethod(SseServer::class, 'handleSse'))->invoke(AsyncResourceSseServer::instance(), $request, $response);
        }, $query, $onWrite, $maxAge);
    }

    /**
     * @param \Closure(Request, Response): void $connection
     * @param array<string, string> $query
     * @param (\Closure(string): bool)|null $onWrite told each payload as it is written; false = the page did not take it
     * @return list<string> the payloads the page got
     */
    private function serve(\Closure $connection, array $query, ?\Closure $onWrite, int $maxAge): array
    {
        putenv('SSE_MAX_CONNECTION_AGE_SECONDS=' . $maxAge);
        $got = [];
        $response = $this->response(static function (string $payload) use (&$got, $onWrite): bool {
            $taken = $onWrite === null || $onWrite($payload);
            if ($taken) {
                $got[] = $payload;
            }

            return $taken;
        });
        $request = new Request();
        $request->get = ['session_id' => self::SESSION] + $query;
        $request->header = ['host' => 'app.test', 'origin' => 'https://app.test'];
        $request->server = ['remote_addr' => '203.0.113.7', 'request_uri' => '/__semitexa_kiss'];
        $request->cookie = [DeferredBindCookie::nameFor('dr_1') => 'token'];
        Coroutine\run(function () use ($connection, $request, $response): string {
            $this->put('authSessionMap', new SseAuthSessionMap(self::pool(self::filled(function (): void {
                [$now, $this->whileItOpens] = [$this->whileItOpens, null];
                $now?->__invoke();
            }))));
            $connection($request, $response);

            return 'handed to every function the coroutine deferred, the teardown too';
        });

        return $got;
    }

    /** @param \Closure(string): bool $onWrite told each payload; whether the page takes it */
    private function response(\Closure $onWrite): Response
    {
        $response = $this->createStub(Response::class);
        $response->method('write')->willReturnCallback(static fn (string $chunk): bool => $onWrite(self::payload($chunk)));

        return $response;
    }

    private function closeSession(Response $response, ?SseHeldOpenState $state = null): void
    {
        (new \ReflectionMethod(SseServer::class, 'closeSession'))->invoke(AsyncResourceSseServer::instance(), self::SESSION, $response, $state);
    }

    private function put(string $slot, mixed $value): void
    {
        (new \ReflectionProperty(SseServer::class, $slot))->setValue(AsyncResourceSseServer::instance(), $value);
    }

    private static function payload(string $chunk): string
    {
        return preg_match('/^data: (.*)$/m', $chunk, $found) === 1 ? $found[1] : $chunk;
    }

    /** @param array<string, mixed> $frame */
    private static function json(array $frame): string
    {
        return json_encode($frame, JSON_THROW_ON_ERROR);
    }

    private static function filled(?\Closure $onCommand = null): Channel
    {
        $clients = new Channel(1);
        $clients->push(self::client($onCommand));

        return $clients;
    }

    private static function pool(Channel $clients): SseRedisPool
    {
        $redis = new RedisConnectionPool(1, ['host' => '127.0.0.1']);
        (new \ReflectionProperty(RedisConnectionPool::class, 'pool'))->setValue($redis, $clients);
        $pool = new SseRedisPool();
        (new \ReflectionProperty(SseRedisPool::class, 'pool'))->setValue($pool, $redis);

        return $pool;
    }

    /**
     * Answers every command with 1, so it never opens its connection.
     *
     * @param (\Closure(string, array<mixed>): void)|null $onCommand told every one of them
     */
    private static function client(?\Closure $onCommand = null): Client
    {
        $client = new class extends Client {
            public ?\Closure $onCommand = null;

            public function __call($commandID, $arguments): int
            {
                ($this->onCommand)?->__invoke($commandID, $arguments);

                return 1;
            }
        };
        $client->onCommand = $onCommand;

        return $client;
    }
}
