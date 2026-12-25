<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Async;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Ssr\Application\Service\Async\SseWorkerTables;
use Swoole\Http\Server;
use Swoole\Table;

/**
 * tk-frames-without-redis-get-mixed-up-or-lost. Without Redis the frames for a page wait in a shared table
 * when another worker holds its stream, or when none does. A Swoole table is read in the order of its
 * keys' hashes: of two answers to one field the older could come last and stay. And a frame parked for a
 * worker was read by that worker only, also when the page's next stream was on another.
 */
#[RequiresPhpExtension('swoole')]
final class FramesInTheSharedTablesReachThePageTest extends TestCase
{
    private const SESSION = 'sse_0123456789abcdef0123456789abcdef';

    private SseWorkerTables $tables;

    protected function setUp(): void
    {
        $tables = [];
        foreach (['deliver', 'pending'] as $name) {
            $table = new Table(256);
            $table->column('session_id', Table::TYPE_STRING, 64);
            $table->column('worker_id', Table::TYPE_INT, 8);
            $table->column('payload', Table::TYPE_STRING, 64);
            $table->create();
            $tables[$name] = $table;
        }
        $sessions = new Table(8);
        $sessions->column('worker_id', Table::TYPE_INT, 8);
        $sessions->create();
        $server = $this->createStub(Server::class);
        $server->method('getWorkerId')->willReturn(1);
        $this->tables = new SseWorkerTables();
        $this->tables->setServer($server);
        $this->tables->setTables($sessions, $tables['deliver'], $tables['pending']);
    }

    #[Test]
    public function the_frames_for_the_worker_that_holds_the_stream_keep_their_order(): void
    {
        foreach (range(1, 40) as $n) {
            self::assertTrue($this->tables->queueForWorker(self::SESSION, 0, ['n' => $n]));
            self::assertTrue($this->tables->queueForWorker('sse_another', 0, ['n' => -$n]));
        }

        $rows = $this->tables->readDeliveriesFor(0, self::SESSION);
        self::assertSame(self::inOrder(1, 40), array_column($rows, 'payload'));

        // One the page has not taken stays in its place.
        foreach ($rows as $index => $row) {
            if ($index !== 20) {
                $this->tables->deleteDelivery($row['key']);
            }
        }
        $this->tables->queueForWorker(self::SESSION, 0, ['n' => 41]);
        self::assertSame(['{"n":21}', '{"n":41}'], array_column($this->tables->readDeliveriesFor(0, self::SESSION), 'payload'));
    }

    #[Test]
    public function the_frames_for_a_page_without_a_stream_keep_their_order(): void
    {
        foreach (range(1, 40) as $n) {
            self::assertTrue($this->tables->queuePending(self::SESSION, ['n' => $n]));
            self::assertTrue($this->tables->queuePending('sse_another', ['n' => -$n]));
        }

        self::assertSame(self::inOrder(1, 40), $this->tables->takeWaitingFor(self::SESSION));
        self::assertSame([], $this->tables->takeWaitingFor(self::SESSION), 'taken once');
    }

    /** The page's stream was on worker 0, and is on this one, number 1, now. */
    #[Test]
    public function the_frames_parked_for_any_worker_go_to_the_next_stream_in_their_order(): void
    {
        $this->tables->queueForWorker(self::SESSION, 0, ['n' => 1]);
        $this->tables->queuePending(self::SESSION, ['n' => 2]);
        $this->tables->queueForWorker(self::SESSION, 0, ['n' => 3]);
        $this->tables->queueForWorker(self::SESSION, 1, ['n' => 4]);
        $this->tables->queueForWorker('sse_another', 0, ['n' => 5]);

        self::assertSame(self::inOrder(1, 4), $this->tables->takeWaitingFor(self::SESSION));
        self::assertSame([[], []], [$this->tables->takeWaitingFor(self::SESSION), $this->tables->readDeliveriesFor(1, self::SESSION)], 'taken once');
        self::assertSame(['{"n":5}'], array_column($this->tables->readDeliveriesFor(0, 'sse_another'), 'payload'));
    }

    /** @return list<string> */
    private static function inOrder(int $from, int $to): array
    {
        return array_map(static fn (int $n): string => '{"n":' . $n . '}', range($from, $to));
    }
}
