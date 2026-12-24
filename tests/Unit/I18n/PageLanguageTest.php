<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\I18n;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Http\UploadedFile;
use Semitexa\Core\Pipeline\RequestTracerInterface;
use Semitexa\Core\Request;
use Semitexa\Core\Server\SwooleBootstrap;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Ssr\Application\Handler\PayloadHandler\HugEventHandler;
use Semitexa\Ssr\Application\Handler\PayloadHandler\SseKissHandler;
use Semitexa\Ssr\Application\Payload\Request\HugEventPayload;
use Semitexa\Ssr\Application\Payload\Request\SseKissPayload;
use Semitexa\Ssr\Application\Service\Async\SseServer;
use Semitexa\Ssr\Application\Service\Extension\LocaleTwigExtension;
use Semitexa\Ssr\Application\Service\I18n\PageLanguage;
use Semitexa\Ssr\Application\Service\UiEvent\HugUploadReceiverInterface;
use Semitexa\Ssr\Application\Service\UiEvent\SignedContext;
use Semitexa\Ssr\Application\Service\UiEvent\UiEventEnvelope;
use Semitexa\Ssr\Application\Service\UiEvent\UiResponseDispatcherInterface;
use Semitexa\Ssr\Application\Service\UiEvent\UiResponseDispatchResult;
use Swoole\Coroutine;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Swoole\Http\Server;

/**
 * A page at /uk/... asks the server for more at addresses without a language: its events at
 * /__semitexa_hug, its live stream at /__semitexa_kiss. The locale phase leaves both in the default
 * one, and a component drawn in Ukrainian was answered in English.
 */
final class PageLanguageTest extends TestCase
{
    /** @var array{string|false, mixed} the process's own and that of $_ENV: one may be there without the other */
    private array $secret = [false, null];

    protected function setUp(): void
    {
        $this->secret = [getenv('APP_SECRET'), $_ENV['APP_SECRET'] ?? null];
        putenv('APP_SECRET=' . ($_ENV['APP_SECRET'] = 'a-secret-of-this-test'));
    }

    protected function tearDown(): void
    {
        [$ofProcess, $ofEnv] = $this->secret;
        putenv($ofProcess === false ? 'APP_SECRET' : 'APP_SECRET=' . $ofProcess);
        if ($ofEnv === null) {
            unset($_ENV['APP_SECRET']);
        } else {
            $_ENV['APP_SECRET'] = $ofEnv;
        }
    }

    #[Test]
    public function an_event_is_answered_in_the_language_its_component_was_drawn_in(): void
    {
        $dispatcher = self::sayingItsLanguage();
        $context = $this->drawnIn('uk');

        $status = $this->inRequest('en', fn (): int => $this->event($context, $dispatcher));

        self::assertSame(200, $status);
        self::assertSame(['uk', '/uk/orders'], $dispatcher->said, 'the language of the answer, and of a link in it');
        self::assertSame('uk', SignedContext::verify($dispatcher->next)[PageLanguage::CLAIM] ?? null, 'the next click too');
    }

    /** The visitor chose Ukrainian in another tab, their cookie says so: this page is still English. */
    #[Test]
    public function a_page_in_the_default_language_is_answered_in_it(): void
    {
        $dispatcher = self::sayingItsLanguage();
        $context = $this->drawnIn('en');

        $this->inRequest('uk', fn (): int => $this->event($context, $dispatcher));

        self::assertSame(['en', '/orders'], $dispatcher->said);
    }

    /** A queue worker redrew it, in the default language: that is not what the visitor reads the site in. */
    #[Test]
    public function what_no_request_drew_is_answered_in_the_language_of_the_event(): void
    {
        $dispatcher = self::sayingItsLanguage();
        $context = $this->inRequest('en', static function (): string {
            LocaleContextStore::setSupportedLocales([]);

            return SignedContext::sign(['c' => 'cart']);
        });

        $this->inRequest('uk', fn (): int => $this->event($context, $dispatcher));

        self::assertSame(['uk', '/uk/orders'], $dispatcher->said);
    }

    /** The site had German when the page was drawn. Every answer signs the next context, so the page would never leave it. */
    #[Test]
    public function a_language_the_site_has_given_up_is_not_brought_back(): void
    {
        $dispatcher = self::sayingItsLanguage();
        $context = $this->drawnIn('de');
        self::assertSame('de', SignedContext::verify($context)[PageLanguage::CLAIM] ?? null);

        $this->inRequest('uk', fn (): int => $this->event($context, $dispatcher));

        self::assertSame(['uk', '/uk/orders'], $dispatcher->said);
        self::assertSame('uk', SignedContext::verify($dispatcher->next)[PageLanguage::CLAIM] ?? null);
    }

    #[Test]
    public function an_upload_is_answered_in_the_language_of_its_page(): void
    {
        $context = $this->drawnIn('uk', ['k' => 'upload']);
        $receiver = new class () implements HugUploadReceiverInterface {
            public string $language = '';

            public function receive(array $claims, UploadedFile $file): array
            {
                $this->language = LocaleContextStore::getLocale();

                return [200, []];
            }
        };
        $handler = (new HugEventHandler())->withRequest(new Request(
            method: 'POST',
            uri: '/__semitexa_hug',
            headers: [],
            query: [],
            post: ['upload' => $context],
            server: [],
            cookies: [],
            files: ['file' => new UploadedFile('file', 'a.txt', 'text/plain', 1, __FILE__)],
        ));
        (new \ReflectionProperty(HugEventHandler::class, 'uploads'))->setValue($handler, $receiver);

        $this->inRequest('en', static fn (): ResourceResponse => $handler->handle(new HugEventPayload(), new ResourceResponse()));

        self::assertSame('uk', $receiver->language);
    }

    /** @return iterable<string, array{string, string}> */
    public static function streams(): iterable
    {
        yield 'the language of the page' => ['uk', 'uk'];
        yield 'one the site does not have' => ['de', 'en'];
        yield 'not a language' => ['../uk', 'en'];
        yield 'none: a page of an older release' => ['', 'en'];
    }

    #[Test]
    #[DataProvider('streams')]
    public function a_stream_runs_in_the_language_its_page_names(string $named, string $expected): void
    {
        $payload = new SseKissPayload();
        $payload->setLocale($named);
        $language = null;
        // Its trace is the first thing a stream opens, and here the last.
        $tracer = $this->createStub(RequestTracerInterface::class);
        $tracer->method('begin')->willReturnCallback(static function () use (&$language): never {
            $language = LocaleContextStore::getLocale();
            throw new \DomainException('the stream has begun');
        });
        $server = new SseServer();
        $server->setSseServedPaths(['/__semitexa_kiss']);
        $server->setRequestTracer($tracer);
        $handler = new SseKissHandler();
        (new \ReflectionProperty(SseKissHandler::class, 'sseServer'))->setValue($handler, $server);

        try {
            $this->inRequest('en', static fn (): ResourceResponse => $handler->handle($payload, new ResourceResponse()));
            self::fail('no stream was served');
        } catch (\DomainException) {
        }

        self::assertSame($expected, $language);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function contextsWithoutALanguage(): iterable
    {
        yield 'signed by an older release' => [['c' => 'cart']];
        yield 'empty' => [[PageLanguage::CLAIM => '']];
        yield 'not a text' => [[PageLanguage::CLAIM => ['uk']]];
        yield 'a flag, equal to any text' => [[PageLanguage::CLAIM => true]];
    }

    /** @param array<string, mixed> $claims */
    #[Test]
    #[DataProvider('contextsWithoutALanguage')]
    public function a_context_that_names_no_language_changes_nothing(array $claims): void
    {
        $language = $this->inRequest('uk', static function () use ($claims): string {
            PageLanguage::restore($claims[PageLanguage::CLAIM] ?? null);

            return LocaleContextStore::getLocale();
        });

        self::assertSame('uk', $language);
    }

    /** @param array<string, mixed> $claims */
    private function drawnIn(string $language, array $claims = ['c' => 'cart']): string
    {
        return $this->inRequest($language, static fn (): string => SignedContext::sign($claims));
    }

    private function event(string $context, UiResponseDispatcherInterface $dispatcher): int
    {
        $request = new Request(
            method: 'POST',
            uri: '/__semitexa_hug',
            headers: ['content-type' => 'application/json'],
            query: [],
            post: [],
            server: [],
            cookies: [],
            content: json_encode([
                'schemaVersion' => UiEventEnvelope::SCHEMA_VERSION,
                'eventId' => 'evt_language',
                'correlationId' => 'cor_language',
                'semanticEvent' => 'click',
                'signedContext' => $context,
                'timestamp' => '2026-12-25T00:00:00Z',
                'payload' => [],
                'transport' => ['kind' => 'http'],
            ], JSON_THROW_ON_ERROR),
        );

        return (new HugEventHandler())->withRequest($request)->withDispatcher($dispatcher)
            ->handle(new HugEventPayload(), new ResourceResponse())->getStatusCode();
    }

    /** @return UiResponseDispatcherInterface&object{said: list<string>, next: string} */
    private static function sayingItsLanguage(): UiResponseDispatcherInterface
    {
        return new class () implements UiResponseDispatcherInterface {
            /** @var list<string> */
            public array $said = [];

            public string $next = '';

            public function dispatch(UiEventEnvelope $envelope, array $verifiedClaims): UiResponseDispatchResult
            {
                $this->said = [LocaleContextStore::getLocale(), (new LocaleTwigExtension())->localeUrl('/orders')];
                $this->next = SignedContext::sign(['c' => 'cart']);

                return new UiResponseDispatchResult(200, 'accepted', 'dispatch', 'accepted', 'ok');
            }
        };
    }

    /**
     * Runs $work as a request the locale phase has left in $language, on a site whose addresses carry one.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function inRequest(string $language, \Closure $work): mixed
    {
        $request = $this->createStub(SwooleRequest::class);
        $request->server = ['request_uri' => '/__semitexa_kiss'];
        $swoole = [$request, $this->createStub(SwooleResponse::class), $this->createStub(Server::class)];
        /** @var array{0?: T} $result */
        $result = [];
        $failure = null;
        Coroutine\run(static function () use ($language, $work, $swoole, &$result, &$failure): void {
            try {
                $key = (new \ReflectionClassConstant(SwooleBootstrap::class, 'COROUTINE_CONTEXT_KEY'))->getValue();
                $coroutine = Coroutine::getContext();
                self::assertIsString($key);
                self::assertInstanceOf(\ArrayObject::class, $coroutine);
                $coroutine[$key] = $swoole;
                LocaleContextStore::setUrlPrefixEnabled(true);
                LocaleContextStore::setDefaultLocale('en');
                LocaleContextStore::setSupportedLocales(['en', 'uk']);
                LocaleContextStore::setLocale($language);
                $result = [$work()];
            } catch (\Throwable $e) {
                $failure = $e;
            }
        });
        if ($failure !== null) {
            throw $failure;
        }
        if (!array_key_exists(0, $result)) {
            self::fail('the request did not run');
        }

        return $result[0];
    }
}
