<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Isomorphic;

use Semitexa\Core\Server\SwooleBootstrap;
use Semitexa\Ssr\Application\Service\Asset\ShadowAssetPaths;
use Semitexa\Ssr\Configuration\IsomorphicConfig;

/**
 * Whether a page renders its deferred slots and components in full, now,
 * instead of as placeholders the deferred stream fills later. The one answer
 * HtmlResponse and LayoutRenderer both ask (each kept its own copy before).
 *
 * - On a shadow host, always: a placeholder needs semitexa-twig.js, data-ssr-*
 *   and the /__semitexa_kiss stream, which names the framework and which a
 *   shadow host never opens (tk-shadow-ssr-plain-render).
 * - For a crawler (by User-Agent) or `?_ssr_full=1`, while
 *   SSR_CRAWLER_FULL_RENDER is on.
 */
final class FullRender
{
    private const CRAWLERS = [
        'Googlebot', 'Bingbot', 'Slurp', 'DuckDuckBot', 'Baiduspider',
        'YandexBot', 'Sogou', 'facebot', 'ia_archiver', 'Twitterbot',
        'LinkedInBot', 'WhatsApp', 'TelegramBot',
    ];

    public static function applies(IsomorphicConfig $config): bool
    {
        if (ShadowAssetPaths::active()) {
            return true;
        }
        if (!$config->crawlerFullRender) {
            return false;
        }

        $ctx = SwooleBootstrap::getCurrentSwooleRequestResponse();
        if ($ctx === null) {
            return false;
        }

        $headers = is_array($ctx[0]->header) ? $ctx[0]->header : [];
        $query = is_array($ctx[0]->get) ? $ctx[0]->get : [];
        if (($query['_ssr_full'] ?? null) === '1') {
            return true;
        }
        $userAgent = is_string($headers['user-agent'] ?? null) ? $headers['user-agent'] : '';
        foreach (self::CRAWLERS as $pattern) {
            if (stripos($userAgent, $pattern) !== false) {
                return true;
            }
        }

        return false;
    }
}
