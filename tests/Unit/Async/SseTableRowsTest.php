<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Async;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Environment;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\Server\Lifecycle\ServerBootstrapState;
use Semitexa\Core\Server\Lifecycle\ServerLifecycleContext;
use Semitexa\Ssr\Application\Service\Async\SseTableRows;
use Semitexa\Ssr\Application\Service\Async\SubscriptionTable;
use Semitexa\Ssr\Application\Service\Isomorphic\DeferredRequestRegistry;
use Semitexa\Ssr\Application\Service\Server\Lifecycle\CreateTrackRTablesListener;
use Semitexa\Ssr\Application\Service\Server\Lifecycle\SsrBootstrapStateKey;
use Semitexa\Ssr\Application\Service\Server\Lifecycle\TrackRSharedTables;
use Semitexa\Ssr\Configuration\IsomorphicConfig;
use Semitexa\Ssr\Domain\Model\SubscriptionRecord;

/** Every row costs a page of memory before the first visitor, so the tables get the rows this server can use. */
final class SseTableRowsTest extends TestCase
{
    private const array KEYS = ['SWOOLE_SSE_DELIVER_TABLE_SIZE', 'REDIS_HOST', 'SSE_MAX_CONN_GLOBAL', 'SWOOLE_WORKER_NUM'];

    private const array ALL_KEYS = [...self::KEYS, 'SSR_DEFERRED_REQUEST_ROWS'];

    /** @var array<string, string|false> */
    private array $before = [];

    protected function setUp(): void
    {
        foreach (self::ALL_KEYS as $key) {
            $this->before[$key] = getenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->before as $key => $value) {
            putenv($value === false ? $key : "{$key}={$value}");
        }
    }

    /** @return iterable<string, array{string, string, string, string, int, int}> size, Redis, connections, workers => frames, streams */
    public static function servers(): iterable
    {
        yield 'no Redis, the defaults' => ['', '', '', '4', 8192, 8192];
        yield 'several workers may each re-run every stream' => ['', 'redis', '', '4', 8192, 8192];
        yield 'several workers, few connections' => ['', 'redis', '50', '4', 1539, 1539];
        yield 'one worker' => ['', 'redis', '', '1', 512, 3847];
        yield 'a small plan' => ['', 'redis', '50', '1', 512, 385];
        yield 'never fewer than some' => ['', 'redis', '5', '1', 512, 256];
        yield 'a size given by hand is the size of all' => ['2048', 'redis', '50', '1', 2048, 2048];
    }

    #[Test]
    #[DataProvider('servers')]
    public function the_rows_follow_what_the_server_can_hold(string $size, string $redis, string $connections, string $workers, int $frames, int $streams): void
    {
        foreach (array_combine(self::KEYS, [$size, $redis, $connections, $workers]) as $key => $value) {
            putenv("{$key}={$value}");
        }
        $rows = SseTableRows::fromEnvironment(Environment::create());

        self::assertSame([$frames, $streams], [$rows->frames, $rows->streams]);
    }

    /** @return iterable<string, array{string, int}> */
    public static function deferredRows(): iterable
    {
        yield 'not set' => ['', 4096];
        yield 'set' => ['1024', 1024];
        yield 'too few to serve a page' => ['0', 256];
        yield 'a typing mistake' => ['many', 4096];
    }

    #[Test]
    #[DataProvider('deferredRows')]
    public function the_table_of_deferred_pages_has_its_own_setting(string $value, int $rows): void
    {
        putenv("SSR_DEFERRED_REQUEST_ROWS={$value}");

        self::assertSame($rows, DeferredRequestRegistry::createSharedTable(IsomorphicConfig::fromEnvironment())->getSize());
    }

    #[Test]
    public function a_small_plan_gets_small_tables(): void
    {
        foreach (array_combine(self::KEYS, ['', 'redis', '50', '1']) as $key => $value) {
            putenv("{$key}={$value}");
        }
        $state = new ServerBootstrapState();
        (new CreateTrackRTablesListener())->handle(new ServerLifecycleContext(server: null, workerId: null, environment: Environment::create(), bootstrapState: $state));

        $tables = $state->get(SsrBootstrapStateKey::TRACK_R_SHARED_TABLES);
        self::assertInstanceOf(TrackRSharedTables::class, $tables);
        $table = (new \ReflectionProperty($tables->subscriptions, 'table'))->getValue($tables->subscriptions);
        self::assertInstanceOf(\Swoole\Table::class, $table);
        self::assertSame(512, $table->getSize(), 'Swoole rounds up to a power of two');
    }

    #[Test]
    public function a_subscription_without_room_is_named_in_the_log(): void
    {
        $bridge = new \ReflectionProperty(StaticLoggerBridge::class, 'logger');
        $before = $bridge->getValue();
        $logger = $this->createMock(LoggerInterface::class);
        $said = [];
        $logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$said): void {
            $said[] = [$context['streaming_id'], str_contains($message, 'SWOOLE_SSE_DELIVER_TABLE_SIZE')];
        });
        StaticLoggerBridge::set($logger);
        try {
            $table = SubscriptionTable::create(64);
            $refused = [];
            for ($i = 0; $i < 300; $i++) {
                $table->insert(new SubscriptionRecord("str_{$i}", 'session', 'tenant', ['scope'], ''));
                if ($table->get("str_{$i}") === null) {
                    $refused[] = ["str_{$i}", true];
                }
            }
        } finally {
            $bridge->setValue(null, $before);
        }

        self::assertGreaterThan(100, count($refused));
        self::assertSame($refused, $said);
    }
}
