<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Async;

use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\Support\Row;

/**
 * What an SSE session queue collapses to when it overflows
 * `SSE_SESSION_QUEUE_MAX`: the net effect of the backlog on each subscription,
 * instead of the frames a stalled consumer did not read.
 */
final class SseOverflowCollapse
{
    /**
     * The overflowed backlog as the controls that bring every feed of the
     * session back to the current state; see {@see SseSessionRegistry::enqueue()}.
     *
     * Each subscription the backlog touches, and each this worker holds for the
     * session, ends as at most three frames, in the order it was first seen:
     *  - its last control was an unsubscribe: that unsubscribe alone;
     *  - it was subscribed in the backlog: an unsubscribe if one came first, the
     *    last subscribe, and a view change only if one came after it (a view
     *    queued before a re-subscribe belongs to the subscription it replaced);
     *  - otherwise: a re-run naming its `streaming_id` ({@see SseControlRouter}
     *    drops a re-run naming none), then its last view change if it had one.
     * Frames that name no subscription are gone, as before.
     *
     * The result is held to $cap frames, so a stalled session that keeps
     * receiving subscribes for new ids stays bounded: past it the oldest
     * subscriptions' frames are dropped, and the drop is logged.
     *
     * @param list<array<string, mixed>> $backlog
     * @return list<array<string, mixed>>
     */
    public static function backlog(string $sessionId, array $backlog, int $cap): array
    {
        /** @var array<string, array{unsubscribed: bool, subscribe: array<string, mixed>|null, after: array<string, mixed>|null}> $net in first-seen order */
        $net = [];
        foreach (SubscriptionDtoRegistry::streamingIdsOf($sessionId) as $streamingId) {
            $net[$streamingId] = ['unsubscribed' => false, 'subscribe' => null, 'after' => null];
        }
        foreach ($backlog as $frame) {
            $streamingId = trim(Row::of($frame)->string('streaming_id'));
            if ($streamingId === '') {
                continue;
            }
            $entry = $net[$streamingId] ?? ['unsubscribed' => false, 'subscribe' => null, 'after' => null];
            $kind = SseControlFrame::kindOf($frame);
            if ($kind === SseControlFrame::UNSUBSCRIBE) {
                $entry = ['unsubscribed' => true, 'subscribe' => null, 'after' => null];
            } elseif ($kind === SseControlFrame::SUBSCRIBE) {
                $entry = ['unsubscribed' => $entry['unsubscribed'], 'subscribe' => $frame, 'after' => null];
            } elseif ($kind === SseControlFrame::VIEWCHANGE) {
                $entry['after'] = $frame;
            }
            $net[$streamingId] = $entry;
        }

        $groups = [];
        foreach ($net as $streamingId => $entry) {
            $groups[] = self::framesOf((string) $streamingId, $entry);
        }

        return self::bounded($sessionId, $groups, max(1, $cap));
    }

    /**
     * @param array{unsubscribed: bool, subscribe: array<string, mixed>|null, after: array<string, mixed>|null} $entry
     * @return list<array<string, mixed>>
     */
    private static function framesOf(string $streamingId, array $entry): array
    {
        if ($entry['subscribe'] === null && $entry['unsubscribed']) {
            return [SseControlFrame::unsubscribe($streamingId)];
        }
        if ($entry['subscribe'] === null) {
            // The re-run first: the router refuses a view stamped for another
            // feed without re-running anything, and the dropped data still
            // needs one.
            $rerun = SseControlFrame::rerun($streamingId, 'overflow');

            return $entry['after'] === null ? [$rerun] : [$rerun, $entry['after']];
        }
        $frames = $entry['unsubscribed'] ? [SseControlFrame::unsubscribe($streamingId)] : [];
        $frames[] = $entry['subscribe'];
        if ($entry['after'] !== null) {
            $frames[] = $entry['after'];
        }

        return $frames;
    }

    /**
     * The newest subscriptions' frames, at most $cap of them; a subscription's
     * frames are kept or dropped together.
     *
     * @param list<list<array<string, mixed>>> $groups
     * @return list<array<string, mixed>>
     */
    private static function bounded(string $sessionId, array $groups, int $cap): array
    {
        $kept = [];
        $size = 0;
        $dropped = 0;
        for ($i = count($groups) - 1; $i >= 0; $i--) {
            if ($size + count($groups[$i]) > $cap) {
                $dropped += count($groups[$i]);
                continue;
            }
            $size += count($groups[$i]);
            array_unshift($kept, $groups[$i]);
        }
        if ($dropped > 0) {
            StaticLoggerBridge::warning('sse', 'SSE queue overflow: more subscriptions than the queue holds; the oldest were dropped', [
                'session' => $sessionId,
                'dropped_frames' => $dropped,
                'cap' => $cap,
            ]);
        }

        return array_merge(...$kept);
    }
}
