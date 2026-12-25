<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Async;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Ssr\Application\Service\Async\SseServer;
use Semitexa\Ssr\Application\Service\Async\SseSessionRegistry;
use Semitexa\Ssr\Application\Service\Async\SseWorkerTables;
use Semitexa\Ssr\Domain\Contract\SseSessionQueueInterface;
use Swoole\Http\Server;
use Swoole\Table;

/**
 * A full Swoole table refuses set(); queueForWorker() and queuePending()
 * ignored that and said the frame was queued, so deliver() stopped there and
 * the frame was gone, with nothing logged (idea-sse-deliver-table-full-drops-a-frame).
 * A refused row now answers false, and deliver() falls through to the next
 * place a frame can wait.
 */
#[RequiresPhpExtension('swoole')]
final class SseWorkerTablesFullTableTest extends TestCase
{
    #[Test]
    public function a_frame_the_full_deliver_table_refuses_is_not_reported_queued(): void
    {
        $deliver = self::table(['session_id' => 32, 'worker_id' => 0, 'payload' => 64]);
        $tables = $this->tables($deliver, null);

        $queued = 0;
        while ($tables->queueForWorker('sse_' . $queued, 0, ['n' => $queued]) && $queued < 10_000) {
            $queued++;
        }
        self::assertGreaterThan(0, $queued, 'the table took frames until it was full');
        self::assertLessThan(10_000, $queued, 'a full table refused one');

        // Every frame reported queued is in the table: none was dropped while saying yes.
        $frames = 0;
        foreach ($deliver as $key => $row) {
            $frames += is_string($key) && str_starts_with($key, 'd_') ? 1 : 0;
        }
        self::assertSame($queued, $frames);
    }

    /**
     * Fable's review: the signal row lives in the same table. A frame that
     * took the last slot left no room for its worker's signal row, so the
     * frame was parked, reported queued, and never read.
     */
    #[Test]
    public function a_frame_reported_queued_always_moved_its_workers_signal(): void
    {
        $deliver = self::table(['session_id' => 32, 'worker_id' => 0, 'payload' => 64]);
        $sender = $this->tables($deliver, null, 1);
        $target = $this->tables($deliver, null, 5);
        $filled = 0;
        while ($sender->queueForWorker('sse_' . $filled, 0, ['n' => $filled]) && $filled < 10_000) {
            $filled++;
        }
        self::assertLessThan(10_000, $filled, 'the table is full');

        $accepted = 0;
        for ($i = 0; $i < 20; $i++) {
            // One slot freed: a frame for a worker that has no signal row yet.
            foreach ($deliver as $key => $row) {
                if (is_string($key) && str_starts_with($key, 'd_') && is_array($row) && ($row['worker_id'] ?? null) === 0) {
                    $deliver->del($key);
                    break;
                }
            }
            $accepted += $sender->queueForWorker('sse_late_' . $i, 5, ['n' => $i]) ? 1 : 0;
        }

        self::assertGreaterThan(0, $accepted, 'freed slots took frames');
        self::assertSame($accepted, $target->deliverySignal(), 'every accepted frame moved the signal its worker reads');
    }

    #[Test]
    public function a_frame_the_full_pending_table_refuses_is_not_reported_queued(): void
    {
        $pending = self::table(['session_id' => 32, 'payload' => 64]);
        $tables = $this->tables(self::table(['session_id' => 32, 'worker_id' => 0, 'payload' => 64]), $pending);

        $queued = 0;
        while ($tables->queuePending('sse_' . $queued, ['n' => $queued]) && $queued < 10_000) {
            $queued++;
        }
        self::assertGreaterThan(0, $queued);
        self::assertLessThan(10_000, $queued, 'a full table refused one');
        self::assertSame($queued, $pending->count());
    }

    /** Sessions that never came back kept their frames, and a table they had filled refused everyone until a restart. */
    #[Test]
    public function a_full_pending_table_drops_the_frames_nobody_came_for(): void
    {
        $pending = self::table(['session_id' => 32, 'payload' => 64]);
        $recent = 'p_' . sprintf('%08x', time() - 60) . '00000.1';
        self::assertTrue($pending->set($recent, ['session_id' => 'sse_soon', 'payload' => '{"n":1}']));
        // Swoole refuses one key and still takes the next, so the table is full only once hundreds were tried.
        $stored = 0;
        for ($i = 0; $i < 5_000; $i++) {
            $stored += (int) @$pending->set('p_' . sprintf('%08x', time() - 3600) . sprintf('%05x', $i) . '.1', ['session_id' => 'sse_gone', 'payload' => '{}']);
        }
        self::assertGreaterThan(20, $stored);
        self::assertSame($stored + 1, $pending->count());
        $tables = $this->tables(self::table(['session_id' => 32, 'worker_id' => 0, 'payload' => 64]), $pending);

        self::assertTrue($tables->queuePending('sse_new', ['n' => 2]));
        self::assertFalse($tables->pendingWasFull());
        self::assertSame([], $tables->takeWaitingFor('sse_gone'));
        self::assertSame(['{"n":1}'], $tables->takeWaitingFor('sse_soon'), 'a session may still come for this one');
        self::assertSame(['{"n":2}'], $tables->takeWaitingFor('sse_new'));
    }

    /** The same in the other table: a frame for a page that was closed before its worker read it. */
    #[Test]
    public function a_full_deliver_table_drops_the_frames_nobody_read(): void
    {
        $deliver = self::table(['session_id' => 32, 'worker_id' => 0, 'payload' => 64]);
        $sender = $this->tables($deliver, null, 1);
        $target = $this->tables($deliver, null, 0);
        self::assertTrue($sender->queueForWorker('sse_soon', 0, ['n' => 1]));
        $stored = 0;
        for ($i = 0; $i < 5_000; $i++) {
            $stored += (int) @$deliver->set('d_' . sprintf('%08x', time() - 3600) . sprintf('%05x', $i) . '.1', ['session_id' => 'sse_gone', 'worker_id' => 0, 'payload' => '{}']);
        }
        self::assertGreaterThan(20, $stored);
        self::assertSame($stored + 2, $deliver->count(), 'full, with the one frame and the signal row');

        self::assertTrue($sender->queueForWorker('sse_new', 0, ['n' => 2]));
        self::assertSame([], $target->readDeliveriesFor(0, 'sse_gone'));
        self::assertSame(['{"n":1}'], array_column($target->readDeliveriesFor(0, 'sse_soon'), 'payload'), 'this one may still be read');
        self::assertSame(['{"n":2}'], array_column($target->readDeliveriesFor(0, 'sse_new'), 'payload'));
        self::assertSame(2, $target->deliverySignal(), 'the signal row is no frame');
    }

    /**
     * CodeRabbit, ssr#223: a frame the full pending table refused went to the
     * session's buffer, which a reconnect replays before the pending rows, so
     * it arrived ahead of older frames. deliver() drops a frame refused for
     * want of room instead.
     */
    #[Test]
    public function deliver_buffers_no_frame_the_full_pending_table_refused(): void
    {
        $pending = self::table(['session_id' => 32, 'payload' => 64]);
        [$server, $registry] = $this->serverWithPending($pending);

        for ($i = 0; $i < 200; $i++) {
            $server->deliver('sse_gone', ['n' => $i]);
        }

        self::assertGreaterThan(0, $pending->count(), 'the pending table took frames');
        self::assertLessThan(200, $pending->count(), 'and was full before the last');
        self::assertSame([], $registry->buffered('sse_gone'), 'no newer frame waits in the buffer to overtake them');
    }

    /**
     * CodeRabbit, ssr#223: a frame JSON cannot write (a NAN) is no full
     * table. It still goes to the buffer, whose replay drops the bad key and
     * keeps the rest, as before.
     */
    #[Test]
    public function deliver_still_buffers_a_frame_the_pending_table_cannot_encode(): void
    {
        $pending = self::table(['session_id' => 32, 'payload' => 64]);
        [$server, $registry] = $this->serverWithPending($pending);

        $server->deliver('sse_gone', ['_type' => NAN, 'n' => 1]);

        self::assertSame(0, $pending->count());
        self::assertCount(1, $registry->buffered('sse_gone'), 'buffered, not dropped');
    }

    /** @return array{SseServer, SseSessionRegistry} a server whose Redis refuses every frame, over this pending table */
    private function serverWithPending(Table $pending): array
    {
        $tables = new SseWorkerTables();
        $tables->setTables(self::table(['worker_id' => 0, 'connection' => 16, 'opened_seq' => 0]), self::table(['session_id' => 32, 'worker_id' => 0, 'payload' => 64]), $pending);
        $redis = self::createStub(SseSessionQueueInterface::class);
        $redis->method('tryPush')->willReturn(false);
        $registry = new SseSessionRegistry();
        $server = new SseServer();
        (new \ReflectionProperty(SseServer::class, 'workerTables'))->setValue($server, $tables);
        (new \ReflectionProperty(SseServer::class, 'redisSessionQueue'))->setValue($server, $redis);
        (new \ReflectionProperty(SseServer::class, 'sessionRegistry'))->setValue($server, $registry);

        return [$server, $registry];
    }

    /** @param array<string, int> $columns a size, or 0 for an int column */
    private static function table(array $columns): Table
    {
        $table = new Table(8);
        foreach ($columns as $name => $size) {
            $size === 0 ? $table->column($name, Table::TYPE_INT, 8) : $table->column($name, Table::TYPE_STRING, $size);
        }
        $table->create();

        return $table;
    }

    private function tables(Table $deliver, ?Table $pending, int $workerId = 1): SseWorkerTables
    {
        $sessions = self::table(['worker_id' => 0, 'connection' => 16, 'opened_seq' => 0]);
        $tables = new SseWorkerTables();
        $tables->setTables($sessions, $deliver, $pending);
        $server = $this->createStub(Server::class);
        $server->method('getWorkerId')->willReturn($workerId);
        $tables->setServer($server);

        return $tables;
    }
}
