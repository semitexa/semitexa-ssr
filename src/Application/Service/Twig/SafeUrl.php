<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Twig;

/**
 * A URL a template prints right after the opener of a URL attribute (href,
 * src, action, formaction, ...) cannot run script: a javascript: or vbscript: URL, or a
 * data: URL of a type a browser could run (HTML, SVG, XML, script), becomes
 * `about:invalid`. Image (not SVG), video and audio data: URLs pass anywhere:
 * a browser never runs them, not even as a script's src. SVG passes only where
 * it is displayed, never navigated to (`$media`: the src of an <img>, a
 * poster). Plain text, CSV, JSON, PDF and octet-stream pass only as a link's
 * target (`$download`: the href of an <a> or <area>), because a classic
 * <script src> runs a text/plain response. Anything else is
 * returned as it came, a Twig\Markup included, so escaping still applies (or
 * is still skipped for a value already marked safe).
 *
 * The scheme is read the way a browser reads it: numeric character
 * references decoded with or without their `;` (C0 controls included), named
 * ones too (the attribute's own escaping, or e('html_attr') applied first),
 * ASCII whitespace and control characters dropped, case ignored.
 */
final class SafeUrl
{
    public const FILTER = 'semitexa_safe_url';

    public const INERT = 'about:invalid';

    /** data: types a browser displays but never runs, wherever they are loaded. */
    private const MEDIA_DATA = '#^data:(image/(png|gif|jpe?g|webp|avif|bmp|x-icon|vnd\.microsoft\.icon)|video/[a-z0-9.+-]+|audio/[a-z0-9.+-]+)[;,]#';

    /** data: types fine to download from a link, but run by a classic <script src>. */
    private const DOWNLOAD_DATA = '#^data:(text/(plain|csv)|application/(json|pdf|octet-stream))[;,]#';

    /** SVG as data: runs script when navigated to or framed, not as an image. */
    private const SVG_DATA = '#^data:image/svg\+xml[;,]#';

    public static function filter(mixed $value, bool $media = false, bool $download = false): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }
        if (!is_string($value) && !$value instanceof \Stringable) {
            return $value;
        }

        return self::isDangerous((string) $value, $media, $download) ? self::INERT : $value;
    }

    public static function isDangerous(string $url, bool $media = false, bool $download = false): bool
    {
        // html_entity_decode() skips a numeric reference without its `;` and
        // one naming a C0 control; a browser decodes both (`&#106avascript:`).
        $numeric = (string) preg_replace_callback(
            '/&#(?:x([0-9a-f]+)|([0-9]+));?/i',
            static function (array $m): string {
                $code = $m[1] !== '' ? hexdec($m[1]) : (int) $m[2];
                $code = is_int($code) && $code > 0 && $code <= 0x10FFFF ? $code : 0xFFFD;

                return mb_chr($code, 'UTF-8') ?: "\u{FFFD}";
            },
            $url,
        );
        $decoded = html_entity_decode($numeric, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // A browser strips leading and trailing C0 controls and spaces, and
        // removes tabs and newlines anywhere, before it reads the scheme.
        $normalized = strtolower((string) preg_replace('/[\x00-\x20\x7F]+/', '', $decoded));

        if (preg_match('#^([a-z][a-z0-9+.\-]*):#', $normalized, $m) !== 1) {
            return false;
        }

        if ($m[1] !== 'data') {
            return $m[1] === 'javascript' || $m[1] === 'vbscript';
        }
        // The type is read as a fetch reads it: only tabs and newlines go, and
        // the ends are trimmed. A space inside it (`data:im age/png,...`) makes
        // the type invalid, served as text/plain, so it must not match here.
        // Both readings must name an allowed type: decoded, as a browser reads
        // an attribute, and as written, which is what reaches the browser when
        // the value is escaped (`data:image&sol;png` arrives as that text and a
        // fetch types it text/plain).
        return !self::allowedType($decoded, $media, $download)
            || !self::allowedType($url, $media, $download);
    }

    private static function allowedType(string $url, bool $media, bool $download): bool
    {
        $type = strtolower(trim((string) preg_replace('/[\t\n\r]+/', '', $url), "\x00..\x20"));

        return preg_match(self::MEDIA_DATA, $type) === 1
            || ($media && preg_match(self::SVG_DATA, $type) === 1)
            || ($download && preg_match(self::DOWNLOAD_DATA, $type) === 1);
    }
}
