<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Extension;

use Semitexa\Ssr\Application\Service\Routing\CurrentRequestUrl;
use Semitexa\Ssr\Application\Service\Routing\UrlGenerator;
use Semitexa\Ssr\Attribute\AsTwigExtension;

/**
 * URL functions: named-route generation, and the current request's URL in
 * relative or absolute form.
 *
 * Moved out of ModuleTemplateCatalog::registerFunctions() by
 * ep-slay-template-catalog. `current_url` and `current_absolute_url` carried a
 * byte-identical copy of the path-and-overrides logic; here the absolute form is
 * simply the relative one with an origin in front, which is what it always
 * meant.
 *
 * The origin is {@see CurrentRequestUrl::origin()}, shared with SeoMeta, which
 * makes a path-only og:image absolute with it.
 */
#[AsTwigExtension]
final class UrlTwigExtension
{
    public function registerFunctions(): void
    {
        TwigExtensionRegistry::registerFunction('url', [$this, 'route']);
        TwigExtensionRegistry::registerFunction('current_url', [$this, 'currentUrl']);
        TwigExtensionRegistry::registerFunction('current_absolute_url', [$this, 'currentAbsoluteUrl']);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function route(string $route, array $params = []): string
    {
        return UrlGenerator::to($route, $params);
    }

    /**
     * The current path, optionally with its query string replaced.
     *
     * `$overrides` REPLACES the query rather than merging into it — that is what
     * makes `current_url({page: 2})` produce a clean pagination link instead of
     * accumulating every parameter the visitor arrived with.
     *
     * @param array<string, mixed> $overrides
     */
    public function currentUrl(array $overrides = []): string
    {
        $path = CurrentRequestUrl::path();

        if ($overrides === []) {
            return $path;
        }

        $basePath = parse_url($path, PHP_URL_PATH);

        return (is_string($basePath) && $basePath !== '' ? $basePath : '/')
            . '?' . http_build_query($overrides);
    }

    /**
     * The current URL with its origin — for canonical tags, share links and
     * anything that leaves the page.
     *
     * @param array<string, mixed> $overrides
     */
    public function currentAbsoluteUrl(array $overrides = []): string
    {
        $path = $this->currentUrl($overrides);
        $origin = CurrentRequestUrl::origin();

        return $origin !== '' ? rtrim($origin, '/') . $path : $path;
    }
}
