<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\I18n;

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
 * queue worker or a command draws names none, and its events are answered as the request says.
 * The deferred parts of a page have its language recorded beside them. The stream says its page's
 * in a parameter, which anyone can write, so it is one the site supports.
 */
final class PageLanguage
{
    /** The meta a page with a live stream names its language in, for the client to open the stream with. */
    public const META = 'semitexa-ui-locale';

    /** The claim of a signed context that names the language it was signed in. */
    public const CLAIM = 'lc';

    /** The language a request was given, or null outside one: there it is the default, which nobody chose. */
    public static function current(): ?string
    {
        return LocaleContextStore::getSupportedLocales() === [] ? null : LocaleContextStore::getLocale();
    }

    /** @param mixed $recorded what the server wrote down itself: the claim of a verified context, a deferred request's language; none changes nothing */
    public static function restore(mixed $recorded): void
    {
        if (is_string($recorded) && $recorded !== '') {
            LocaleContextStore::setLocale($recorded);
        }
    }

    public static function ofStream(string $locale): void
    {
        if (in_array($locale, LocaleContextStore::getSupportedLocales(), true)) {
            LocaleContextStore::setLocale($locale);
        }
    }
}
