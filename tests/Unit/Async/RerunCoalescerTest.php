<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Async;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Ssr\Application\Service\Async\RerunCoalescer;

/** A mark stands for a control on its way to the stream, and that control can be lost. */
final class RerunCoalescerTest extends TestCase
{
    private int $now = 1_000_000;

    #[Test]
    public function a_mark_nobody_drained_is_believed_for_half_a_minute_and_then_asked_again_once(): void
    {
        $coalescer = RerunCoalescer::create(64, fn (): int => $this->now);

        self::assertSame([true, false], [$coalescer->requestRerun('str_a'), $coalescer->requestRerun('str_a')]);
        $this->now += RerunCoalescer::PENDING_SECONDS - 1;
        self::assertSame(false, $coalescer->requestRerun('str_a'), 'it may still be on its way');
        $this->now += 1;
        self::assertSame([true, false], [$coalescer->requestRerun('str_a'), $coalescer->requestRerun('str_a')], 'asked again, and the burst still collapses');
        $this->now += RerunCoalescer::PENDING_SECONDS - 1;
        self::assertSame(false, $coalescer->requestRerun('str_a'), 'the second one has its own half minute');
    }

    #[Test]
    public function a_drained_mark_starts_anew(): void
    {
        $coalescer = RerunCoalescer::create(64, fn (): int => $this->now);
        $coalescer->requestRerun('str_a');
        $this->now += 5;
        self::assertSame(false, $coalescer->requestRerun('str_a'), 'still believed');
        $coalescer->clearPending('str_a');

        self::assertSame([true, false], [$coalescer->requestRerun('str_a'), $coalescer->requestRerun('str_a')]);
    }

    /** A worker can die between making the mark and dating it: its control was never sent. */
    #[Test]
    public function a_mark_left_with_no_time_is_asked_again_by_the_next_signal_once(): void
    {
        $coalescer = RerunCoalescer::create(64, fn (): int => $this->now);
        $table = (new \ReflectionProperty($coalescer, 'table'))->getValue($coalescer);
        self::assertInstanceOf(\Swoole\Table::class, $table);
        $table->incr('str_a', 'pending', 1);

        self::assertSame(
            [true, false, false],
            [$coalescer->requestRerun('str_a'), $coalescer->requestRerun('str_a'), $coalescer->requestRerun('str_a')],
        );
    }

    /** Without a row for the mark the signals do not collapse, and the stream still hears of the change. */
    #[Test]
    public function a_stream_with_no_room_for_its_mark_is_still_told(): void
    {
        $coalescer = RerunCoalescer::create(1, fn (): int => $this->now);
        for ($i = 0; $i < 5000; $i++) {
            $coalescer->requestRerun('str_' . $i);
        }
        $refused = null;
        for ($i = 0; $i < 5000 && $refused === null; $i++) {
            $refused = $coalescer->isPending('str_' . $i) ? null : 'str_' . $i;
        }

        self::assertIsString($refused, 'the table is full');
        self::assertSame([true, true], [$coalescer->requestRerun($refused), $coalescer->requestRerun($refused)]);
    }
}
