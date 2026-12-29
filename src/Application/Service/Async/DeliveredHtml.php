<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Async;

use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Ssr\Application\Service\Template\ModuleTemplateRegistry;

/**
 * The HTML of a result that reaches its page over the stream, after the response: what an Async or a Queued handler
 * returned. Empty for a result that names no template, which is data only.
 */
final class DeliveredHtml
{
    public static function of(object $resource): string
    {
        $handle = method_exists($resource, 'getRenderHandle') ? $resource->getRenderHandle() : null;
        if (!is_string($handle) || $handle === '' || $handle === '0') {
            return '';
        }

        $template = null;
        try {
            $template = self::templateOf($resource, $handle);
            if ($template === null) {
                return '';
            }
            $context = method_exists($resource, 'getRenderContext') ? $resource->getRenderContext() : [];
            $context = array_merge(is_array($context) ? $context : [], (array) $resource);
            // As HtmlResponse::renderTemplate() gives them to the same template.
            $context['page_handle'] ??= $handle;
            $context['layout_handle'] ??= $handle;
            $context['response'] ??= $resource;

            return ModuleTemplateRegistry::getTwig()->render($template, $context);
        } catch (\Throwable $e) {
            // The page still gets the data of the result, so this is all that says why it has no HTML.
            StaticLoggerBridge::error('ssr', 'delivered_result_not_drawn', [
                'resource' => $resource::class,
                'handle' => $handle,
                'template' => $template,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return '';
        }
    }

    /**
     * The template named after the handle, then the two a request looks for: the one the resource declares and the
     * layout of the handle.
     */
    private static function templateOf(object $resource, string $handle): ?string
    {
        if (ModuleTemplateRegistry::getTwig()->getLoader()->exists($handle . '.html.twig')) {
            return $handle . '.html.twig';
        }
        $declared = method_exists($resource, 'getDeclaredTemplate') ? $resource->getDeclaredTemplate() : null;
        if (is_string($declared) && $declared !== '') {
            return $declared;
        }

        $layout = ModuleTemplateRegistry::resolveLayout($handle)['template'] ?? null;

        return is_string($layout) ? $layout : null;
    }
}
