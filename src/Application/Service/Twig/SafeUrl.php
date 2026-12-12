<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Twig;

/**
 * A URL a template prints at the start of a URL attribute (href, src, action,
 * formaction, ...) cannot run script: a javascript: or vbscript: URL, or a
 * data: URL of a type a browser could run (HTML, SVG, XML, script), becomes
 * `about:invalid`. Media, plain text, CSV, JSON, PDF and octet-stream data:
 * URLs pass (a download link); SVG passes only where it is displayed, never
 * navigated to (`$media`: the src of an <img>, a poster). Anything else is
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

    public const JOIN = 'semitexa_safe_url_join';

    public const INERT = 'about:invalid';

    /** data: types a browser displays or downloads but never runs. */
    private const SAFE_DATA = '#^data:(image/(png|gif|jpe?g|webp|avif|bmp|x-icon|vnd\.microsoft\.icon)|video/[a-z0-9.+-]+|audio/[a-z0-9.+-]+|text/(plain|csv)|application/(json|pdf|octet-stream))[;,]#';

    /** SVG as data: runs script when navigated to or framed, not as an image. */
    private const SVG_DATA = '#^data:image/svg\+xml[;,]#';

    public static function filter(mixed $value, bool $media = false): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }
        if (!is_string($value) && !$value instanceof \Stringable) {
            return $value;
        }

        return self::isDangerous((string) $value, $media) ? self::INERT : $value;
    }

    /**
     * A whole URL attribute value, as the visitor collected it: the
     * template's own text and its prints, each print already HTML-escaped the
     * way autoescape would have done it (`href="{{ a }}{{ b }}"`,
     * `href="{{ scheme }}:{{ rest }}"`). Checked as the browser will read it
     * once every part is printed, so neither an empty first print nor a
     * scheme split across prints gets past.
     *
     * @param list<mixed> $parts HTML
     */
    public static function join(bool $media, array $parts = []): \Twig\Markup
    {
        $html = '';
        foreach ($parts as $part) {
            $html .= self::printable($part);
        }

        return new \Twig\Markup(self::isDangerous($html, $media) ? self::INERT : $html, 'UTF-8');
    }

    private static function printable(mixed $value): string
    {
        return match (true) {
            $value === null, $value === false => '',
            $value === true => '1',
            is_scalar($value), $value instanceof \Stringable => (string) $value,
            default => '',
        };
    }

    public static function isDangerous(string $url, bool $media = false): bool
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

        return match ($m[1]) {
            'javascript', 'vbscript' => true,
            'data' => preg_match(self::SAFE_DATA, $normalized) !== 1
                && !($media && preg_match(self::SVG_DATA, $normalized) === 1),
            default => false,
        };
    }
}
