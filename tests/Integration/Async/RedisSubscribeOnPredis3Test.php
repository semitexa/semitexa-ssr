<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Integration\Async;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Predis\Connection\Resource\Stream;
use Predis\Connection\StreamConnection;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\Redis\RedisConnectionFactory;
use Semitexa\Ssr\Application\Service\Async\RedisSubscribeConnectionFactory;
use Semitexa\Ssr\Application\Service\Async\SseRedisSessionQueue;
use Semitexa\Ssr\Application\Service\Async\SseSessionRegistry;
use Semitexa\Ssr\Application\Service\Async\SseWakeSubscriber;

/**
 * tk-predis-3-security-advisories: on Predis 3 the Predis 2 way to subscribe,
 * `pubSubLoop(['subscribe' => [...]])`, throws a TypeError before anything is
 * sent. Both standing subscribers used it; every unit test of them stood in for
 * Predis, so the whole suite stayed green while no live push could arrive.
 *
 * Against a real Redis, because the question is what the library does.
 */
final class RedisSubscribeOnPredis3Test extends TestCase
{
    /** @var array{scheme: string, host: string, port: int, password: string} */
    private array $config;

    protected function setUp(): void
    {
        $host = getenv('REDIS_HOST') ?: '';
        $port = (int) (getenv('REDIS_PORT') ?: 6379);
        $socket = $host === '' ? false : @fsockopen($host, $port, $errno, $errstr, 0.5);
        // Not skipped: the subscribers were broken for exactly as long as nothing asked a real Redis.
        self::assertIsResource($socket, 'needs the Redis that REDIS_HOST names: this gate must not pass unchecked');
        fclose($socket);

        // Strictly false: `?:` would turn the password "0" into no password.
        $password = getenv('REDIS_PASSWORD');
        $this->config = ['scheme' => 'tcp', 'host' => $host, 'port' => $port, 'password' => $password === false ? '' : $password];
    }

    #[Test]
    #[RunInSeparateProcess]
    public function a_dedicated_connection_subscribes_to_several_channels_and_reads_what_is_published(): void
    {
        // The connect handshake (HELLO) already reads with the subscriber's
        // timeout of -1: a Redis that accepts TCP and never answers would hang
        // the test before any socket timeout could be set. The alarm ends this
        // separate process instead, which PHPUnit reports as a failure.
        pcntl_alarm(30);
        $factory = new RedisSubscribeConnectionFactory($this->config);
        $one = 'semitexa-test-sub-' . bin2hex(random_bytes(4));
        $two = 'semitexa-test-sub-' . bin2hex(random_bytes(4));

        $connection = $factory->create();
        // The subscriber parks its read forever (read_write_timeout -1); this test may not.
        // Predis 3 wraps the socket in a PSR-7 Stream with no timeout setter; read its handle.
        $node = $connection->getConnection();
        self::assertInstanceOf(StreamConnection::class, $node);
        $socket = (new \ReflectionProperty(Stream::class, 'stream'))->getValue($node->getResource());
        self::assertIsResource($socket);
        self::assertTrue(stream_set_timeout($socket, 5));
        $pubsub = $factory->subscribe($connection, [$one, $two]);
        try {
            self::assertSame(['subscribe', $one], $this->next($pubsub, ['kind', 'channel']));
            self::assertSame(['subscribe', $two], $this->next($pubsub, ['kind', 'channel']));

            $this->publisher()->publish($two, 'changed');
            self::assertSame(['message', $two, 'changed'], $this->next($pubsub, ['kind', 'channel', 'payload']));

            // The wake subscriber's heartbeat: a PING on the subscribed connection comes back in the loop.
            $pubsub->ping('semitexa-sse-wake');
            self::assertSame(['pong', 'semitexa-sse-wake'], $this->next($pubsub, ['kind', 'payload']));
        } finally {
            $pubsub->stop(true);
            pcntl_alarm(0);
        }
    }

    #[Test]
    public function a_subscription_without_a_channel_is_refused_before_redis_is_asked(): void
    {
        $factory = new RedisSubscribeConnectionFactory($this->config);

        $this->expectException(\InvalidArgumentException::class);
        $factory->subscribe($factory->create(), []);
    }

    /**
     * The real loop, in a coroutine as a worker runs it: it confirms its
     * subscription, hears a wake another connection published, and ends when
     * stop() closes the connection under its parked read, with nothing to report:
     * the socket closed twice used to end it as "loop crashed".
     */
    #[Test]
    #[RunInSeparateProcess]
    public function the_wake_loop_subscribes_hears_a_wake_and_stops(): void
    {
        $healthy = false;
        $woken = false;
        $stopped = false;
        $sessionId = 'sse-wake-' . bin2hex(random_bytes(4));
        $log = new class implements LoggerInterface {
            /** @var list<string> */
            public array $lines = [];
            public function error(string $message, array $context = []): void { $this->lines[] = 'error: ' . $message; }
            public function critical(string $message, array $context = []): void { $this->lines[] = 'critical: ' . $message; }
            public function warning(string $message, array $context = []): void { $this->lines[] = 'warning: ' . $message; }
            public function info(string $message, array $context = []): void {}
            public function notice(string $message, array $context = []): void {}
            public function debug(string $message, array $context = []): void {}
        };
        StaticLoggerBridge::set($log); // this process is the test's own

        \Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
        \Swoole\Coroutine\run(function () use (&$healthy, &$woken, &$stopped, $sessionId): void {
            $registry = new SseSessionRegistry();
            $registry->open($sessionId, new \stdClass(), 'tenant', '');
            $subscriber = new SseWakeSubscriber($registry, new RedisSubscribeConnectionFactory($this->config));
            try {
                $subscriber->ensureRunning();
                $healthy = $this->within(3.0, static fn (): bool => $subscriber->isHealthy());
                // A session opens marked, and the confirmed subscription marks it again: start clean.
                $registry->takeRedisDirty($sessionId);

                $this->publisher()->publish(SseRedisSessionQueue::WAKE_CHANNEL, $sessionId);
                $woken = $this->within(3.0, static fn (): bool => $registry->takeRedisDirty($sessionId));
            } finally {
                $subscriber->stop();
                $stopped = $this->within(3.0, static fn (): bool => !$subscriber->isRunning());
            }
        });

        self::assertTrue($healthy, 'the subscription was confirmed');
        self::assertTrue($woken, 'a wake published by another connection reached the session');
        self::assertTrue($stopped, 'stop() ended the loop');
        self::assertSame([], $log->lines);
    }

    /**
     * @param list<string> $fields
     * @return list<mixed>
     */
    private function next(\Iterator $pubsub, array $fields): array
    {
        self::assertTrue($pubsub->valid(), 'the consumer is subscribed');
        $message = $pubsub->current();
        self::assertIsObject($message);

        return array_map(static fn (string $field): mixed => $message->{$field} ?? null, $fields);
    }

    /** @param \Closure(): bool $holds */
    private function within(float $seconds, \Closure $holds): bool
    {
        $until = microtime(true) + $seconds;
        while (microtime(true) < $until) {
            if ($holds()) {
                return true;
            }
            \Swoole\Coroutine::sleep(0.02);
        }

        return $holds();
    }

    private function publisher(): Client
    {
        return new Client([
            'host' => $this->config['host'],
            'port' => $this->config['port'],
            'password' => $this->config['password'] !== '' ? $this->config['password'] : null,
            'timeout' => 5,
            'read_write_timeout' => 5,
        ], ['connections' => new RedisConnectionFactory()]);
    }
}
