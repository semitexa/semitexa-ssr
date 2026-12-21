<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Error\ErrorPageContext;
use Semitexa\Core\Error\ErrorPageContextStore;
use Semitexa\Core\Http\HttpStatus;
use Semitexa\Core\Request;
use Semitexa\Ssr\Application\Payload\Request\DefaultInternalErrorPagePayload;
use Semitexa\Ssr\Application\Resource\Response\DefaultErrorPageResource;

#[AsPayloadHandler(payload: DefaultInternalErrorPagePayload::class, resource: DefaultErrorPageResource::class)]
final class DefaultInternalErrorPageHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected Request $request;

    public function handle(
        DefaultInternalErrorPagePayload $payload,
        DefaultErrorPageResource $resource,
    ): DefaultErrorPageResource {
        $context = $this->resolveContext();

        $resource
            ->withStatusCode(HttpStatus::InternalServerError->value)
            ->withReasonPhrase(HttpStatus::InternalServerError->reason());

        // The same split as the 404: a visitor gets plain words and a way out,
        // not what the framework did or how to register an error route.
        if ($context?->debugEnabled !== true) {
            return $resource
                ->pageTitle('Something went wrong')
                ->withHeadline('Something went wrong')
                ->withSummary('We could not show this page. Please try again in a moment.')
                ->withHomeLink('/', 'Go to the home page');
        }

        return $resource
            ->pageTitle('500 Internal Server Error')
            ->seoTagDefault('description', 'The request reached Semitexa, but rendering failed before a page could complete.')
            ->seoKeywords(['500 Internal Server Error', 'Semitexa', 'server error', 'rendering failed'])
            ->withEyebrow('Default SSR Error Page')
            ->withHeadline('The request reached Semitexa, but rendering failed before a page could complete.')
            ->withSummary('This is the framework fallback SSR page. Register your own `error.500` route to replace it project-wide.')
            ->withRequestDetails([
                'Method' => $this->request->getMethod(),
                'Path' => $this->request->getPath(),
                'Request ID' => $this->request->getHeader('X-Request-ID') ?: 'n/a',
            ])
            ->withDebugDetails([
                'Exception' => $context->exceptionClass ?? 'n/a',
                'Message' => $context->debugMessage ?? 'n/a',
                'Origin route' => $context->originalRouteName ?? 'n/a',
                'Trace' => $context->trace ?? 'n/a',
            ]);
    }

    private function resolveContext(): ?ErrorPageContext
    {
        $context = ErrorPageContextStore::current();

        return $context instanceof ErrorPageContext ? $context : null;
    }
}
