<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Application\Handler\PayloadHandler;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Exception\NotFoundException;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Core\Request;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Ssr\Application\Handler\PayloadHandler\SsrFallbackHandler;
use Semitexa\Ssr\Application\Payload\Request\SsrFallbackPayload;
use Semitexa\Ssr\Application\Service\Component\ComponentCatalog;
use Semitexa\Ssr\Application\Service\Component\ComponentHtmlRenderer;
use Semitexa\Ssr\Application\Service\DeferredBlockOrchestrator;
use Semitexa\Ssr\Application\Service\DeferredComponentFallbackRenderer;
use Semitexa\Ssr\Application\Service\Isomorphic\DeferredBindCookie;
use Semitexa\Ssr\Application\Service\Isomorphic\DeferredRequestRegistry;
use Semitexa\Ssr\Application\Service\Template\ModuleTemplateCatalog;
use Semitexa\Ssr\Application\Service\Template\ModuleTemplateRegistry;
use Semitexa\Ssr\Configuration\IsomorphicConfig;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFunction;

/**
 * tk-sse-drain-graceful-handoff: GET /__semitexa_hug?components=… draws the deferred
 * components a stream left pending. A component renders from props its page
 * recorded, so the request is refused unless it comes from the browser that holds
 * that page's bind cookie, and names only instances that page recorded. The
 * rendering itself is proven in the browser (deferred-component-fallback.spec.ts).
 */
final class SsrFallbackComponentRequestTest extends TestCase
{
    private const REQUEST_ID = 'dr_components_fallback';
    private const BIND_TOKEN = 'bind-token-of-the-page';

    /** @var array<string, mixed> the language of the process, as this test found it */
    private array $language = [];

    protected function setUp(): void
    {
        $this->language = (new \ReflectionClass(LocaleContextStore::class))->getStaticProperties();
        DeferredRequestRegistry::reset();
        DeferredRequestRegistry::initialize(new IsomorphicConfig(enabled: true, deferredContextSize: 8192));
        DeferredRequestRegistry::store(self::REQUEST_ID, 'probe.page', [], [], self::BIND_TOKEN);
        DeferredRequestRegistry::storeComponentInstances(self::REQUEST_ID, [
            ['instance_id' => 'cmp-1', 'name' => 'probe.card', 'props' => ['who' => 'recorded']],
        ]);
    }

    protected function tearDown(): void
    {
        DeferredRequestRegistry::reset();
        foreach ($this->language as $property => $value) {
            (new \ReflectionProperty(LocaleContextStore::class, $property))->setValue(null, $value);
        }
    }

    #[Test]
    public function aRequestWithoutThePagesBindCookieIsRefused(): void
    {
        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage(self::REQUEST_ID);

        $this->ask('cmp-1', self::REQUEST_ID, []);
    }

    #[Test]
    public function aRequestWithAnotherBindTokenIsRefused(): void
    {
        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage(self::REQUEST_ID);

        $this->ask('cmp-1', self::REQUEST_ID, [DeferredBindCookie::nameFor(self::REQUEST_ID) => 'someone-else']);
    }

    #[Test]
    public function anInstanceThePageNeverRecordedIsRefusedByName(): void
    {
        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('cmp-not-on-this-page');

        $this->ask('cmp-1,cmp-not-on-this-page', self::REQUEST_ID, [DeferredBindCookie::nameFor(self::REQUEST_ID) => self::BIND_TOKEN]);
    }

    #[Test]
    public function aRequestTheRegistryDoesNotHoldIsRefused(): void
    {
        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('dr_gone');

        $this->ask('cmp-1', 'dr_gone', [DeferredBindCookie::nameFor('dr_gone') => self::BIND_TOKEN]);
    }

    #[Test]
    public function aComponentRequestWithoutARequestIdIsRefused(): void
    {
        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('(empty)');

        $this->ask('cmp-1', '', []);
    }

    /** The stream of a page at /uk/... was refused, and the fallback's address names no language. */
    #[Test]
    public function aComponentIsDrawnInTheLanguageOfItsPage(): void
    {
        DeferredRequestRegistry::store('dr_ukrainian', 'probe.page', [], [], self::BIND_TOKEN, 'uk');
        DeferredRequestRegistry::storeComponentInstances('dr_ukrainian', [
            ['instance_id' => 'cmp-1', 'name' => 'probe.card', 'props' => ['who' => 'recorded']],
        ]);
        $twig = new Environment(new ArrayLoader(['probe-card.twig' => '{{ who }} in {{ locale() }}']));
        $twig->addFunction(new TwigFunction('locale', LocaleContextStore::getLocale(...)));
        $templates = new ModuleTemplateCatalog();
        (new \ReflectionProperty(ModuleTemplateCatalog::class, 'twig'))->setValue($templates, $twig);
        (new \ReflectionProperty(ModuleTemplateCatalog::class, 'initialized'))->setValue($templates, true);
        $registry = new \ReflectionProperty(ModuleTemplateRegistry::class, 'catalog');
        $before = $registry->getValue();
        ModuleTemplateRegistry::setCatalog($templates);
        LocaleContextStore::setSupportedLocales(['en', 'uk']);
        LocaleContextStore::setLocale('en');
        try {
            $answer = $this->ask('cmp-1', 'dr_ukrainian', [DeferredBindCookie::nameFor('dr_ukrainian') => self::BIND_TOKEN]);
        } finally {
            $registry->setValue(null, $before);
        }

        self::assertSame(['cmp-1' => 'recorded in uk'], $answer->getContext());
    }

    /** @param array<string, string> $cookies */
    private function ask(string $components, string $requestId, array $cookies): ResourceResponse
    {
        $payload = new SsrFallbackPayload();
        $payload->setComponents($components);
        $payload->setDeferredRequestId($requestId);

        $handler = new SsrFallbackHandler();
        (new \ReflectionProperty(SsrFallbackHandler::class, 'orchestrator'))
            ->setValue($handler, new DeferredBlockOrchestrator());
        (new \ReflectionProperty(SsrFallbackHandler::class, 'components'))->setValue($handler, $this->fallbackRenderer());
        (new \ReflectionProperty(SsrFallbackHandler::class, 'request'))->setValue($handler, new Request(
            method: 'GET',
            uri: '/__semitexa_hug',
            headers: [],
            query: [],
            post: [],
            server: [],
            cookies: $cookies,
        ));

        return $handler->handle($payload, new ResourceResponse());
    }

    private function fallbackRenderer(): DeferredComponentFallbackRenderer
    {
        $catalog = new ComponentCatalog();
        (new \ReflectionProperty(ComponentCatalog::class, 'initialized'))->setValue($catalog, true);
        $catalog->register([
            'class' => self::class, 'name' => 'probe.card', 'template' => 'probe-card.twig', 'layout' => null,
            'cacheable' => false, 'event' => null, 'triggers' => [], 'script' => null,
        ]);
        $html = new ComponentHtmlRenderer();
        (new \ReflectionProperty(ComponentHtmlRenderer::class, 'catalog'))->setValue($html, $catalog);

        $renderer = new DeferredComponentFallbackRenderer();
        (new \ReflectionProperty(DeferredComponentFallbackRenderer::class, 'componentRenderer'))->setValue($renderer, $html);
        (new \ReflectionProperty(DeferredComponentFallbackRenderer::class, 'logger'))->setValue($renderer, self::createStub(LoggerInterface::class));

        return $renderer;
    }
}
