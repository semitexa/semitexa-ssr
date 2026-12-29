<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Async;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\DiscoveredRoute;
use Semitexa\Core\HttpResponse;
use Semitexa\Core\Pipeline\ReRun\ReRunContext;
use Semitexa\Core\Pipeline\ReRun\ReRunnerInterface;
use Semitexa\Core\Pipeline\ReRun\ReRunResult;
use Semitexa\Core\Server\SseFrame;
use Semitexa\Core\Server\SseTransportInterface;
use Semitexa\Core\Support\Row;
use Semitexa\Ssr\Application\Service\Async\SseControlFrame;
use Semitexa\Ssr\Application\Service\Async\SseControlRouter;
use Semitexa\Ssr\Application\Service\Async\SseFrameFactory;
use Semitexa\Ssr\Application\Service\Async\SseHeldOpenState;
use Semitexa\Ssr\Application\Service\Async\SseReRunScope;
use Semitexa\Ssr\Application\Service\Async\SseRuntime;
use Semitexa\Ssr\Application\Service\Async\SseServer;
use Semitexa\Ssr\Application\Service\Async\SseSessionRegistry;
use Semitexa\Ssr\Application\Service\Async\SseWorkerTables;
use Semitexa\Ssr\Application\Service\Async\SubscriptionDtoRegistry;
use Semitexa\Ssr\Application\Service\Async\ViewChangeCoalescer;
use Semitexa\Ssr\Tests\Unit\Async\Fixture\CountingSessionQueue;
use Swoole\Http\Response;
use Swoole\Http\Server;
use Swoole\Table;

/**
 * tk-ssr-lost-view-change-keeps-its-mark. The first of several view changes is sent to the stream, the
 * others wait for it under a mark in a shared table. When the one that was sent was lost (without Redis
 * a full table refused it), the mark stayed, and the grid answered no page and no search again.
 */
#[RequiresPhpExtension('swoole')]
final class AViewChangeLostOnItsWayTest extends TestCase
{
    private const SESSION = 'sse_0123456789abcdef0123456789abcdef';

    private const GRID = 'str_0123456789abcdef0123456789abcdef';

    private int $now = 1_000_000;

    private ViewChangeCoalescer $views;

    private SseRuntime $runtime;

    private CountingSessionQueue $queue;

    /** @var array<string, mixed> the worker's own, set aside */
    private array $registered = [];

    protected function setUp(): void
    {
        $this->registered = (new \ReflectionClass(SubscriptionDtoRegistry::class))->getStaticProperties();
        SubscriptionDtoRegistry::clear();
        $route = new DiscoveredRoute('/feed', ['GET'], 'feed', \stdClass::class, \stdClass::class, [], 'http_request', 'sse', null, null, 'demo');
        SubscriptionDtoRegistry::set(self::GRID, new ReRunContext(new \stdClass(), $route, [], self::SESSION, ''));
        $this->views = ViewChangeCoalescer::create(64, fn (): int => $this->now);
        $this->runtime = new SseRuntime();
        $this->runtime->viewChangeCoalescer = $this->views;
        $this->queue = new CountingSessionQueue();
    }

    protected function tearDown(): void
    {
        foreach ($this->registered as $name => $value) {
            (new \ReflectionClass(SubscriptionDtoRegistry::class))->setStaticPropertyValue($name, $value);
        }
    }

    /** Held by another worker the frame goes to the one table, held by none to the other. */
    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function one_a_full_table_refused_is_not_waited_for(bool $held): void
    {
        $this->queue->stores = false;
        $frames = self::table(['session_id' => 64, 'worker_id' => 0, 'payload' => 256]);
        $sessions = self::table(['worker_id' => 0]);
        if ($held) {
            $sessions->set(self::SESSION, ['worker_id' => 0]);
        }
        $server = $this->server($sessions, $frames);
        $taken = array_filter(range(1, 5000), static fn (int $n): bool => @$frames->set('other_' . $n, ['session_id' => 'another', 'worker_id' => 7]));
        self::assertNotSame([], $taken, 'it takes some');
        self::assertLessThan(5000, count($taken), 'the table is full, whatever slot a key falls to');

        $server->submitViewChange(self::SESSION, ['page' => 2], self::GRID);

        // Room again: the very next command goes out, with its view.
        foreach ($taken as $n) {
            $frames->del('other_' . $n);
        }
        $server->submitViewChange(self::SESSION, ['page' => 3], self::GRID);
        $server->submitViewChange(self::SESSION, ['page' => 4], self::GRID);
        self::assertSame(4, $this->views->peek(self::GRID)['page'] ?? null);
        $sent = [];
        foreach ($frames as $row) {
            if (is_array($row) && ($row['session_id'] ?? null) === self::SESSION) {
                $sent[] = Row::of($row)->string('payload');
            }
        }
        self::assertCount(1, $sent, 'page 4 waits for the one page 3 sent');
        self::assertSame([['page' => 4]], $this->shownBy($sent));
    }

    /** The stream had it and closed, and Redis went away: the table takes it back, or is full. */
    #[Test]
    #[TestWith(['drainRedisQueueForSession', true])]
    #[TestWith(['drainRedisQueueForSession', false])]
    #[TestWith(['leaveForNext', true])]
    #[TestWith(['leaveForNext', false])]
    public function one_a_closing_stream_could_not_leave_is_not_waited_for(string $way, bool $full): void
    {
        $frames = self::table(['session_id' => 64, 'worker_id' => 0, 'payload' => 256]);
        $server = $this->server(self::table(['worker_id' => 0]), $frames);
        $server->submitViewChange(self::SESSION, ['page' => 2], self::GRID);
        self::assertFalse($this->views->submit(self::GRID, ['page' => 3]), 'waited for');
        for ($n = 1; $n <= ($full ? 5000 : 1); $n++) {
            @$frames->set('other_' . $n, ['session_id' => 'another', 'worker_id' => 7]);
        }
        $state = new SseHeldOpenState('', time());
        $this->queue->duringPop = $state->close(...);
        $this->queue->takesBack = false;
        $control = Row::keyedByName((array) json_decode($this->queue->frames[self::SESSION][0], true));
        $arguments = ['drainRedisQueueForSession' => [self::SESSION, $this->createStub(Response::class), $state], 'leaveForNext' => [self::SESSION, [$control]]];
        $this->queue->stores = $way !== 'leaveForNext';
        $this->router()->lost(SseControlFrame::rerun(self::GRID, 'leads'));
        self::assertFalse($this->views->submit(self::GRID, ['page' => 3]), 'a refused frame of another kind says nothing of the view');

        (new \ReflectionMethod(SseServer::class, $way))->invoke($server, ...$arguments[$way]);

        $held = array_unique(array_column(iterator_to_array($frames), 'session_id'));
        sort($held);
        self::assertSame($full ? ['another'] : ['another', self::SESSION], $held, 'where it is');
        self::assertSame(3, $this->views->peek(self::GRID)['page'] ?? null, 'its view stays');
        self::assertSame($full, $this->views->submit(self::GRID, ['page' => 4]));
    }

    /** Its stream is on this worker, or there is none and no shared table to wait in. */
    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function one_that_waits_on_this_worker_is_waited_for(bool $held): void
    {
        $this->queue->stores = false;
        $registry = new SseSessionRegistry();
        if ($held) {
            $registry->open(self::SESSION, new \stdClass(), '', '');
        }
        $server = $this->server(registry: $registry);

        $server->submitViewChange(self::SESSION, ['page' => 2], self::GRID);
        $server->submitViewChange(self::SESSION, ['page' => 3], self::GRID);

        self::assertSame([2], array_column(array_column([...$registry->queued(self::SESSION), ...$registry->buffered(self::SESSION)], 'params'), 'page'));
        self::assertSame(3, $this->views->peek(self::GRID)['page'] ?? null);
    }

    /** Its worker died, or a queue that was too long dropped it: nobody can say so. */
    #[Test]
    public function one_nobody_saw_lost_is_waited_for_some_seconds_and_then_asked_again_once(): void
    {
        $asked = fn (int $page): bool => $this->views->submit(self::GRID, ['page' => $page]);

        self::assertSame([true, false], [$asked(1), $asked(2)]);
        $this->now += 4;
        self::assertFalse($asked(3), 'it may still be on its way');
        $this->now += 1; // five, as the changelog says
        self::assertSame([true, false], [$asked(4), $asked(5)], 'asked again, and the burst still collapses');
        $this->now += 4;
        self::assertFalse($asked(6), 'the second one has its own seconds');
        self::assertSame(['page' => 6], $this->views->consume(self::GRID));
        self::assertTrue($asked(7), 'read, the mark is gone');
        $this->now += 4;
        self::assertFalse($asked(8), 'and the next one has its own seconds as well');
    }

    /** On a server nobody sets the clock. */
    #[Test]
    public function the_time_of_a_mark_is_the_time_of_day(): void
    {
        $table = (new \ReflectionProperty(ViewChangeCoalescer::class, 'table'))->getValue($views = ViewChangeCoalescer::create(64));
        self::assertInstanceOf(Table::class, $table);
        $before = time();
        self::assertTrue($views->submit(self::GRID, ['page' => 1]));

        self::assertContains($table->get(self::GRID, 'since'), range($before, time()));
    }

    /** The first was only late: whichever of the two comes first, the grid ends on the view asked for last. */
    #[Test]
    #[TestWith([false, 3])]
    #[TestWith([true, 3])]
    #[TestWith([false, 4])]
    #[TestWith([true, 4])]
    public function one_that_was_only_late_does_not_bring_an_older_view_back(bool $overtaken, int $last): void
    {
        $server = $this->server();
        $server->submitViewChange(self::SESSION, ['page' => 2], self::GRID);
        $this->now += ViewChangeCoalescer::PENDING_SECONDS;
        foreach (range(3, $last) as $page) {
            $server->submitViewChange(self::SESSION, ['page' => $page], self::GRID);
        }

        $frames = $this->queue->frames[self::SESSION];
        self::assertCount(2, $frames);
        self::assertSame([['page' => $last]], $this->shownBy($overtaken ? array_reverse($frames) : $frames));
    }

    /** Redis took it and then failed, and the table was full: its sender counts it lost. */
    #[Test]
    public function one_that_got_through_after_all_brings_the_latest_view(): void
    {
        $frames = self::table(['session_id' => 64, 'worker_id' => 0, 'payload' => 256]);
        foreach (range(1, 5000) as $n) {
            @$frames->set('other_' . $n, ['session_id' => 'another', 'worker_id' => 7]);
        }
        $server = $this->server(self::table(['worker_id' => 0]), $frames);
        $this->queue->admits = false;
        $this->queue->duringPush = static fn (): bool => $server->submitViewChange(self::SESSION, ['page' => 3], self::GRID);

        $server->submitViewChange(self::SESSION, ['page' => 2], self::GRID);

        self::assertCount(1, $this->queue->frames[self::SESSION], 'page 3 waits for the one on its way');
        self::assertSame([['page' => 3]], $this->shownBy($this->queue->frames[self::SESSION]));
    }

    /** A view sent right behind its subscribe has no mark, and one is not made of its being refused: nobody would clear it. */
    #[Test]
    public function what_had_no_mark_gets_none(): void
    {
        $this->views->askAgain(self::GRID);

        self::assertSame(0, $this->views->count());
    }

    /** Without a row for the mark the commands do not collapse, and the grid still answers each. */
    #[Test]
    public function a_grid_with_no_room_for_its_mark_is_still_told(): void
    {
        $this->views = $this->runtime->viewChangeCoalescer = ViewChangeCoalescer::create(1, fn (): int => $this->now);
        for ($i = 0; $i < 5000 && $this->views->count() < 5000; $i++) {
            $this->views->submit('str_' . $i, ['page' => 1]);
        }
        $refused = null;
        for ($i = 0; $i < 5000 && $refused === null; $i++) {
            $refused = $this->views->isPending('str_' . $i) ? null : 'str_' . $i;
        }
        self::assertIsString($refused, 'the table is full');
        $context = SubscriptionDtoRegistry::get(self::GRID);
        self::assertNotNull($context);
        SubscriptionDtoRegistry::set($refused, $context);

        $server = $this->server();
        $server->submitViewChange(self::SESSION, ['page' => 2], $refused);
        $server->submitViewChange(self::SESSION, ['page' => 3], $refused);

        self::assertSame([['page' => 2], ['page' => 3]], $this->shownBy($this->queue->frames[self::SESSION]));
    }

    /** Sent right behind their subscribe, they have no row: each travels with its control, in order. */
    #[Test]
    public function views_asked_for_before_the_grid_is_attached_are_all_shown(): void
    {
        $context = SubscriptionDtoRegistry::get(self::GRID);
        self::assertNotNull($context);
        SubscriptionDtoRegistry::remove(self::GRID);
        $server = $this->server();
        $server->submitViewChange(self::SESSION, ['page' => 2], self::GRID);
        $server->submitViewChange(self::SESSION, ['page' => 3], self::GRID);
        SubscriptionDtoRegistry::set(self::GRID, $context);

        self::assertSame([['page' => 2], ['page' => 3]], $this->shownBy($this->queue->frames[self::SESSION]));
    }

    /** It cannot travel and the grid is drawn as it is; its mark goes with the control, and the next one is answered. */
    #[Test]
    public function a_view_that_does_not_encode_holds_up_no_later_one(): void
    {
        $server = $this->server();
        $server->submitViewChange(self::SESSION, ['q' => "\xB1"], self::GRID);
        self::assertSame([[]], $this->shownBy($this->queue->frames[self::SESSION]));

        $server->submitViewChange(self::SESSION, ['q' => 'a'], self::GRID);
        self::assertSame([['q' => 'a']], $this->shownBy(array_slice($this->queue->frames[self::SESSION], 1)));
    }

    /**
     * @param list<string> $frames
     * @return list<array<string, mixed>> the view each of them puts over the one shown
     */
    private function shownBy(array $frames): array
    {
        $views = [];
        $this->runtime->reRunner = new class (static function (array $view) use (&$views): void {
            $views[] = Row::keyedByName($view);
        }) implements ReRunnerInterface {
            /** @param \Closure(array<string, mixed>): void $shown */
            public function __construct(private readonly \Closure $shown) {}

            public function reRun(ReRunContext $context, array $filterOverride = []): ReRunResult
            {
                ($this->shown)($filterOverride);

                return ReRunResult::frame(HttpResponse::json(['rows' => []]));
            }
        };
        $this->runtime->transport = new class () implements SseTransportInterface {
            public function writeFrame(mixed $stream, SseFrame $frame): bool
            {
                return true;
            }

            public function writeComment(mixed $stream): bool
            {
                return true;
            }
        };
        $router = $this->router();
        foreach ($frames as $frame) {
            $control = json_decode($frame, true);
            self::assertIsArray($control);
            $router->handle(self::SESSION, null, Row::keyedByName($control));
        }

        return $views;
    }

    private function router(): SseControlRouter
    {
        return new SseControlRouter($this->runtime, new SseFrameFactory(), new SseSessionRegistry(), new SseReRunScope());
    }

    /** This worker, number 1, holds no stream. */
    private function server(?Table $sessions = null, ?Table $frames = null, SseSessionRegistry $registry = new SseSessionRegistry()): SseServer
    {
        $swoole = $this->createStub(Server::class);
        $swoole->method('getWorkerId')->willReturn(1);
        $tables = new SseWorkerTables();
        $tables->setServer($swoole);
        if ($sessions !== null && $frames !== null) {
            $tables->setTables($sessions, $frames, $frames);
        }
        $server = new SseServer();
        foreach (['workerTables' => $tables, 'redisSessionQueue' => $this->queue, 'runtime' => $this->runtime, 'sessionRegistry' => $registry] as $slot => $value) {
            (new \ReflectionProperty(SseServer::class, $slot))->setValue($server, $value);
        }

        return $server;
    }

    /** @param array<string, int> $columns name => size of a string, 0 for a number */
    private static function table(array $columns): Table
    {
        $table = new Table(64);
        foreach ($columns as $name => $size) {
            $size === 0 ? $table->column($name, Table::TYPE_INT, 8) : $table->column($name, Table::TYPE_STRING, $size);
        }
        $table->create();

        return $table;
    }
}
