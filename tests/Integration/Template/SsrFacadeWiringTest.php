<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Integration\Template;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Support\ProjectRoot;

/**
 * tk-mail-template-cannot-render-in-the-scheduler-worker: a templated mail sent
 * from a scheduled job failed on every retry with render_failed, because the SSR
 * facades that render a template are wired only by the HTTP worker's lifecycle
 * listener. A process that is not that worker must be able to wire them itself.
 *
 * The first test runs a FRESH php process (no HTTP worker, no phpunit state), as
 * scheduler:work is, and it is the one that fails without the service.
 */
final class SsrFacadeWiringTest extends TestCase
{
    private const SCRIPT = <<<'PHP'
        require $argv[1];
        use Semitexa\Core\Container\ContainerFactory;
        use Semitexa\Ssr\Application\Service\Server\SsrFacadeWiring;
        use Semitexa\Ssr\Application\Service\Template\ModuleTemplateRegistry;

        $report = ['before' => null, 'after' => null, 'rendered' => null, 'again' => null, 'forced' => null];
        try {
            ModuleTemplateRegistry::getTwig();
            $report['before'] = 'built';
        } catch (\Throwable $e) {
            $report['before'] = get_class($e) . ': ' . $e->getMessage();
        }
        try {
            ContainerFactory::get()->get(SsrFacadeWiring::class)->wire();
            $twig = ModuleTemplateRegistry::getTwig();
            $report['after'] = 'built';
            $report['rendered'] = $twig->createTemplate('subject {{ name }} {{ 1 + 1 }}')->render(['name' => 'N']);

            // A catalog nobody wired, put in the slot after the first wiring: a second wire() that
            // pushed again would replace it, and getModulePaths() would answer instead of throwing.
            ModuleTemplateRegistry::setCatalog(new \Semitexa\Ssr\Application\Service\Template\ModuleTemplateCatalog());
            ContainerFactory::get()->get(SsrFacadeWiring::class)->wire();
            try {
                ModuleTemplateRegistry::getModulePaths();
                $report['again'] = 'replaced';
            } catch (\LogicException $e) {
                $report['again'] = 'kept';
            }

            // The boot is not a repeat: the listener passes force and pushes every time it runs.
            ContainerFactory::get()->get(SsrFacadeWiring::class)->wire(force: true);
            try {
                ModuleTemplateRegistry::getModulePaths();
                $report['forced'] = 'pushed';
            } catch (\LogicException $e) {
                $report['forced'] = 'kept';
            }
        } catch (\Throwable $e) {
            $report['after'] = get_class($e) . ': ' . $e->getMessage();
        }
        echo json_encode($report);
        PHP;

    /** @return array{before: ?string, after: ?string, rendered: ?string, again: ?string, forced: ?string} */
    private function freshProcess(): array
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
        $report = json_decode($out, true);
        self::assertIsArray($report, "the fresh process printed no report. stdout: {$out} stderr: {$err}");

        return $report;
    }

    #[Test]
    public function a_process_outside_the_http_worker_renders_a_template_once_it_wires_the_facades(): void
    {
        $report = $this->freshProcess();

        self::assertSame(
            'LogicException: ModuleTemplateCatalog requires ModuleRegistry instance. Call setModuleRegistry() first.',
            $report['before'],
            'without the wiring the facade is the unwired fallback: this is the failure of the scheduled mail',
        );
        self::assertSame(['built', 'subject N 2'], [$report['after'], $report['rendered']]);
    }

    #[Test]
    public function wiring_twice_wires_once_and_never_replaces_what_is_wired(): void
    {
        // The setters replace wholesale: a repeat would discard whatever was written since the first wiring.
        self::assertSame('kept', $this->freshProcess()['again']);
    }

    #[Test]
    public function the_worker_boot_pushes_every_time_it_runs(): void
    {
        // The listener passes force: the console commands that build a listener of their own rely on it.
        self::assertSame('pushed', $this->freshProcess()['forced']);
    }
}
