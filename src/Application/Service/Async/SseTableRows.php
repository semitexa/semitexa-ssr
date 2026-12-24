<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Async;

use Semitexa\Core\Environment;

/**
 * How many rows the shared tables of live streams get.
 *
 * A row costs memory before anything is in it: creating a table writes the head of every row, so one
 * wider than a page holds a page of 4 KB from the start, whatever its columns are. Four tables of
 * 8192 rows held 150 MB in a server nobody had visited yet, more than a small container has
 * (idea-swoole-tables-preallocate-220mb-shm).
 *
 * SWOOLE_SSE_DELIVER_TABLE_SIZE, when set, is the size of all of them, as it always was.
 */
final readonly class SseTableRows
{
    private const int MOST = 8192;

    private const int LEAST = 256;

    /** A lone worker hands frames over in its own memory; here they only wait for a session to connect. */
    private const int ONE_WORKER_BESIDE_REDIS = 512;

    /** Grids, widgets and views one connection may subscribe to, on average over all of them. */
    private const int STREAMS_PER_CONNECTION = 5;

    /** Swoole refuses a new key once about seven rows of ten are taken. */
    private const float USABLE = 0.65;

    private function __construct(
        /** Frames on their way to another worker, or waiting for a session to connect. */
        public int $frames,
        /** Live subscriptions of all open connections. */
        public int $streams,
    ) {}

    public static function fromEnvironment(Environment $environment): self
    {
        if (trim((string) Environment::getEnvValue('SWOOLE_SSE_DELIVER_TABLE_SIZE', '')) !== '') {
            return new self($environment->swooleSseDeliverTableSize, $environment->swooleSseDeliverTableSize);
        }
        $workers = max(1, $environment->swooleWorkerNum);
        $connections = $workers * SseEnv::parse(
            (string) Environment::getEnvValue('SSE_MAX_CONN_GLOBAL', ''),
            SseConnectionLimiter::DEFAULT_MAX_CONN_GLOBAL,
        );

        $streams = max(self::LEAST, min(self::MOST, (int) ceil($connections * self::STREAMS_PER_CONNECTION / self::USABLE)));

        return new self(match (true) {
            trim((string) Environment::getEnvValue('REDIS_HOST', '')) === '' => self::MOST,
            $workers === 1 => self::ONE_WORKER_BESIDE_REDIS,
            // While Redis refuses frames, one change may send a re-run to every open stream at once.
            default => max(self::ONE_WORKER_BESIDE_REDIS, $streams),
        }, $streams);
    }
}
