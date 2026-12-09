<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Async;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Ssr\Application\Service\Async\SseControlFrame;
use Semitexa\Ssr\Application\Service\Async\SseSessionRegistry;
use Semitexa\Ssr\Application\Service\Async\SubscriptionDtoRegistry;

/**
 * A consumer that stops reading must not grow the worker without a bound.
 *
 * Both maps here are worker-local PHP arrays and every data frame carries
 * rendered HTML. Before this, a throttled tab or a stalled socket accumulated
 * frames until the socket closed — and on the buffer path, for a session that
 * never connects to this worker, until the worker died.
 */
final class SseSessionQueueBackpressureTest extends TestCase
{
    private const VARS = ['SSE_SESSION_QUEUE_MAX', 'SSE_SESSION_BUFFER_MAX', 'SSE_BUFFERED_SESSIONS_MAX'];

    /** @var array<string, array{env: string|false, superglobal: mixed}> */
    private array $saved = [];

    /** @var mixed the worker registry's entries as this test found them */
    private mixed $registryBefore = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registryBefore = (new \ReflectionProperty(SubscriptionDtoRegistry::class, 'entries'))->getValue();
        SubscriptionDtoRegistry::clear();
        // Saved and put back rather than unset: a process that started with any
        // of these configured would otherwise run every later test without
        // them. Raised in review of semitexa-ssr#113.
        foreach (self::VARS as $key) {
            $this->saved[$key] = [
                'env' => getenv($key),
                'superglobal' => $_ENV[$key] ?? null,
            ];
        }
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(SubscriptionDtoRegistry::class, 'entries'))->setValue(null, $this->registryBefore);
        foreach ($this->saved as $key => $state) {
            $state['env'] === false ? putenv($key) : putenv($key . '=' . $state['env']);
            if ($state['superglobal'] === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $state['superglobal'];
            }
        }
        parent::tearDown();
    }

    #[Test]
    public function an_overflowing_queue_collapses_to_one_rerun(): void
    {
        putenv('SSE_SESSION_QUEUE_MAX=4');
        $registry = new SseSessionRegistry();

        for ($i = 0; $i < 5; $i++) {
            $registry->enqueue('s1', ['html' => "frame {$i}", 'streaming_id' => 'sub-1']);
        }

        $queued = $registry->queued('s1');

        self::assertCount(1, $queued, 'the backlog is replaced, not appended to');
        self::assertSame(
            // verify:accept-test-change the collapsed re-run names its subscription now; a bare one was dropped by the router (tk-sse-overflow-rerun-has-no-streaming-id)
            SseControlFrame::rerun('sub-1', 'overflow'),
            $queued[0],
            'the client is told to re-query rather than handed a stream with a hole in it',
        );
    }

    #[Test]
    public function every_subscription_the_session_holds_gets_a_rerun_even_if_no_dropped_frame_named_it(): void
    {
        putenv('SSE_SESSION_QUEUE_MAX=2');
        SubscriptionDtoRegistry::set('grid-1', SubscriptionControlOwnershipTest::context('s1'));
        SubscriptionDtoRegistry::set('other-session', SubscriptionControlOwnershipTest::context('s2'));
        SubscriptionDtoRegistry::set('grid-2', SubscriptionControlOwnershipTest::context('s1'));
        $registry = new SseSessionRegistry();

        foreach (['a', 'b', 'c'] as $frame) {
            $registry->enqueue('s1', ['html' => $frame]);
        }

        self::assertSame(
            [SseControlFrame::rerun('grid-1', 'overflow'), SseControlFrame::rerun('grid-2', 'overflow')],
            $registry->queued('s1'),
        );
    }

    #[Test]
    public function the_collapse_keeps_each_subscriptions_net_effect_in_first_seen_order(): void
    {
        putenv('SSE_SESSION_QUEUE_MAX=4');
        $registry = new SseSessionRegistry();
        $subscribe = self::subscribe('feed-2');

        $registry->enqueue('s1', ['html' => 'a', 'streaming_id' => 'feed-1']);
        $registry->enqueue('s1', SseControlFrame::viewChange('feed-3', ['page' => 1]));
        $registry->enqueue('s1', $subscribe);
        $registry->enqueue('s1', SseControlFrame::viewChange('feed-3', ['page' => 2]));
        $registry->enqueue('s1', SseControlFrame::unsubscribe('feed-1'));

        self::assertSame([
            SseControlFrame::unsubscribe('feed-1'),
            SseControlFrame::rerun('feed-3', 'overflow'),
            SseControlFrame::viewChange('feed-3', ['page' => 2]),
            $subscribe,
        ], $registry->queued('s1'));
    }

    #[Test]
    public function a_view_queued_before_a_resubscribe_is_not_replayed_on_the_new_subscription(): void
    {
        putenv('SSE_SESSION_QUEUE_MAX=3');
        $registry = new SseSessionRegistry();
        $again = self::subscribe('feed-1');

        $registry->enqueue('s1', SseControlFrame::viewChange('feed-1', ['page' => 2]));
        $registry->enqueue('s1', SseControlFrame::unsubscribe('feed-1'));
        $registry->enqueue('s1', $again);
        $registry->enqueue('s1', ['html' => 'first frame', 'streaming_id' => 'feed-1']);

        self::assertSame([SseControlFrame::unsubscribe('feed-1'), $again], $registry->queued('s1'));
    }

    #[Test]
    public function a_view_queued_after_the_subscribe_is_kept_after_it(): void
    {
        putenv('SSE_SESSION_QUEUE_MAX=2');
        $registry = new SseSessionRegistry();
        $subscribe = self::subscribe('feed-1');

        $registry->enqueue('s1', $subscribe);
        $registry->enqueue('s1', SseControlFrame::viewChange('feed-1', ['page' => 2]));
        $registry->enqueue('s1', ['html' => 'x', 'streaming_id' => 'feed-1']);

        self::assertSame([$subscribe, SseControlFrame::viewChange('feed-1', ['page' => 2])], $registry->queued('s1'));
    }

    #[Test]
    public function a_stalled_session_flooded_with_subscribes_stays_within_the_cap(): void
    {
        putenv('SSE_SESSION_QUEUE_MAX=4');
        $registry = new SseSessionRegistry();

        for ($i = 1; $i <= 40; $i++) {
            $registry->enqueue('s1', self::subscribe("feed-{$i}"));
            $depth = count($registry->queued('s1'));
            self::assertGreaterThan(0, $depth, 'the subscribe is queued, not lost');
            self::assertLessThanOrEqual(4, $depth, 'never past the cap');
        }
        self::assertCount(4, $registry->queued('s1'), 'the four newest subscriptions');

        $ids = array_map(static fn (array $frame): mixed => $frame['streaming_id'] ?? null, $registry->queued('s1'));
        // verify:accept-test-change one exact-list assertion replaces assertContains + assertNotContains, and is stricter (CodeRabbit, ssr#214)
        self::assertSame(['feed-37', 'feed-38', 'feed-39', 'feed-40'], $ids, 'the newest subscriptions are the ones kept, in order');
    }

    /** @return array<string, mixed> */
    private static function subscribe(string $streamingId): array
    {
        return SseControlFrame::subscribe($streamingId, '/leads/feed', 'GET', [], 'leads.feed', '', false);
    }

    #[Test]
    public function a_queue_under_the_cap_is_left_exactly_as_it_was(): void
    {
        putenv('SSE_SESSION_QUEUE_MAX=4');
        $registry = new SseSessionRegistry();

        $registry->enqueue('s1', ['html' => 'a']);
        $registry->enqueue('s1', ['html' => 'b']);

        self::assertSame([['html' => 'a'], ['html' => 'b']], $registry->queued('s1'));
    }

    #[Test]
    public function each_session_is_capped_on_its_own(): void
    {
        putenv('SSE_SESSION_QUEUE_MAX=2');
        $registry = new SseSessionRegistry();

        $registry->enqueue('slow', ['html' => 'a', 'streaming_id' => 'sub-slow']);
        $registry->enqueue('slow', ['html' => 'b', 'streaming_id' => 'sub-slow']);
        $registry->enqueue('slow', ['html' => 'c', 'streaming_id' => 'sub-slow']);
        $registry->enqueue('healthy', ['html' => 'x']);

        self::assertCount(1, $registry->queued('slow'), 'the slow consumer collapsed');
        self::assertSame([['html' => 'x']], $registry->queued('healthy'), 'its neighbour is untouched');
    }

    #[Test]
    public function an_overflowing_buffer_keeps_the_newest_frames(): void
    {
        putenv('SSE_SESSION_BUFFER_MAX=3');
        $registry = new SseSessionRegistry();

        foreach (['a', 'b', 'c', 'd', 'e'] as $frame) {
            $registry->buffer('s1', ['html' => $frame]);
        }

        self::assertSame(
            [['html' => 'c'], ['html' => 'd'], ['html' => 'e']],
            $registry->buffered('s1'),
            'a late-connecting client needs the most recent state, not the first frames ever sent',
        );
    }

    /**
     * Per-session depth is only half the leak. deliver() reaches the buffer
     * fallback for any session id it has a frame for, and an entry is removed
     * only by takeBuffered() or close() — neither of which fires for a session
     * that never connects to this worker. Raised in review of
     * semitexa-ssr#113.
     */
    #[Test]
    public function the_number_of_buffered_sessions_is_bounded_too(): void
    {
        putenv('SSE_BUFFERED_SESSIONS_MAX=3');
        $registry = new SseSessionRegistry();

        for ($i = 0; $i < 20; $i++) {
            $registry->buffer("orphan-{$i}", ['html' => "frame {$i}"]);
        }

        $held = 0;
        for ($i = 0; $i < 20; $i++) {
            $held += $registry->buffered("orphan-{$i}") === [] ? 0 : 1;
        }

        self::assertLessThanOrEqual(3, $held, 'a worker must not hold one buffer per session that never arrives');
        self::assertNotSame([], $registry->buffered('orphan-19'), 'the session written last is never the one evicted');
    }

    #[Test]
    public function the_least_recently_written_session_is_the_one_dropped(): void
    {
        putenv('SSE_BUFFERED_SESSIONS_MAX=2');
        $registry = new SseSessionRegistry();

        $registry->buffer('a', ['html' => 'a1']);
        $registry->buffer('b', ['html' => 'b1']);
        $registry->buffer('a', ['html' => 'a2']);
        $registry->buffer('c', ['html' => 'c1']);

        self::assertSame([], $registry->buffered('b'), 'b was the oldest write once a was touched again');
        self::assertNotSame([], $registry->buffered('a'));
        self::assertNotSame([], $registry->buffered('c'));
    }
}
