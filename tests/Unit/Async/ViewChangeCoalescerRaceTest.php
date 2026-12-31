<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Async;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Ssr\Application\Service\Async\ViewChangeCoalescer;
use Swoole\Atomic;

/**
 * Four workers take view-change commands for one stream while a fifth drains
 * the controls, as in the server. A consume() between a submit()'s incr and
 * its set used to leave a pending row with no control in flight: every later
 * command coalesced into nothing. Real processes, since the race is between
 * them; with that order, 247 of 300 such bursts ended so. No lock is held.
 */
final class ViewChangeCoalescerRaceTest extends TestCase
{
    private const RUNS = 50;

    private const WORKERS = 4;

    private const COMMANDS = 1000;

    #[Test]
    public function no_command_burst_leaves_a_stream_that_ignores_the_next_command(): void
    {
        $stuck = 0;
        for ($run = 0; $run < self::RUNS; $run++) {
            $stuck += $this->burstLeavesItStuck() ? 1 : 0;
        }

        self::assertSame(0, $stuck, "{$stuck} of " . self::RUNS . ' bursts left a pending row with no control in flight, or an older view shown');
    }

    // verify:accept-test-change the lock is gone (tk-ssr-view-coalescer-needs-no-lock), and with it the burst without it and the lock nobody releases: the burst above runs unlocked now
    private function burstLeavesItStuck(): bool
    {
        $coalescer = ViewChangeCoalescer::create(64);
        $inFlight = new Atomic(0);
        $finished = new Atomic(0);
        $children = [];
        for ($worker = 0; $worker < self::WORKERS; $worker++) {
            $children[] = $this->fork(static function () use ($coalescer, $inFlight, $finished, $worker): void {
                // Counted as finished however it ends, or the consumer spins forever.
                try {
                    for ($i = 0; $i < self::COMMANDS; $i++) {
                        if ($coalescer->submit('stream', ['q' => "{$worker}-{$i}"])) {
                            $inFlight->add(1);
                        }
                    }
                } finally {
                    $finished->add(1);
                }
            });
        }
        $older = new Atomic(0);
        $children[] = $this->fork(static function () use ($coalescer, $inFlight, $finished, $older): void {
            $shown = null;
            while ($finished->get() < self::WORKERS || $inFlight->get() > 0) {
                if ($inFlight->get() > 0) {
                    $inFlight->sub(1);
                    $shown = $coalescer->consume('stream') ?? $shown;
                }
            }
            $older->set($shown !== null && $shown === $coalescer->peek('stream') ? 0 : 1);
        });
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            self::assertTrue(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0, 'a burst process failed');
        }

        // Nothing is in flight now: the next command must open the gate again.
        return $older->get() === 1 || !$coalescer->submit('stream', ['q' => 'after']);
    }

    private function fork(\Closure $body): int
    {
        $pid = pcntl_fork();
        if ($pid === 0) {
            $body();
            exit(0);
        }
        self::assertGreaterThan(0, $pid, 'fork failed');

        return $pid;
    }
}
