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
     * A tag: a name, then text, quoted values and unquoted ones (`=it's`),
     * so a `>` inside a quoted value does not end it (Fable on ssr#215).
     */
    private const ATTRS = '(?:[^>"\'=]++|=\s*+(?:"[^"]*+"|\'[^\']*+\'|[^\s>]*+)|["\'])*+';

    private const TAG = '<[a-zA-Z]' . self::ATTRS . '>';

    /**
     * A CSS comment, read without backtracking: a lazy `.*?` over a long
     * body ran into pcre.backtrack_limit (CodeRabbit, ssr#215).
     */
    private const CSS_COMMENT = '/\*(?:[^*]++|\*(?!/))*+\*/';

    /**
     * `data-ui-` and `data-ssr-` attribute names inside the page's tags.
     * Values and the text between tags are left alone: an article about
     * data-ui- stays as written, and so do a comment and a textarea's and a
     * script's contents (only their own tags are renamed). A `<style>` block's
     * selectors are renamed as a stylesheet's are.
     */
    public static function html(string $html): string
    {
        $out = preg_replace_callback(
            // The raw-text elements' opening tags read values as TAG does, an
            // unquoted `title=it's` included (CodeRabbit, ssr#215).
            // Comments and raw-text bodies are read possessively, up to their
            // end: a lazy `.*?` over a script of a megabyte ran into
            // pcre.backtrack_limit and left the whole page unrenamed.
            '~<!--(?:[^-]++|-(?!->))*+-->'
                . '|<(script|textarea)\b(' . self::ATTRS . ')>((?:[^<]++|<(?!/\1\s*+>))*+)(</\1\s*+>)'
                . '|<style\b(' . self::ATTRS . ')>((?:[^<]++|<(?!/style\s*+>))*+)(</style\s*+>)'
                . '|' . self::TAG . '~is',
            static function (array $m): string {
                if (str_starts_with($m[0], '<!--')) {
                    $tag = $m[0];
                } elseif ($m[1] !== null) {
                    $tag = '<' . $m[1] . self::names($m[2] ?? '') . '>' . ($m[3] ?? '') . ($m[4] ?? '');
                } elseif ($m[7] !== null) {
                    $tag = '<style' . self::names($m[5] ?? '') . '>' . self::css($m[6] ?? '') . $m[7];
                } else {
                    $tag = self::names($m[0]);
                }

                // Never "" or "0": every match starts with "<" and a name.
                assert($tag !== '' && $tag !== '0');

                return $tag;
            },
            $html,
            -1,
            $count,
            PREG_UNMATCHED_AS_NULL,
        );

        // A PCRE failure (backtrack limit) leaves the page as it was, never empty.
        return $out ?? $html;
    }

    /**
     * The same names in a stylesheet's attribute selectors and attr() calls,
     * a CSS comment between the bracket and the name included. Strings,
     * comments and unquoted url() values are kept, as the markup's values
     * are: a selector `[title="[data-ui-x]"]` must still match the value the
     * page carries, and `url(/i/[data-ui-x].svg)` must still name its file.
     */
    public static function css(string $css): string
    {
        $prefix = 'data-' . self::token() . '-';

        return preg_replace_callback(
            '~"(?:[^"\\\\]++|\\\\.)*+"|\'(?:[^\'\\\\]++|\\\\.)*+\'|' . self::CSS_COMMENT
                . '|\burl\(\s*+(?:[^\s"\')\\\\]|\\\\.)(?:[^)\\\\]++|\\\\.)*+\)'
                . '|(\[(?:\s++|' . self::CSS_COMMENT . ')*+|\battr\((?:\s++|' . self::CSS_COMMENT . ')*+)data-(?:ui|ssr)-(?=[a-z])~is',
            static fn (array $m): string => ($m[1] ?? '') === '' ? $m[0] : $m[1] . $prefix,
            $css,
        ) ?? $css;
    }

    /** One tag's attribute names; values, quoted or not, kept as they are. */
    private static function names(string $tag): string
    {
        $prefix = 'data-' . self::token() . '-';

        return preg_replace_callback(
            '/=\s*+(?:"[^"]*+"|\'[^\']*+\'|[^\s>]*+)|(?<=[\s"\'\/])data-(?:ui|ssr)-(?=[a-z])/i',
            static fn (array $part): string => $part[0][0] === '=' ? $part[0] : $prefix,
            $tag,
        ) ?? $tag;
    }

    /** For tests that change APP_SECRET between cases. */
    public static function reset(): void
    {
        self::$token = null;
    }
}
