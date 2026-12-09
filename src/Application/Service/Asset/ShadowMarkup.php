<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Asset;

use Semitexa\Core\Security\AppSecret;

/**
 * The framework's attribute names on a shadow host (tk-shadow-ssr-plain-render,
 * slice 3).
 *
 * platform-ui and ssr mark their markup `data-ui-*` and `data-ssr-*`, and the
 * stylesheets select by them (`[data-ui-component=...]`, 72 selectors each for
 * component and primitive): dropping them unstyles the page, keeping them
 * names the framework. On a shadow host both prefixes become `data-<token>-`
 * in the page's tags and in every stylesheet served at a neutral path
 * (StaticAssetHandler), bundled or not, so the styles still match. The token comes from an HMAC under APP_SECRET, like the asset ids:
 * one per app, so two Semitexa sites do not share a marker either.
 *
 * Scripts are not rewritten: a component that needs the client runtime reads
 * `data-ui-*` and does not belong on a shadow page.
 */
final class ShadowMarkup
{
    /** @var array{0: string, 1: string}|null [key the token was made under, token] */
    private static ?array $token = null;

    /** `k` and five hex digits: a name no framework claims, the same in every worker. */
    public static function token(): string
    {
        $key = AppSecret::derive(AppSecret::current(), 'shadow-markup');
        if (self::$token === null || self::$token[0] !== $key) {
            self::$token = [$key, 'k' . substr(hash_hmac('sha256', 'data-attributes', $key), 0, 5)];
        }

        return self::$token[1];
    }

    /**
     * `data-ui-` and `data-ssr-` attribute names inside the page's tags. Text
     * between tags and quoted values are left alone: an article about
     * data-ui- stays as written.
     */
    public static function html(string $html): string
    {
        $prefix = 'data-' . self::token() . '-';

        return (string) preg_replace_callback(
            '/<[a-zA-Z][^>]*>/',
            // A quoted value is matched whole and kept: only names are renamed.
            static fn (array $tag): string => (string) preg_replace_callback(
                '/"[^"]*"|\'[^\']*\'|(?<=\s)data-(?:ui|ssr)-(?=[a-z])/',
                static fn (array $part): string => $part[0][0] === '"' || $part[0][0] === "'" ? $part[0] : $prefix,
                $tag[0],
            ),
            $html,
        );
    }

    /** The same names in a stylesheet's attribute selectors. */
    public static function css(string $css): string
    {
        return (string) preg_replace('/\[\s*data-(?:ui|ssr)-(?=[a-z])/', '[data-' . self::token() . '-', $css);
    }

    /** For tests that change APP_SECRET between cases. */
    public static function reset(): void
    {
        self::$token = null;
    }
}
