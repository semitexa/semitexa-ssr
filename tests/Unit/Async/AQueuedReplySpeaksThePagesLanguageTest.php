<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Async;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Queue\QueuedOrigin;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Ssr\Application\Service\Async\SseAsyncResultDelivery;
use Semitexa\Ssr\Application\Service\Async\SseServer;
use Semitexa\Ssr\Application\Service\Extension\LocaleTwigExtension;
use Semitexa\Ssr\Application\Service\I18n\PageLanguage;
use Semitexa\Ssr\Application\Service\Server\SsrFacadeWiring;
use Semitexa\Ssr\Application\Service\Template\ModuleTemplateCatalog;
use Semitexa\Ssr\Application\Service\Template\ModuleTemplateRegistry;
use Semitexa\Ssr\Application\Service\UiEvent\SignedContext;
use Semitexa\Ssr\Application\Service\UiEvent\SignedContextBinding;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFunction;

/**
 * A Queued handler's reply is drawn in the queue worker, which was told nothing of the page's
 * language: a page in Ukrainian got a frame in English, with links to the English pages, and the
 * contexts signed in it made every later click answer in English too.
 */
final class AQueuedReplySpeaksThePagesLanguageTest extends TestCase
{
    private const DRAWN = ['uk', 'pl', '/uk/orders', 'uk', ['en', 'uk']];

    /** @var array<string, string|false> */
    private array $set = [];

    /** @var array<mixed> */
    private array $env = [];

    private mixed $catalog = null;

    /** @var array<string, mixed> the process's own language, as this test found it */
    private array $language = [];

    /** @var array{session: \Semitexa\Core\Session\SessionInterface|string|null, t: string}|null */
    private ?array $binding = null;

    /** @var array<int, mixed> what {@see language()} says while the reply is drawn */
    private array $drawn = [];

    protected function setUp(): void
    {
        [$this->env, $this->binding] = [$_ENV, SignedContextBinding::snapshot()];
        $this->language = (new \ReflectionClass(LocaleContextStore::class))->getStaticProperties();
        foreach (['APP_SECRET' => 'a-secret-of-this-test', 'LOCALE_DEFAULT' => 'en', 'LOCALE_FALLBACK' => 'en'] as $name => $value) {
            $this->set[$name] = getenv($name);
            putenv($name . '=' . ($_ENV[$name] = $value));
        }
        $this->catalog = (new \ReflectionProperty(ModuleTemplateRegistry::class, 'catalog'))->getValue();

        $twig = new Environment(new ArrayLoader(['reply.html.twig' => '{{ look() }}']));
        $twig->addFunction(new TwigFunction('look', function (): string {
            $this->drawn = $this->language();

            return 'drawn';
        }));
        $catalog = new ModuleTemplateCatalog();
        (new \ReflectionProperty(ModuleTemplateCatalog::class, 'twig'))->setValue($catalog, $twig);
        (new \ReflectionProperty(ModuleTemplateCatalog::class, 'initialized'))->setValue($catalog, true);
        ModuleTemplateRegistry::setCatalog($catalog);
        $this->inTheWorker();
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(ModuleTemplateRegistry::class, 'catalog'))->setValue(null, $this->catalog);
        SignedContextBinding::restore($this->binding);
        foreach ($this->language as $name => $value) {
            (new \ReflectionProperty(LocaleContextStore::class, $name))->setValue(null, $value);
        }
        foreach ($this->set as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        $_ENV = $this->env;
    }

    #[Test]
    public function it_is_drawn_in_the_language_of_the_page_that_queued_the_job(): void
    {
        $origin = $this->queuedByAPageIn('uk');
        self::assertSame(
            ['locale' => 'uk', 'fallback' => 'pl', 'default' => 'en', 'supported' => 'en,uk', 'prefix' => true],
            $origin[PageLanguage::QUEUED_ORIGIN] ?? null,
            'plain values: they travel in the message',
        );
        $before = $this->language();

        // As it comes back from the queue.
        $origin = (array) json_decode((string) json_encode($origin), true);
        $duringTheJob = QueuedOrigin::run($origin, function (): array {
            $here = $this->language();
            $this->deliver();

            return [$here, $this->language()];
        });

        self::assertSame(self::DRAWN, $this->drawn);
        self::assertSame([$before, $before], $duringTheJob, "the job itself keeps the site's language, before the reply and after it");
        self::assertNotSame(self::DRAWN, $before);
    }

    /** The first language of this page's tenant, not the one the worker is configured with: its links have no prefix. */
    #[Test]
    public function a_page_in_the_first_language_of_its_site_gets_links_without_a_prefix(): void
    {
        QueuedOrigin::run($this->queuedByAPageIn('uk', first: 'uk'), fn () => $this->deliver());

        self::assertSame(['uk', 'pl', '/orders', 'uk', ['en', 'uk']], $this->drawn);
    }

    /** A command, or a message queued before this was carried. */
    #[Test]
    public function a_job_no_page_queued_is_drawn_as_before(): void
    {
        SignedContextBinding::bind('0123456789abcdef0123456789abcdef', '');
        $captured = QueuedOrigin::capture();
        self::assertArrayHasKey(SignedContext::QUEUED_ORIGIN, $captured, 'the visitor is known');
        self::assertArrayNotHasKey(PageLanguage::QUEUED_ORIGIN, $captured, 'and no request chose a language');

        foreach ([[], [PageLanguage::QUEUED_ORIGIN => ['locale' => 'uk']]] as $origin) {
            $this->drawn = [];
            QueuedOrigin::run($origin, fn () => $this->deliver());
            self::assertSame($this->language(), $this->drawn);
        }
    }

    /** A drawing that fails leaves the worker as it was, for the next job. */
    #[Test]
    public function a_failed_drawing_leaves_the_language_of_the_worker(): void
    {
        $before = $this->language();
        try {
            QueuedOrigin::run($this->queuedByAPageIn('uk'), static fn (): string => PageLanguage::ofTheQueuingPage(self::failing(...)));
            self::fail('the failure is the caller\'s to see');
        } catch (\DomainException) {
        }

        self::assertSame($before, $this->language());
    }

    private static function failing(): string
    {
        throw new \DomainException('boom');
    }

    /** @return array<string, array<string, scalar>> what a job takes from a page at /uk/..., or at /... for the first language */
    private function queuedByAPageIn(string $language, string $first = 'en'): array
    {
        LocaleContextStore::setUrlPrefixEnabled(true);
        LocaleContextStore::setDefaultLocale($first);
        LocaleContextStore::setSupportedLocales(['en', 'uk']);
        LocaleContextStore::setLocale($language);
        LocaleContextStore::setFallbackLocale('pl');
        SignedContextBinding::bind('0123456789abcdef0123456789abcdef', '');
        $origin = QueuedOrigin::capture();
        $this->inTheWorker();

        return $origin;
    }

    /** Where nothing was resolved: the site's configuration only. */
    private function inTheWorker(): void
    {
        LocaleContextStore::clearFallback();
        SignedContextBinding::clear();
    }

    private function deliver(): void
    {
        $delivery = new SseAsyncResultDelivery();
        (new \ReflectionProperty(SseAsyncResultDelivery::class, 'sseServer'))->setValue($delivery, new SseServer());
        // The templates of this test are connected already.
        $wiring = new SsrFacadeWiring();
        (new \ReflectionProperty(SsrFacadeWiring::class, 'wired'))->setValue($wiring, true);
        (new \ReflectionProperty(SseAsyncResultDelivery::class, 'facadeWiring'))->setValue($delivery, $wiring);
        // To no session: it is drawn, and goes nowhere.
        $delivery->deliver('', new class () {
            public function getRenderHandle(): string
            {
                return 'reply';
            }
        }, 'AHandler');
    }

    /** @return array{string, string, string, mixed, string[]} the language, its fallback, a link, the signed one and all there are */
    private function language(): array
    {
        $claims = explode('.', SignedContext::sign(['c' => 'cart']))[1] ?? '';
        $claims = (array) json_decode((string) base64_decode(strtr($claims, '-_', '+/'), true), true);

        return [
            LocaleContextStore::getLocale(),
            LocaleContextStore::getFallbackLocale(),
            (new LocaleTwigExtension())->localeUrl('/orders'),
            $claims[PageLanguage::CLAIM] ?? null,
            LocaleContextStore::getSupportedLocales(),
        ];
    }
}
