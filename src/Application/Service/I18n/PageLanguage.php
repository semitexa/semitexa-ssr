<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\I18n;

use Semitexa\Core\Queue\QueuedOrigin;
use Semitexa\Locale\Context\LocaleContextStore;

/**
 * The language of a page, for what the page asks the server afterwards.
 *
 * With the language in the address (`/uk/orders`) those requests name none: an event goes to
 * /__semitexa_hug and the live stream to /__semitexa_kiss, where the locale phase leaves the
 * default language. A component drawn in Ukrainian came back in English after its first click,
 * its links without the prefix, and so did what a live feed sent.
 *
 * An event says the language in its signed context: the one its component was drawn in. What a
 * command draws names none, and its events are answered as the request says. A job takes the
 * language of the page that queued it, and its reply is drawn in it.
 * The deferred parts of a page have its language recorded beside them, and the stream names its
 * page's in a parameter.
 */
final class PageLanguage
{
    /** The meta a page with a live stream names its language in, for the client to open the stream with. */
    public const META = 'semitexa-ui-locale';

    /** The claim of a signed context that names the language it was signed in. */
    public const CLAIM = 'lc';

    /** What a job keeps of the page that queued it, by this name in {@see QueuedOrigin}. */
    public const QUEUED_ORIGIN = 'ssr.page_language';

    /** The language a request was given, or null outside one: there it is the default, which nobody chose. */
    public static function current(): ?string
    {
        return LocaleContextStore::getSupportedLocales() === [] ? null : LocaleContextStore::getLocale();
    }

    /**
     * Goes on in the language of the page. Only one the site has now: anyone can write the stream's
     * parameter, and a page left open would keep a language its site has given up, for every answer
     * signs the context of the next event.
     *
     * @param mixed $named by a verified context, a deferred request's record, a stream; anything else changes nothing
     */
    public static function restore(mixed $named): void
    {
        if (in_array($named, LocaleContextStore::getSupportedLocales(), true)) {
            LocaleContextStore::setLocale($named);
        }
    }

    /**
     * For a job this page queues: its language, the one a missing translation falls back to, and
     * what a link is made with. Null outside a request, as {@see current()}.
     *
     * @return array{locale: string, fallback: string, default: string, supported: string, prefix: bool}|null
     */
    public static function queued(): ?array
    {
        return self::current() === null ? null : [
            'locale' => LocaleContextStore::getLocale(),
            'fallback' => LocaleContextStore::getFallbackLocale(),
            'default' => LocaleContextStore::getDefaultLocale(),
            'supported' => implode(',', LocaleContextStore::getSupportedLocales()),
            'prefix' => LocaleContextStore::isUrlPrefixEnabled(),
        ];
    }

    /**
     * Draws a job's reply in the language of the page that queued it. The worker knows none but the
     * site's default, and the contexts signed in such a reply said that one for every later click.
     *
     * Only the drawing. The job itself runs in the site's language: a letter it sends to the staff
     * does not follow the visitor.
     *
     * @template T
     * @param \Closure(): T $draw
     * @return T
     */
    public static function ofTheQueuingPage(\Closure $draw): mixed
    {
        $page = QueuedOrigin::get(self::QUEUED_ORIGIN) ?? [];
        [$locale, $fallback, $default, $supported] = [$page['locale'] ?? null, $page['fallback'] ?? null, $page['default'] ?? null, $page['supported'] ?? null];
        if (!is_string($locale) || !is_string($fallback) || !is_string($default) || !is_string($supported)) {
            return $draw();
        }
        $before = [
            LocaleContextStore::getLocale(),
            LocaleContextStore::getFallbackLocale(),
            LocaleContextStore::getDefaultLocale(),
            implode(',', LocaleContextStore::getSupportedLocales()),
        ];
        $prefixBefore = LocaleContextStore::isUrlPrefixEnabled();
        self::use([$locale, $fallback, $default, $supported], ($page['prefix'] ?? false) === true);
        try {
            return $draw();
        } finally {
            self::use($before, $prefixBefore);
        }
    }

    /** @param array{string, string, string, string} $languages this one, its fallback, the site's first, and all it has */
    private static function use(array $languages, bool $prefix): void
    {
        [$locale, $fallback, $default, $supported] = $languages;
        LocaleContextStore::setLocale($locale);
        LocaleContextStore::setFallbackLocale($fallback);
        LocaleContextStore::setDefaultLocale($default);
        LocaleContextStore::setSupportedLocales($supported === '' ? [] : explode(',', $supported));
        LocaleContextStore::setUrlPrefixEnabled($prefix);
    }
}
