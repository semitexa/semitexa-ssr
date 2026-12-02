<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Async;

/**
 * When the wake subscription is asked whether it is still alive, and when its
 * silence means it is not.
 *
 * The subscribe connection reads with no timeout and no keepalive, so one the
 * network dropped half-way (Redis restarted behind a proxy, a NAT that forgot
 * it) looks healthy for ever: every cross-worker frame then waits for the 5 s
 * safety poll instead of its wake (tk-sse-wake-edge-paths-wait-five-seconds).
 * While the subscription reads healthy, a PING goes out every
 * {@see self::INTERVAL_SECONDS}; a PONG that has not come back within
 * {@see self::TIMEOUT_SECONDS} drops the connection, and the subscribe loop
 * reconnects as after any drop.
 *
 * State only, on the caller's clock: {@see SseWakeSubscriber} sends the PING
 * and drops the connection.
 */
final class SseWakeHeartbeat
{
    public const INTERVAL_SECONDS = 15.0;

    public const TIMEOUT_SECONDS = 10.0;

    public const PING = 'ping';

    public const DROP = 'drop';

    public const NOTHING = 'nothing';

    /** When the last PING went out; null while the subscription is not healthy. */
    private ?float $pingedAt = null;

    /** When the unanswered PING went out; null when every PING was answered. */
    private ?float $awaitingSince = null;

    /**
     * The subscription was confirmed: the first PING is one interval away.
     */
    public function started(float $now): void
    {
        $this->pingedAt = $now;
        $this->awaitingSince = null;
    }

    /** A PONG arrived: the connection answers. */
    public function answered(): void
    {
        $this->awaitingSince = null;
    }

    /**
     * What to do on this tick: send a PING, drop the connection, or nothing.
     * An unhealthy subscription is never pinged (the loop is reconnecting).
     *
     * @return self::PING|self::DROP|self::NOTHING
     */
    public function tick(float $now, bool $healthy): string
    {
        if (!$healthy) {
            $this->pingedAt = null;
            $this->awaitingSince = null;

            return self::NOTHING;
        }
        if ($this->pingedAt === null) {
            $this->started($now);

            return self::NOTHING;
        }
        if ($this->awaitingSince !== null) {
            if ($now - $this->awaitingSince < self::TIMEOUT_SECONDS) {
                return self::NOTHING;
            }
            $this->pingedAt = null;
            $this->awaitingSince = null;

            return self::DROP;
        }
        if ($now - $this->pingedAt < self::INTERVAL_SECONDS) {
            return self::NOTHING;
        }
        $this->pingedAt = $now;
        $this->awaitingSince = $now;

        return self::PING;
    }
}
