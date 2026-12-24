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
 * The deferred parts of a page have its language recorded beside them, and the stream names its
 * page's in a parameter.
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
}
