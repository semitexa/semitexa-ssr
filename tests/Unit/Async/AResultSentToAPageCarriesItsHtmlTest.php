<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Async;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Attribute\AsResource;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\Support\CoroutineLocal;
use Semitexa\Ssr\Application\Service\Async\SseServer;
use Semitexa\Ssr\Application\Service\Http\Response\HtmlResponse;
use Semitexa\Ssr\Application\Service\Template\ModuleTemplateCatalog;
use Semitexa\Ssr\Application\Service\Template\ModuleTemplateRegistry;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * What an Async or a Queued handler returns reaches its page over the stream. Only a template named after the
 * resource's handle was looked for, and what failed was not said: the page got its result with no HTML in it.
 */
final class AResultSentToAPageCarriesItsHtmlTest extends TestCase
{
    /** What the process has of its own: its templates and its log, and what a response made here writes. */
    private const OF_THE_PROCESS = [
        [ModuleTemplateRegistry::class, 'catalog'],
        [StaticLoggerBridge::class, 'logger'],
        [HtmlResponse::class, 'attributeCache'],
        [CoroutineLocal::class, 'cliStore'], // the page's title and meta tags among it
    ];

    /** @var list<mixed> */
    private array $had = [];

    /** @var \ArrayObject<int, array{string, array<mixed>}> */
    private \ArrayObject $said;

    private string $layouts = '';

    protected function setUp(): void
    {
        $this->had = array_map(static fn (array $of): mixed => (new \ReflectionProperty(...$of))->getValue(), self::OF_THE_PROCESS);
        $this->said = new \ArrayObject();
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(function (string $message, array $context): void {
            $this->said->append([$message, $context]);
        });
        StaticLoggerBridge::set($logger);

        // A module "Shop" with one layout, as resolveLayout() reads it from the disk.
        $this->layouts = sys_get_temp_dir() . '/delivered-html-' . bin2hex(random_bytes(6));
        mkdir($this->layouts);
        touch($this->layouts . '/layout-of-the-handle.html.twig');
        $catalog = new ModuleTemplateCatalog();
        foreach ([
            'twig' => new Environment(new ArrayLoader([
                '@Shop/export.html.twig' => 'declared {{ rows }} {{ page_handle }} {{ layout_handle }} {{ response.getStatusCode() }}',
                '@project-layouts-Shop/layout-of-the-handle.html.twig' => 'layout {{ rows }}',
                '@Shop/named.html.twig' => 'named {{ rows }}',
                '@Shop/broken.html.twig' => '{{ include("@Shop/none.html.twig") }}',
            ])),
            'modulePaths' => ['Shop' => ['aliases' => ['Shop'], 'path' => $this->layouts, 'type' => 'standard']],
            'initialized' => true,
        ] as $property => $value) {
            (new \ReflectionProperty(ModuleTemplateCatalog::class, $property))->setValue($catalog, $value);
        }
        ModuleTemplateRegistry::setCatalog($catalog);
    }

    protected function tearDown(): void
    {
        foreach (self::OF_THE_PROCESS as $i => $of) {
            (new \ReflectionProperty(...$of))->setValue(null, $this->had[$i]);
        }
        unlink($this->layouts . '/layout-of-the-handle.html.twig');
        rmdir($this->layouts);
    }

    /** @return iterable<string, array{class-string, string}> */
    public static function results(): iterable
    {
        yield 'the template the resource declares, with what a request gives it' => [ExportOfThisTest::class, 'declared 3 export export 200'];
        yield 'the layout of its handle' => [LayoutOfThisTest::class, 'layout 3'];
        yield 'the layout too when an empty one is declared' => [EmptyOfThisTest::class, 'layout 3'];
        yield 'one named after the handle goes first, as before' => [NamedOfThisTest::class, 'named 3'];
        yield 'no template: data only' => [DataOfThisTest::class, ''];
        yield 'not a page at all' => [\stdClass::class, ''];
    }

    /** @param class-string $result */
    #[Test]
    #[DataProvider('results')]
    public function it_is_drawn_from_the_template_a_request_draws_it_from(string $result, string $html): void
    {
        $result = new $result();
        if ($result instanceof HtmlResponse) {
            $result->setRenderContext(['rows' => 3]);
        }

        self::assertSame($html, (new SseServer())->renderResource($result));
        self::assertSame([], $this->said->getArrayCopy());
    }

    /** A request fills in what a handler left null, and keeps what it gave. */
    #[Test]
    public function what_a_request_gives_is_there_when_the_handler_left_it_null(): void
    {
        $result = (new ExportOfThisTest())->setRenderContext(['rows' => 3, 'page_handle' => null, 'layout_handle' => 'mine', 'response' => null]);

        self::assertSame('declared 3 export mine 200', (new SseServer())->renderResource($result));
    }

    #[Test]
    public function one_that_cannot_be_drawn_is_said(): void
    {
        self::assertSame('', (new SseServer())->renderResource(new BrokenOfThisTest()));

        self::assertCount(1, $this->said);
        [$message, $context] = $this->said[0] ?? ['', []];
        self::assertSame('delivered_result_not_drawn', $message);
        self::assertSame(
            [BrokenOfThisTest::class, 'broken', '@Shop/broken.html.twig'],
            [$context['resource'] ?? null, $context['handle'] ?? null, $context['template'] ?? null],
        );
        $why = $context['message'] ?? null;
        self::assertIsString($why);
        self::assertStringContainsString('@Shop/none.html.twig', $why);
    }

    /** As in a process where nobody connected the templates. */
    #[Test]
    public function one_with_no_templates_to_draw_it_from_is_said(): void
    {
        ModuleTemplateRegistry::setCatalog(new ModuleTemplateCatalog());

        self::assertSame('', (new SseServer())->renderResource(new ExportOfThisTest()));

        self::assertCount(1, $this->said);
    }
}

#[AsResource(handle: 'export', template: '@Shop/export.html.twig')]
final class ExportOfThisTest extends HtmlResponse {}

#[AsResource(handle: 'layout-of-the-handle')]
final class LayoutOfThisTest extends HtmlResponse {}

#[AsResource(handle: 'layout-of-the-handle', template: '')]
final class EmptyOfThisTest extends HtmlResponse {}

#[AsResource(handle: '@Shop/named', template: '@Shop/export.html.twig')]
final class NamedOfThisTest extends HtmlResponse {}

#[AsResource(handle: 'no-template')]
final class DataOfThisTest extends HtmlResponse {}

#[AsResource(handle: 'broken', template: '@Shop/broken.html.twig')]
final class BrokenOfThisTest extends HtmlResponse {}
