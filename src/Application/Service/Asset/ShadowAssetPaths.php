<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Asset;

use Semitexa\Core\Security\AppSecret;
use Semitexa\Core\Server\ShadowHosts;

/**
 * Where a module's static files are served on a shadow host (tk-shadow-ssr-plain-render).
 *
 * `/assets/<module>/...` names the package a page is built from, and on a
 * shadow host nothing may: the 39 asset URLs of the demo home named
 * platform-ui, showcase-kit and the rest. There a module's files are served at
 * `/_/<id>/...` instead, the id the first 10 hex of an HMAC of the module name
 * under a key derived from APP_SECRET: stable across workers and restarts,
 * and no list of package names guesses it.
 *
 * The same request on any other host keeps `/assets/<module>/...`: a shadow
 * host is the only one that asks.
 */
final class ShadowAssetPaths
{
    public const PREFIX = '/_/';

    /**
     * The stylesheet bundles' own id, not the 'ssr' module's: a bundle URL
     * would otherwise publish the id that opens ssr's runtime and templates
     * (Fable on the slice's first draft). Only bundle files are served by it.
     * The NUL keeps it from being any module's name.
     */
    public const BUNDLES = "\0bundles";

    private const ID_LENGTH = 10;

    /** @var array<string, string> module => id, under the key below */
    private static array $ids = [];

    private static ?string $idsUnder = null;

    /** Is the running request on a shadow host? */
    public static function active(): bool
    {
        return ShadowHosts::current() !== null;
    }

    /** The neutral URL of a module's file, `/_/<id>/<path>`. */
    public static function url(string $module, string $path): string
    {
        return self::PREFIX . self::id($module) . '/' . ltrim($path, '/');
    }

    public static function id(string $module): string
    {
        $key = AppSecret::derive(AppSecret::current(), 'shadow-asset-path');
        if (self::$idsUnder !== $key) {
            self::$ids = [];
            self::$idsUnder = $key;
        }

        return self::$ids[$module] ??= substr(hash_hmac('sha256', $module, $key), 0, self::ID_LENGTH);
    }

    /**
     * The module an id names, among those with static files, or null. Every
     * module's id is computed once per worker; an unknown id walks them all
     * and finds nothing, which is the neutral 404.
     */
    public static function moduleFor(string $id): ?string
    {
        if (strlen($id) !== self::ID_LENGTH || !ctype_xdigit($id)) {
            return null;
        }
        foreach (ModuleAssetRegistry::moduleNames() as $module) {
            if (hash_equals(self::id($module), $id)) {
                return $module;
            }
        }

        return null;
    }

    /** For tests that change APP_SECRET between cases. */
    public static function reset(): void
    {
        self::$ids = [];
        self::$idsUnder = null;
    }
}
