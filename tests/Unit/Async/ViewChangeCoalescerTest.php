<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Async;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Ssr\Application\Service\Async\ViewChangeCoalescer;
use Swoole\Table;

/**
 * Intended Grid Model · Phase 2 (C2) — the view-change coalescer: "latest view
 * wins, collapse pending", the analogue of {@see \Semitexa\Ssr\Application\Service\Async\RerunCoalescer}
 * with a params slot.
 *
 * Proves: only the 0→1 command enqueues (a burst collapses to ONE re-run); the
 * LATEST params survive the collapse (last-write-wins); consume reads + clears
 * (re-arming the next burst); and a torn-down / never-seen stream consumes to null.
 */
final class ViewChangeCoalescerTest extends TestCase
{
    #[Test]
    public function only_the_first_command_in_a_burst_enqueues_and_the_latest_view_wins(): void
    {
        $coalescer = ViewChangeCoalescer::create(64);

        // A rapid burst of three view changes for the same stream.
        self::assertTrue($coalescer->submit('str_a', ['page' => 1]), 'the 0→1 command enqueues a control');
        self::assertFalse($coalescer->submit('str_a', ['page' => 2]), 'a second command in the window coalesces');
        self::assertFalse($coalescer->submit('str_a', ['page' => 3]), 'a third command in the window coalesces');

        // The single drained control re-queries the FINAL view, not the first.
        self::assertSame(['page' => 3], $coalescer->consume('str_a'), 'latest-write-wins survives the collapse');
    }

    #[Test]
    public function consume_clears_the_mark_so_the_next_burst_re_arms(): void
    {
        $coalescer = ViewChangeCoalescer::create(64);

        self::assertTrue($coalescer->submit('str_a', ['q' => 'acme']));
        self::assertTrue($coalescer->isPending('str_a'));

        self::assertSame(['q' => 'acme'], $coalescer->consume('str_a'));
        self::assertFalse($coalescer->isPending('str_a'), 'consume cleared the pending mark');

        // A fresh command after the drain re-arms (transitions 0→1 again → true).
        self::assertTrue($coalescer->submit('str_a', ['q' => 'globex']), 'the next view change re-arms');
        self::assertSame(['q' => 'globex'], $coalescer->consume('str_a'));
        self::assertNull($coalescer->consume('str_a'), 'and is read once');
    }

    /** What tells a control that was only late from one whose row went away. */
    #[Test]
    public function a_view_is_taken_from_its_reading_to_the_next_one(): void
    {
        $coalescer = ViewChangeCoalescer::create(64);
        $taken = [$coalescer->isTaken('str_a')];
        foreach (['submit', 'consume', 'submit', 'forget'] as $step) {
            $step === 'submit' ? $coalescer->submit('str_a', ['page' => 2]) : $coalescer->{$step}('str_a');
            $taken[] = $coalescer->isTaken('str_a');
        }

        self::assertSame([false, false, true, false, false], $taken);
    }

    #[Test]
    public function distinct_streams_coalesce_independently(): void
    {
        $coalescer = ViewChangeCoalescer::create(64);

        self::assertTrue($coalescer->submit('str_a', ['page' => 2]));
        self::assertTrue($coalescer->submit('str_b', ['page' => 9]), 'a different stream has its own 0→1 gate');

        self::assertSame(['page' => 2], $coalescer->consume('str_a'));
        self::assertSame(['page' => 9], $coalescer->consume('str_b'));
    }

    #[Test]
    public function consuming_an_unknown_stream_returns_null(): void
    {
        $coalescer = ViewChangeCoalescer::create(64);

        self::assertNull($coalescer->consume('str_ghost'), 'a never-seen / torn-down stream consumes to null');
    }

    #[Test]
    public function a_row_the_gate_made_without_params_consumes_to_null(): void
    {
        $coalescer = ViewChangeCoalescer::create(64);
        $table = (new \ReflectionProperty(ViewChangeCoalescer::class, 'table'))->getValue($coalescer);
        // Unlocked, a forget() between a submit()'s set and incr leaves this.
        $table->incr('str_a', 'pending', 1);

        self::assertNull($coalescer->consume('str_a'), 'the control carries the params inline');
        self::assertFalse($coalescer->isPending('str_a'));
        self::assertFalse($coalescer->isTaken('str_a'), 'and so does the one of a view that came after it');
    }

    /** Another worker forgets the subscription between one look at the row and the next. */
    #[Test]
    public function a_row_that_goes_while_it_is_looked_at_is_no_taken_view(): void
    {
        $table = new class (64) extends Table {
            public function exist(string $key): bool
            {
                return parent::exist($key) && parent::del($key);
            }
        };
        $table->column('pending', Table::TYPE_INT, 8);
        $table->column('since', Table::TYPE_INT, 8);
        $table->column('params', Table::TYPE_STRING, 4096);
        $table->create();
        $coalescer = new ViewChangeCoalescer($table);
        self::assertTrue($coalescer->submit('str_a', ['page' => 2]));

        self::assertFalse($coalescer->isTaken('str_a'));
    }

    /**
     * Unlocked, a submit() may fall between the two steps of a consume(). It sends no control: one is on its way still.
     * verify:accept-test-change a_view_deleted_unread_is_put_back_…: consume() deletes no row now, this holds what it was for
     */
    #[Test]
    public function a_view_that_comes_while_the_one_before_it_is_read_is_the_one_read(): void
    {
        $table = new class (64) extends Table {
            /** @param array<string, int|string> $value */
            public function set(string $key, array $value): bool
            {
                if (($value['pending'] ?? null) === 0) {
                    parent::set($key, ['params' => '{"page":3}']);
                    $this->incr($key, 'pending', 1);
                }

                return parent::set($key, $value);
            }
        };
        $table->column('pending', Table::TYPE_INT, 8);
        $table->column('since', Table::TYPE_INT, 8);
        $table->column('params', Table::TYPE_STRING, 64);
        $table->create();
        $coalescer = new ViewChangeCoalescer($table);
        self::assertTrue($coalescer->submit('str_a', ['page' => 2]));

        self::assertSame(['page' => 3], $coalescer->consume('str_a'));
        self::assertTrue($coalescer->isTaken('str_a'));
    }

    #[Test]
    public function peek_reads_the_latest_params_without_consuming(): void
    {
        $coalescer = ViewChangeCoalescer::create(64);
        $coalescer->submit('str_a', ['sort' => '-submittedAt', 'page' => 4]);

        self::assertSame(['sort' => '-submittedAt', 'page' => 4], $coalescer->peek('str_a'));
        self::assertTrue($coalescer->isPending('str_a'), 'peek did not consume');
    }
}
