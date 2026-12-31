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
 *
 * Against a real Redis: a frame, its mark and its wake are written by a script,
 * and what a script does is Redis's to say.
 */
final class SseRedisSessionQueueCapTest extends TestCase
{
    /** @var list<string> */
    private array $warnings = [];

    /** @var list<string> */
    private array $errors = [];

    private mixed $previousLogger = null;

    private string|false $previousCap = false;

    /** @var array{host: string, port: int, password?: string} */
    private array $server;

    private Client $redis;

    private string $run;

    /** @var list<string> */
    private array $sessions = [];

    protected function setUp(): void
    {
        $password = getenv('REDIS_PASSWORD');
        $this->server = ['host' => getenv('REDIS_HOST') ?: '127.0.0.1', 'port' => (int) (getenv('REDIS_PORT') ?: 6379)]
            + (in_array($password, [false, ''], true) ? [] : ['password' => $password]);
        $this->redis = new Client($this->server);
        $this->run = bin2hex(random_bytes(6));

        $this->previousCap = getenv('SSE_SESSION_QUEUE_MAX');
        putenv('SSE_SESSION_QUEUE_MAX=4');
        self::forgetWarnings();

        $this->previousLogger = (new \ReflectionProperty(StaticLoggerBridge::class, 'logger'))->getValue();
        $record = function (string $line): void {
            $this->warnings[] = $line;
        };
        $recordError = function (string $line): void {
            $this->errors[] = $line;
        };
        StaticLoggerBridge::set(new class ($record, $recordError) implements LoggerInterface {
            /**
             * @param \Closure(string): void $record
             * @param \Closure(string): void $recordError
             */
            public function __construct(private readonly \Closure $record, private readonly \Closure $recordError)
            {
            }

            public function warning(string $message, array $context = []): void
            {
                ($this->record)($message . ' ' . json_encode($context));
            }

            public function error(string $message, array $context = []): void
            {
                ($this->recordError)($message . ' ' . json_encode($context));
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
        try {
            foreach ($this->sessions as $session) {
                $this->redis->del([SseRedisSessionQueue::key($session)]);
            }
            $this->queue()->clearPending($this->sessions);
            $this->redis->disconnect();
        } finally {
            (new \ReflectionProperty(StaticLoggerBridge::class, 'logger'))->setValue(null, $this->previousLogger);
            self::forgetWarnings();
            $this->previousCap === false ? putenv('SSE_SESSION_QUEUE_MAX') : putenv('SSE_SESSION_QUEUE_MAX=' . $this->previousCap);
        }
    }

    /** The order is the guarantee: a sweep that takes the mark finds the frame, and the wake comes last. */
    #[Test]
    public function the_frame_is_written_before_its_mark_and_the_mark_before_the_wake(): void
    {
        $session = $this->session('sess');
        $list = SseRedisSessionQueue::key($session);
        $socket = $this->monitor();

        $commands = [];
        $woken = null;
        try {
            self::assertTrue($this->queue()->tryPush(' ' . $session . ' ', ['n' => 1]));

            $until = microtime(true) + 10.0;
            while (microtime(true) < $until && ($line = fgets($socket)) !== false) {
                // 1767200000.123456 [0 lua] "RPUSH" "semitexa_sse_queue:…" "…"
                if (!str_contains($line, ' lua] ') || preg_match('/ "([A-Z]+)" "([^"]+)" "([^"]*)"/i', $line, $m) !== 1) {
                    continue;
                }
                if ($commands === [] && $m[2] !== $list) {
                    continue; // another script's: this one's commands come in one piece, its list first
                }
                $commands[] = strtoupper($m[1]) . ' ' . ($m[2] === $list ? 'the list' : preg_replace('/\d+$/', '', $m[2]));
                if (strtoupper($m[1]) === 'PUBLISH') {
                    $woken = $m[3];
                    break;
                }
            }
        } finally {
            fclose($socket);
        }
        self::assertSame(
            ['RPUSH the list', 'EXPIRE the list', 'SADD semitexa_sse_pending:', 'EXPIRE semitexa_sse_pending:', 'PUBLISH semitexa_sse_wake'],
            $commands,
        );
        self::assertSame($session, $woken);
        self::assertSame([], $this->errors);
        self::assertSame(['{"n":1}'], $this->waiting($session));
        self::assertGreaterThan(7000, $this->redis->ttl(SseRedisSessionQueue::key($session)));
        self::assertContains($session, $this->queue()->pendingSessions() ?? []);
    }

    /** The frame is in the list: reported as failed, it would go down the fallback path too, and reach the page twice. */
    #[Test]
    public function a_wake_redis_refuses_does_not_fail_the_push(): void
    {
        $session = $this->session('sess');
        $user = 'semitexa-test-' . $this->run;
        $this->redis->executeRaw(['ACL', 'SETUSER', $user, 'on', '>' . $this->run, '~*', '&*', '+@all', '-publish']);
        try {
            $as = ['username' => $user, 'password' => $this->run] + $this->server;
            $error = false;
            (new Client($as))->executeRaw(['PUBLISH', 'x', 'y'], $error);
            self::assertTrue($error, 'this user may not publish');

            self::assertTrue($this->queue(new Client($as))->tryPush($session, ['n' => 1]));
        } finally {
            $this->redis->executeRaw(['ACL', 'DELUSER', $user]);
        }
        self::assertSame(['{"n":1}'], $this->waiting($session));
        self::assertContains($session, $this->queue()->pendingSessions() ?? []);
        self::assertCount(1, $this->errors);
        self::assertStringContainsString('Redis SSE wake publish failed', $this->errors[0]);
        self::assertStringContainsString($session, $this->errors[0]);
    }

    #[Test]
    public function a_list_past_the_cap_keeps_the_newest_frames(): void
    {
        $session = $this->session('sess-1');
        for ($i = 0; $i < 10; $i++) {
            self::assertTrue($this->queue()->tryPush($session, ['n' => $i]));
        }

        self::assertSame(
            ['{"n":6}', '{"n":7}', '{"n":8}', '{"n":9}'],
            $this->waiting($session),
        );
    }

    #[Test]
    public function a_flush_on_disconnect_is_held_to_the_cap_too(): void
    {
        $session = $this->session('sess-1');
        $this->queue()->push($session, [['n' => 0], ['n' => 1], ['n' => 2]]);
        $this->queue()->push($session, [['n' => 3], ['n' => 4], ['n' => 5]]);
        $this->queue()->pushRaw($session, '{"n":6}');

        // verify:accept-test-change pushRaw now returns a refused frame to the HEAD (tk-sse-requeued-frame-goes-to-the-tail); at the cap the head is the oldest end, so the cap still holds and drops it like any oldest frame.
        self::assertSame(
            ['{"n":2}', '{"n":3}', '{"n":4}', '{"n":5}'],
            $this->waiting($session),
        );
    }

    #[Test]
    public function a_refused_frame_goes_back_to_the_head_and_drains_first(): void
    {
        $session = $this->session('sess-1');
        // Frames 1, 2, 3 queued; 1 is popped, the socket refuses it, it is requeued.
        $this->queue()->push($session, [['n' => 2], ['n' => 3]]);
        $this->queue()->pushRaw($session, '{"n":1}');

        self::assertSame(['{"n":1}', '{"n":2}', '{"n":3}'], $this->waiting($session));
    }

    #[Test]
    public function a_list_under_the_cap_is_left_as_it_was(): void
    {
        $session = $this->session('sess-1');
        for ($i = 0; $i < 4; $i++) {
            $this->queue()->tryPush($session, ['n' => $i]);
        }

        self::assertCount(4, $this->waiting($session));
        self::assertSame([], $this->warnings);
    }

    #[Test]
    public function the_overflow_is_logged_once_per_session(): void
    {
        $one = $this->session('sess-1');
        $two = $this->session('sess-2');
        for ($i = 0; $i < 20; $i++) {
            $this->queue()->tryPush($one, ['n' => $i]);
            $this->queue()->tryPush($two, ['n' => $i]);
        }

        self::assertCount(2, $this->warnings, implode("\n", $this->warnings));
        self::assertStringContainsString('"session":"' . $one . '","depth":5,"cap":4', $this->warnings[0]);
        self::assertStringContainsString('"session":"' . $two . '"', $this->warnings[1]);
    }

    #[Test]
    public function a_full_throttle_keeps_its_sessions_and_quiets_new_ones(): void
    {
        $new = $this->session('new-session');
        $recent = [];
        $held = $this->session('held');
        $recent[$held] = time();
        for ($i = 1; $i < 1024; $i++) {
            $recent["held-$i"] = time();
        }
        (new \ReflectionProperty(SseRedisSessionQueue::class, 'overflowWarnedAt'))->setValue(null, $recent);

        for ($i = 0; $i < 6; $i++) {
            $this->queue()->tryPush($new, ['n' => $i]);
            $this->queue()->tryPush($held, ['n' => $i]);
        }

        self::assertSame([], $this->warnings, 'neither the new session nor a tracked one logged');
        self::assertCount(4, $this->waiting($new), 'the cap holds whether it logs or not');
    }

    /** The overflow throttle is per worker, so per process here. */
    private static function forgetWarnings(): void
    {
        (new \ReflectionProperty(SseRedisSessionQueue::class, 'overflowWarnedAt'))->setValue(null, []);
    }

    private function queue(?Client $client = null): SseRedisSessionQueue
    {
        $redis = new RedisConnectionPool(1, $this->server);
        // Outside a coroutine the pool hands out this one client.
        (new \ReflectionProperty(RedisConnectionPool::class, 'cliFallback'))->setValue($redis, $client ?? $this->redis);
        $pool = new SseRedisPool();
        (new \ReflectionProperty(SseRedisPool::class, 'pool'))->setValue($pool, $redis);

        return new SseRedisSessionQueue($pool);
    }

    /** @return list<string> */
    private function waiting(string $session): array
    {
        return array_values(array_map(strval(...), $this->redis->lrange(SseRedisSessionQueue::key($session), 0, -1)));
    }

    /** @return resource Redis tells it every command it runs, a script's too */
    private function monitor(): mixed
    {
        $socket = fsockopen($this->server['host'], $this->server['port'], timeout: 2.0);
        self::assertIsResource($socket);
        stream_set_timeout($socket, 5);
        if (isset($this->server['password'])) {
            fwrite($socket, "AUTH {$this->server['password']}\r\n");
            self::assertSame("+OK\r\n", fgets($socket));
        }
        fwrite($socket, "MONITOR\r\n");
        self::assertSame("+OK\r\n", fgets($socket));

        return $socket;
    }

    /** Named for this run alone: the Redis is the workspace's. */
    private function session(string $name): string
    {
        return $this->sessions[] = $name . '-' . $this->run;
    }
}
