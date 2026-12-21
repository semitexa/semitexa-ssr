<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Application\Handler\PayloadHandler;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Error\ErrorPageContext;
use Semitexa\Core\Error\ErrorPageContextStore;
use Semitexa\Core\Request;
use Semitexa\Ssr\Application\Handler\PayloadHandler\DefaultInternalErrorPageHandler;
use Semitexa\Ssr\Application\Handler\PayloadHandler\DefaultNotFoundPageHandler;
use Semitexa\Ssr\Application\Payload\Request\DefaultInternalErrorPagePayload;
use Semitexa\Ssr\Application\Payload\Request\DefaultNotFoundPagePayload;
use Semitexa\Ssr\Application\Resource\Response\DefaultErrorPageResource;

final class DefaultErrorPageHandlerTest extends TestCase
{
    protected function tearDown(): void
    {
        ErrorPageContextStore::pop();
    }

    /**
     * Semitexa Cloud, 2026-12-21: a live site with no error.404 of its own told
     * its visitors "DEFAULT SSR ERROR PAGE" and "Semitexa could not match this
     * browser request to an application route", over a table of the request.
     */
    #[Test]
    public function a_visitor_gets_a_plain_not_found_page_outside_debug(): void
    {
        ErrorPageContextStore::push($this->context(404, 'Not Found', debug: false));

        $resource = $this->notFound('/missing');

        self::assertSame(404, $resource->getStatusCode());
        self::assertSame([
            'statusCode' => 404,
            'reasonPhrase' => 'Not Found',
            'headline' => 'Page not found',
            'summary' => 'This page does not exist. It may have been moved, or the address may have a typo.',
            'homeHref' => '/',
            'homeLabel' => 'Go to the home page',
        ], $this->pageVariables($resource));
    }

    #[Test]
    public function a_not_found_page_opened_with_no_error_context_is_the_visitors_too(): void
    {
        $resource = $this->notFound('/__semitexa/error/404');

        self::assertSame(
            ['statusCode', 'reasonPhrase', 'headline', 'summary', 'homeHref', 'homeLabel'],
            array_keys($this->pageVariables($resource)),
        );
        self::assertSame('Page not found', $this->pageVariables($resource)['headline']);
    }

    #[Test]
    public function not_found_handler_keeps_the_developer_page_in_debug(): void
    {
        ErrorPageContextStore::push($this->context(404, 'Not Found', debug: true));

        $resource = $this->notFound('/missing');

        self::assertSame(404, $resource->getStatusCode());
        self::assertSame([
            'statusCode' => 404,
            'reasonPhrase' => 'Not Found',
            'eyebrow' => 'Default SSR Error Page',
            'headline' => 'The page you requested does not exist.',
            'summary' => 'Semitexa could not match this browser request to an application route.',
            'requestDetails' => ['Method' => 'GET', 'Path' => '/missing', 'Request ID' => 'req-123'],
            'debugDetails' => null,
        ], $this->pageVariables($resource));
    }

    #[Test]
    public function a_visitor_gets_a_plain_server_error_page_outside_debug(): void
    {
        ErrorPageContextStore::push($this->context(500, 'Internal Server Error', debug: false));

        $handler = new DefaultInternalErrorPageHandler();
        $this->injectRequest($handler, $this->makeRequest('/broken'));
        $resource = $handler->handle(new DefaultInternalErrorPagePayload(), new DefaultErrorPageResource());

        self::assertSame(500, $resource->getStatusCode());
        self::assertSame([
            'statusCode' => 500,
            'reasonPhrase' => 'Internal Server Error',
            'headline' => 'Something went wrong',
            'summary' => 'We could not show this page. Please try again in a moment.',
            'homeHref' => '/',
            'homeLabel' => 'Go to the home page',
        ], $this->pageVariables($resource));
    }

    #[Test]
    public function internal_error_handler_uses_current_error_page_context(): void
    {
        ErrorPageContextStore::push(new ErrorPageContext(
            statusCode: 500,
            reasonPhrase: 'Internal Server Error',
            publicMessage: 'An unexpected error occurred.',
            requestPath: '/broken',
            requestMethod: 'GET',
            requestId: 'req-123',
            debugEnabled: true,
            exceptionClass: 'RuntimeException',
            debugMessage: 'Boom',
            trace: "trace-line-1\ntrace-line-2",
            originalRouteName: 'demo.page',
        ));

        $handler = new DefaultInternalErrorPageHandler();
        $this->injectRequest($handler, $this->makeRequest('/broken'));

        $resource = $handler->handle(new DefaultInternalErrorPagePayload(), new DefaultErrorPageResource());
        /** @var array<string, mixed> $context */
        $context = $resource->getContext();
        /** @var array<string, string> $debugDetails */
        $debugDetails = $context['debugDetails'];

        self::assertSame(500, $resource->getStatusCode());
        self::assertSame('The request reached Semitexa, but rendering failed before a page could complete.', $context['headline']);
        self::assertSame('Boom', $debugDetails['Message']);
        self::assertSame('demo.page', $debugDetails['Origin route']);
    }

    private function notFound(string $path): DefaultErrorPageResource
    {
        $handler = new DefaultNotFoundPageHandler();
        $this->injectRequest($handler, $this->makeRequest($path));

        return $handler->handle(new DefaultNotFoundPagePayload(), new DefaultErrorPageResource());
    }

    private function context(int $status, string $reason, bool $debug): ErrorPageContext
    {
        return new ErrorPageContext(
            statusCode: $status,
            reasonPhrase: $reason,
            publicMessage: $reason,
            requestPath: '/missing',
            requestMethod: 'GET',
            requestId: 'req-123',
            debugEnabled: $debug,
            exceptionClass: null,
            debugMessage: null,
            trace: null,
            originalRouteName: null,
        );
    }

    /**
     * What the handler hands the template, in the order it set it; the SEO and
     * title entries the response keeps beside them are not the page's words.
     *
     * @return array<string, mixed>
     */
    private function pageVariables(DefaultErrorPageResource $resource): array
    {
        /** @var array<string, mixed> $context */
        $context = $resource->getContext();

        return array_intersect_key($context, array_flip([
            'statusCode', 'reasonPhrase', 'eyebrow', 'headline', 'summary',
            'requestDetails', 'debugDetails', 'homeHref', 'homeLabel',
        ]));
    }

    private function injectRequest(object $handler, Request $request): void
    {
        $ref = new \ReflectionObject($handler);
        $prop = $ref->getProperty('request');
        $prop->setAccessible(true);
        $prop->setValue($handler, $request);
    }

    private function makeRequest(string $uri): Request
    {
        return new Request(
            method: 'GET',
            uri: $uri,
            headers: ['Accept' => 'text/html', 'X-Request-ID' => 'req-123'],
            query: [],
            post: [],
            server: [],
            cookies: [],
        );
    }
}
