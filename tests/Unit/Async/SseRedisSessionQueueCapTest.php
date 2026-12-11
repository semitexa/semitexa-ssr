<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Async;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\Redis\RedisConnectionPool;
use Semitexa\Ssr\Application\Service\Async\SseRedisPool;
use Semitexa\Ssr\Application\Service\Async\SseRedisSessionQueue;

/**
 * A session's Redis list is held to SSE_SESSION_QUEUE_MAX, the cap of the
 * worker-local queue. Every push renews its TTL, so a tab that closed while a
 * live grid kept broadcasting to it grew its list without a bound: 5000
 * pushes, 5000 frames.
 */
final class SseRedisSessionQueueCapTest extends TestCase
{
    /** @var list<string> */
    private array $warnings = [];

    private mixed $previousLogger = null;

    private string|false $previousCap = false;

    protected function setUp(): void
    {
        $this->previousCap = getenv('SSE_SESSION_QUEUE_MAX');
        putenv('SSE_SESSION_QUEUE_MAX=4');
        self::forgetWarnings();

        $this->previousLogger = (new \ReflectionProperty(StaticLoggerBridge::class, 'logger'))->getValue();
        $record = function (string $line): void {
            $this->warnings[] = $line;
        };
        StaticLoggerBridge::set(new class ($record) implements LoggerInterface {
            /** @param \Closure(string): void $record */
            public function __construct(private readonly \Closure $record)
            {
            }

            public function warning(string $message, array $context = []): void
            {
                ($this->record)($message . ' ' . json_encode($context));
            }

            public function error(string $message, array $context = []): void
            {
            }

            public function critical(string $message, array $context = []): void
            {
            }

            public function info(string $message, array $context = []): void
            {
            }

            public function notice(string $message, array $context = []): void
            {
            }

            public function debug(string $message, array $context = []): void
            {
            }
        });
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(StaticLoggerBridge::class, 'logger'))->setValue(null, $this->previousLogger);
        self::forgetWarnings();
        $this->previousCap === false ? putenv('SSE_SESSION_QUEUE_MAX') : putenv('SSE_SESSION_QUEUE_MAX=' . $this->previousCap);
    }

    #[Test]
    public function a_list_past_the_cap_keeps_the_newest_frames(): void
    {
        $lists = [];
        for ($i = 0; $i < 10; $i++) {
            self::assertTrue(self::queueOver($lists)->tryPush('sess-1', ['n' => $i]));
        }

        self::assertSame(
            ['{"n":6}', '{"n":7}', '{"n":8}', '{"n":9}'],
            $lists[SseRedisSessionQueue::key('sess-1')],
        );
    }

    #[Test]
    public function a_flush_on_disconnect_is_held_to_the_cap_too(): void
    {
        $lists = [];
        self::queueOver($lists)->push('sess-1', [['n' => 0], ['n' => 1], ['n' => 2]]);
        self::queueOver($lists)->push('sess-1', [['n' => 3], ['n' => 4], ['n' => 5]]);
        self::queueOver($lists)->pushRaw('sess-1', '{"n":6}');

        // verify:accept-test-change pushRaw now returns a refused frame to the HEAD (tk-sse-requeued-frame-goes-to-the-tail); at the cap the head is the oldest end, so the cap still holds and drops it like any oldest frame.
        self::assertSame(
            ['{"n":2}', '{"n":3}', '{"n":4}', '{"n":5}'],
            $lists[SseRedisSessionQueue::key('sess-1')],
        );
    }

    #[Test]
    public function a_refused_frame_goes_back_to_the_head_and_drains_first(): void
    {
        $lists = [];
        // Frames 1, 2, 3 queued; 1 is popped, the socket refuses it, it is requeued.
        self::queueOver($lists)->push('sess-1', [['n' => 2], ['n' => 3]]);
        self::queueOver($lists)->pushRaw('sess-1', '{"n":1}');

        self::assertSame(['{"n":1}', '{"n":2}', '{"n":3}'], $lists[SseRedisSessionQueue::key('sess-1')]);
    }

    #[Test]
    public function a_list_under_the_cap_is_left_as_it_was(): void
    {
        $lists = [];
        for ($i = 0; $i < 4; $i++) {
            self::queueOver($lists)->tryPush('sess-1', ['n' => $i]);
        }

        self::assertCount(4, $lists[SseRedisSessionQueue::key('sess-1')]);
        self::assertSame([], $this->warnings);
    }

    #[Test]
    public function the_overflow_is_logged_once_per_session(): void
    {
        $lists = [];
        for ($i = 0; $i < 20; $i++) {
            self::queueOver($lists)->tryPush('sess-1', ['n' => $i]);
            self::queueOver($lists)->tryPush('sess-2', ['n' => $i]);
        }

        self::assertCount(2, $this->warnings, implode("\n", $this->warnings));
        self::assertStringContainsString('"session":"sess-1","depth":5,"cap":4', $this->warnings[0]);
        self::assertStringContainsString('"session":"sess-2"', $this->warnings[1]);
    }

    #[Test]
    public function a_full_throttle_keeps_its_sessions_and_quiets_new_ones(): void
    {
        $recent = [];
        for ($i = 0; $i < 1024; $i++) {
            $recent["held-$i"] = time();
        }
        (new \ReflectionProperty(SseRedisSessionQueue::class, 'overflowWarnedAt'))->setValue(null, $recent);

        $lists = [];
        for ($i = 0; $i < 6; $i++) {
            self::queueOver($lists)->tryPush('new-session', ['n' => $i]);
            self::queueOver($lists)->tryPush('held-0', ['n' => $i]);
        }

        self::assertSame([], $this->warnings, 'neither the new session nor a tracked one logged');
        self::assertCount(4, $lists[SseRedisSessionQueue::key('new-session')], 'the cap holds whether it logs or not');
    }

    /** The overflow throttle is per worker, so per process here. */
    private static function forgetWarnings(): void
    {
        (new \ReflectionProperty(SseRedisSessionQueue::class, 'overflowWarnedAt'))->setValue(null, []);
    }

    /**
     * A queue over a client that keeps its lists in $lists: RPUSH and LPUSH answer the
     * new length and LTRIM takes negative indices, as Redis does.
     *
     * @param array<string, list<string>> $lists
     */
    private static function queueOver(array &$lists): SseRedisSessionQueue
    {
        $client = new class ($lists) extends Client {
            /** @param array<string, list<string>> $lists */
            public function __construct(private array &$lists)
            {
            }

            /** @param array<int, mixed> $arguments */
            public function __call($commandID, $arguments): int
            {
                $name = strtoupper($commandID);
                $key = is_string($arguments[0] ?? null) ? $arguments[0] : '';
                if ($name === 'RPUSH' || $name === 'LPUSH') {
                    $values = [];
                    foreach ((array) ($arguments[1] ?? []) as $value) {
                        $values[] = is_string($value) ? $value : '';
                    }
                    // LPUSH inserts each value at the head in turn, as Redis does.
                    $this->lists[$key] = $name === 'RPUSH'
                        ? array_merge($this->lists[$key] ?? [], $values)
                        : array_merge(array_reverse($values), $this->lists[$key] ?? []);

                    return count($this->lists[$key]);
                }
                if ($name === 'LTRIM') {
                    $start = is_int($arguments[1] ?? null) ? $arguments[1] : 0;
                    $stop = is_int($arguments[2] ?? null) ? $arguments[2] : -1;
                    $length = count($this->lists[$key] ?? []);
                    $from = $start < 0 ? max(0, $length + $start) : $start;
                    $to = $stop < 0 ? $length + $stop : $stop;
                    $this->lists[$key] = array_slice($this->lists[$key] ?? [], $from, max(0, $to - $from + 1));
                }

                return 1;
            }
        };
        $redis = new RedisConnectionPool(1, ['host' => '127.0.0.1']);
        (new \ReflectionProperty(RedisConnectionPool::class, 'cliFallback'))->setValue($redis, $client);
        $pool = new SseRedisPool();
        (new \ReflectionProperty(SseRedisPool::class, 'pool'))->setValue($pool, $redis);

        return new SseRedisSessionQueue($pool);
    }
}
