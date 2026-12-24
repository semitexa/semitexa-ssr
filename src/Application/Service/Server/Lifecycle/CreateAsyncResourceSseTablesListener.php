<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Server\Lifecycle;

use Semitexa\Core\Attribute\AsServerLifecycleListener;
use Semitexa\Core\Server\Lifecycle\ServerLifecycleContext;
use Semitexa\Core\Server\Lifecycle\ServerLifecycleListenerInterface;
use Semitexa\Core\Server\Lifecycle\ServerLifecyclePhase;
use Semitexa\Ssr\Application\Service\Async\SseConnectionGauge;
use Semitexa\Ssr\Application\Service\Async\SseOrder;
use Semitexa\Ssr\Application\Service\Async\SseTableRows;
use Swoole\Atomic\Long;
use Swoole\Lock;
use Swoole\Table;

#[AsServerLifecycleListener(
    phase: ServerLifecyclePhase::PreStart->value,
    priority: -10,
    requiresContainer: false,
)]
final class CreateAsyncResourceSseTablesListener implements ServerLifecycleListenerInterface
{
    private const TABLE_COLUMN_INT_SIZE = 4;
    private const TABLE_COLUMN_SESSION_ID_MAX_LENGTH = 128;

    public function handle(ServerLifecycleContext $context): void
    {
        if ($context->bootstrapState === null || !class_exists(Table::class, false)) {
            return;
        }

        $env = $context->environment;

        $sessionWorkerTable = new Table($env->swooleSseWorkerTableSize);
        $sessionWorkerTable->column('worker_id', Table::TYPE_INT, self::TABLE_COLUMN_INT_SIZE);
        // Which connection owns the session and since when (SseWorkerTables::supersededAt()).
        $sessionWorkerTable->column('connection', Table::TYPE_STRING, 16);
        $sessionWorkerTable->column('opened_seq', Table::TYPE_INT, self::TABLE_COLUMN_INT_SIZE);
        // "Since when" is a number from SseOrder, counted in shared memory
        // created here, before the workers fork, so all of them count on it.
        SseOrder::share(new Long(0));
        $sessionWorkerTable->create();

        $frames = SseTableRows::fromEnvironment($env)->frames;
        $deliverTable = new Table($frames);
        $deliverTable->column('session_id', Table::TYPE_STRING, self::TABLE_COLUMN_SESSION_ID_MAX_LENGTH);
        $deliverTable->column('worker_id', Table::TYPE_INT, self::TABLE_COLUMN_INT_SIZE);
        $deliverTable->column('payload', Table::TYPE_STRING, $env->swooleSsePayloadMaxBytes);
        $deliverTable->create();

        $pendingDeliverTable = new Table($frames);
        $pendingDeliverTable->column('session_id', Table::TYPE_STRING, self::TABLE_COLUMN_SESSION_ID_MAX_LENGTH);
        $pendingDeliverTable->column('payload', Table::TYPE_STRING, $env->swooleSsePayloadMaxBytes);
        $pendingDeliverTable->create();

        $context->bootstrapState->set(
            SsrBootstrapStateKey::ASYNC_RESOURCE_SSE_TABLES,
            // The lock too is created before the fork, so every worker shares it.
            // The connection counts as well: one row per worker, summed for the
            // server-wide SSE_MAX_CONN_GLOBAL cap.
            new AsyncResourceSseTables(
                $sessionWorkerTable,
                $deliverTable,
                $pendingDeliverTable,
                new Lock(\defined('SWOOLE_MUTEX') ? SWOOLE_MUTEX : 2),
                SseConnectionGauge::create($env->swooleWorkerNum),
            ),
        );
    }
}
