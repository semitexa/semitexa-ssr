<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Support;

/** Runs a part of a test in a process of its own, for a race between the server's workers. */
trait ForksProcesses
{
    private function fork(\Closure $body): int
    {
        $pid = pcntl_fork();
        if ($pid === 0) {
            try {
                $body();
                // No exit(): that would end what the child has from the test run too, such as a
                // connection to the database an earlier test left open, and PHPUnit makes a fatal
                // error of the notice about it.
                pcntl_exec('/bin/true');
            } catch (\Throwable $e) {
                fwrite(STDERR, $e . "\n");
            } finally {
                posix_kill(getmypid(), SIGKILL);
            }
        }
        self::assertGreaterThan(0, $pid, 'fork failed');

        return $pid;
    }

    private function wait(int $pid): void
    {
        pcntl_waitpid($pid, $status);
        self::assertTrue(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0, 'a process failed: '
            . (pcntl_wifsignaled($status) ? 'signal ' . pcntl_wtermsig($status) : 'exit ' . pcntl_wexitstatus($status)));
    }
}
