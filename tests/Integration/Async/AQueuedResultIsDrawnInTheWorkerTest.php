<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Integration\Async;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Support\ProjectRoot;

/**
 * tk-queued-result-arrives-without-html: the queue worker is not the HTTP worker, whose start connects the templates.
 * Every result of a Queued handler came to its page with no HTML, and the reason was swallowed.
 *
 * Runs a FRESH php process, as `queue:work` is, which connects nothing itself.
 */
final class AQueuedResultIsDrawnInTheWorkerTest extends TestCase
{
    private const SCRIPT = <<<'PHP'
        require $argv[1];
        use Semitexa\Core\Container\ContainerFactory;
        use Semitexa\Core\Contract\AsyncResultDeliveryInterface;
        use Semitexa\Core\Log\LoggerInterface;
        use Semitexa\Core\Log\StaticLoggerBridge;

        $delivery = ContainerFactory::get()->get(AsyncResultDeliveryInterface::class);
        $said = new ArrayObject();
        StaticLoggerBridge::set(new class ($said) implements LoggerInterface {
            public function __construct(private ArrayObject $said) {}
            public function error(string $message, array $context = []): void
            {
                $this->said->append($message . ': ' . ($context['exception'] ?? '') . ': ' . ($context['message'] ?? ''));
            }
            public function critical(string $message, array $context = []): void {}
            public function warning(string $message, array $context = []): void {}
            public function info(string $message, array $context = []): void {}
            public function notice(string $message, array $context = []): void {}
            public function debug(string $message, array $context = []): void {}
        });
        // To no session: it is drawn, and goes nowhere.
        $delivery->deliver('', new class () {
            public function getRenderHandle(): string { return 'a-result'; }
            public function getDeclaredTemplate(): string { return '@nobody/has-this.html.twig'; }
        }, 'AHandler');
        echo json_encode($said->getArrayCopy());
        PHP;

    /** A module that is not there is looked for among those that are: the templates are connected. */
    #[Test]
    public function the_templates_are_there_for_its_result(): void
    {
        $autoload = dirname((string) (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(), 2) . '/autoload.php';
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-r', self::SCRIPT, '--', $autoload],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            ProjectRoot::get(),
        );
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        proc_close($process);

        $said = json_decode($out, true);
        self::assertIsArray($said, "the fresh process printed no report. stdout: {$out} stderr: {$err}");
        self::assertCount(1, $said, $out);
        self::assertIsString($said[0] ?? null);
        self::assertStringStartsWith('delivered_result_not_drawn: Twig\Error\LoaderError: ', $said[0]);
        self::assertStringContainsString('"nobody"', $said[0]);
    }
}
