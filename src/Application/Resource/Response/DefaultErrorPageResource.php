<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Resource\Response;

use Semitexa\Core\Attribute\AsResource;
use Semitexa\Core\Contract\ResourceInterface;
use Semitexa\Core\Error\ErrorPageContextStore;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Ssr\Application\Service\Http\Response\FallbackErrorPage;
use Semitexa\Ssr\Application\Service\Http\Response\HtmlResponse;

/**
 * Default SSR error page (404 + 500).
 *
 * Two pages in one template. With APP_DEBUG on, the developer's: a badge, what
 * the framework did, the request and, for a 500, the exception. Otherwise the
 * visitor's, chosen by {@see self::withHomeLink()}: what happened in plain
 * words and a link home, with no word about the framework. A theme whose
 * template predates `homeHref` renders its old layout around the plain words.
 *
 * Template path `@project-layouts-theme-base/pages/error-page.html.twig` is a
 * stable framework contract — `theme-base` is the canonical module name
 * published by `semitexa/theme`. Project-local overrides via
 * `src/theme/<active-theme>/theme-base/templates/pages/error-page.html.twig`
 * are respected by `ThemeAwareTwigLoader` without touching this class.
 *
 * If the theme layer itself is broken (missing package, resolver error,
 * template not found, Twig crash), `renderTemplate()` catches the failure
 * and emits {@see FallbackErrorPage} — a pure-PHP nuclear fallback.
 */
#[AsResource(
    handle: 'ssr_error_page',
    template: '@project-layouts-theme-base/pages/error-page.html.twig',
)]
final class DefaultErrorPageResource extends HtmlResponse implements ResourceInterface
{
    public function withStatusCode(int $statusCode): self
    {
        $this->setStatusCode($statusCode);

        return $this->with('statusCode', $statusCode);
    }

    public function withReasonPhrase(string $reasonPhrase): self
    {
        return $this->with('reasonPhrase', $reasonPhrase);
    }

    public function withEyebrow(string $eyebrow): self
    {
        return $this->with('eyebrow', $eyebrow);
    }

    public function withHeadline(string $headline): self
    {
        return $this->with('headline', $headline);
    }

    public function withSummary(string $summary): self
    {
        $this->seoTagDefault('description', $summary);

        return $this->with('summary', $summary);
    }

    /**
     * Makes this the visitor's page: the template then shows the headline, the
     * summary and this link, and leaves out the badge, the status panel and the
     * request table. The handlers call it outside APP_DEBUG.
     */
    public function withHomeLink(string $href, string $label): self
    {
        return $this->with('homeHref', $href)->with('homeLabel', $label);
    }

    /**
     * @param array<string, string> $requestDetails
     */
    public function withRequestDetails(array $requestDetails): self
    {
        return $this->with('requestDetails', $requestDetails);
    }

    /**
     * @param array<string, string>|null $debugDetails
     */
    public function withDebugDetails(?array $debugDetails): self
    {
        return $this->with('debugDetails', $debugDetails);
    }

    /**
     * Renders the error template; falls back to pure-PHP {@see FallbackErrorPage}
     * when the theme layer cannot produce the page.
     *
     * @param array<string, mixed> $extraContext
     */
    public function renderTemplate(?string $template = null, array $extraContext = []): static
    {
        try {
            return parent::renderTemplate($template, $extraContext);
        } catch (\Throwable $e) {
            // The error the page was rendering for, too: the log named only the
            // page's own failure, so the request's real error was lost with it.
            // Its message is in the context only with debug on, by design.
            $origin = ErrorPageContextStore::current();
            StaticLoggerBridge::error('ssr', 'Default error page template render failed; using fallback page', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'status' => $origin->statusCode ?? ($this->getStatusCode() ?: 500),
                'path' => $origin?->requestPath,
                'original_exception' => $origin?->exceptionClass,
                'original_message' => $origin?->debugMessage,
                'original_route' => $origin?->originalRouteName,
            ]);

            $status = $this->getStatusCode() ?: 500;
            $context = $this->getRenderContext();
            $reason = is_string($context['reasonPhrase'] ?? null) ? $context['reasonPhrase'] : 'Internal Server Error';
            $debugDetails = $context['debugDetails'] ?? null;
            $appDebug = strtolower((string) getenv('APP_DEBUG'));
            $isDebugEnabled = is_array($debugDetails)
                || in_array($appDebug, ['1', 'true', 'on', 'yes'], true);
            $detail = $isDebugEnabled ? $e->getMessage() : 'An unexpected error occurred.';
            $this->setContent(FallbackErrorPage::render($status, $reason, $detail));

            return $this;
        }
    }
}
