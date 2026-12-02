<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Async;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Ssr\Application\Service\Async\RedisSubscribeConnectionFactory;
use Semitexa\Ssr\Application\Service\Async\SseSessionRegistry;
use Semitexa\Ssr\Application\Service\Async\SseWakeHeartbeat;
use Semitexa\Ssr\Application\Service\Async\SseWakeSubscriber;

/**
 * tk-sse-wake-edge-paths-wait-five-seconds, path 1: a subscribe connection the
 * network dropped half-way read healthy for ever (no read timeout, no
 * keepalive), so every cross-worker frame waited for the 5 s safety poll. A
 * PING goes out every 15 s; one not answered within 10 s drops the connection.
 */
final class SseWakeHeartbeatTest extends TestCase
{
    #[Test]
    public function a_healthy_subscription_is_pinged_once_an_interval_and_kept_while_it_answers(): void
    {
        $beat = new SseWakeHeartbeat();
        $beat->started(100.0);

        self::assertSame(SseWakeHeartbeat::NOTHING, $beat->tick(114.9, true), 'not before the interval');
        self::assertSame(SseWakeHeartbeat::PING, $beat->tick(115.0, true));
        self::assertSame(SseWakeHeartbeat::NOTHING, $beat->tick(116.0, true), 'one PING at a time');
        $beat->answered();
        self::assertSame(SseWakeHeartbeat::NOTHING, $beat->tick(129.0, true), 'answered: no drop, and the next PING is an interval after the last');
        self::assertSame(SseWakeHeartbeat::PING, $beat->tick(130.0, true));
    }

    #[Test]
    public function a_ping_not_answered_in_time_drops_the_connection(): void
    {
        $beat = new SseWakeHeartbeat();
        $beat->started(0.0);
        self::assertSame(SseWakeHeartbeat::PING, $beat->tick(15.0, true));

        self::assertSame(SseWakeHeartbeat::NOTHING, $beat->tick(24.9, true), 'not before the timeout');
        self::assertSame(SseWakeHeartbeat::DROP, $beat->tick(25.0, true));
        self::assertSame(SseWakeHeartbeat::NOTHING, $beat->tick(25.2, true), 'dropped once; the next subscription starts the clock again');
    }

    #[Test]
    public function an_unhealthy_subscription_is_never_pinged_and_a_late_pong_saves_nothing_after_it(): void
    {
        $beat = new SseWakeHeartbeat();
        $beat->started(0.0);
        self::assertSame(SseWakeHeartbeat::PING, $beat->tick(15.0, true));
        self::assertSame(SseWakeHeartbeat::NOTHING, $beat->tick(40.0, false), 'reconnecting: no PING, no drop');
        self::assertSame(SseWakeHeartbeat::NOTHING, $beat->tick(41.0, true), 'healthy again: the clock starts here');
        self::assertSame(SseWakeHeartbeat::NOTHING, $beat->tick(55.9, true));
        self::assertSame(SseWakeHeartbeat::PING, $beat->tick(56.0, true));
    }

    #[Test]
    public function the_subscriber_drops_a_silent_subscription_and_wakes_its_loops(): void
    {
        $registry = new SseSessionRegistry();
        $subscriber = new SseWakeSubscriber($registry, new RedisSubscribeConnectionFactory(['scheme' => 'tcp', 'host' => '127.0.0.1', 'port' => 1, 'password' => '']));
        $registry->open('sess-1', new \stdClass(), '', '');
        $subscriber->onSubscribed();
        $registry->takeRedisDirty('sess-1');

        self::assertSame(SseWakeHeartbeat::NOTHING, $subscriber->beat(1000.0), 'the first tick starts the clock');
        self::assertSame(SseWakeHeartbeat::PING, $subscriber->beat(1015.0));
        self::assertTrue($subscriber->isHealthy(), 'a PING in flight is no verdict');
        self::assertSame(SseWakeHeartbeat::DROP, $subscriber->beat(1025.0));

        self::assertFalse($subscriber->isHealthy(), 'the loops go back on their own tick at once');
        self::assertTrue($registry->takeRedisDirty('sess-1'), 'a loop parked on "healthy" is woken to read it');
        self::assertFalse($subscriber->isStopping(), 'a drop is no teardown: the loop reconnects');
    }

    #[Test]
    public function a_stopping_subscriber_is_never_pinged(): void
    {
        $registry = new SseSessionRegistry();
        $subscriber = new SseWakeSubscriber($registry, new RedisSubscribeConnectionFactory(['scheme' => 'tcp', 'host' => '127.0.0.1', 'port' => 1, 'password' => '']));
        $subscriber->onSubscribed();
        $subscriber->beat(0.0);
        $subscriber->stop();

        self::assertSame(SseWakeHeartbeat::NOTHING, $subscriber->beat(15.0));
        self::assertSame(SseWakeHeartbeat::NOTHING, $subscriber->beat(30.0));
    }
}
