<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Async;

use Semitexa\Core\Support\Row;

/**
 * What an SSE session queue collapses to when it overflows
 * `SSE_SESSION_QUEUE_MAX`: one re-run per live subscription instead of the
 * frames a stalled consumer did not read.
 */
final class SseOverflowCollapse
{
    /**
     * The overflowed backlog as the controls that bring every feed of the
     * session back to the current state; see {@see SseSessionRegistry::enqueue()}.
     *
     * A re-run is routed by its `streaming_id`; one without it is dropped by
     * {@see SseControlRouter}, so the collapse names each subscription: those
     * this worker holds for the session, and any id a dropped frame carried.
     * A subscription whose dropped frames include a view change keeps the last
     * one instead, since a plain re-run would redraw the old view. Subscribe
     * and unsubscribe controls are kept as they were, in order, ahead of the
     * re-runs: dropping one would leave a feed never attached, or attached
     * after the page let it go. Anything else (a frame that names no
     * subscription) is gone, as before.
     *
     * @param list<array<string, mixed>> $backlog
     * @return list<array<string, mixed>>
     */
    public static function backlog(string $sessionId, array $backlog): array
    {
        $kept = [];
        /** @var array<string, true> $streams in first-seen order */
        $streams = array_fill_keys(SubscriptionDtoRegistry::streamingIdsOf($sessionId), true);
        /** @var array<string, array<string, mixed>> $views */
        $views = [];
        foreach ($backlog as $frame) {
            $kind = SseControlFrame::kindOf($frame);
            if ($kind === SseControlFrame::SUBSCRIBE || $kind === SseControlFrame::UNSUBSCRIBE) {
                $kept[] = $frame;
                continue;
            }
            $streamingId = trim(Row::of($frame)->string('streaming_id'));
            if ($streamingId === '') {
                continue;
            }
            $streams[$streamingId] = true;
            if ($kind === SseControlFrame::VIEWCHANGE) {
                $views[$streamingId] = $frame;
            }
        }
        foreach (array_keys($streams) as $streamingId) {
            $kept[] = $views[$streamingId] ?? SseControlFrame::rerun((string) $streamingId, 'overflow');
        }

        return $kept;
    }
}
