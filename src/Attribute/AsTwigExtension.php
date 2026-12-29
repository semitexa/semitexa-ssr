<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Attribute;

use Attribute;
use Semitexa\Core\Attribute\Capability;

#[Capability(
    id: 'ssr.twig-extension',
    summary: 'Registers a class as a Twig extension by discovery, with no boot-time wiring.',
    useWhen: 'Templates need a new function or filter.',
    avoidWhen: 'The logic belongs in a handler or resource; template helpers that carry business rules are hard to test.',
    replaces: [
        'registering the extension manually during server boot',
    ],
    usage: <<<'USAGE'
        #[AsTwigExtension]
        final class MoneyTwigExtension
        {
            public function registerFunctions(): void
            {
                TwigExtensionRegistry::registerFunction('money', self::money(...));
            }

            public static function money(int $cents): string
            {
                return number_format($cents / 100, 2);
            }
        }

        // In a template:
        {{ money(order.total) }}

        // registerFilters() and TwigExtensionRegistry::registerFilter() work the same way.
        // What it needs it asks for with #[InjectAsReadonly]. #[Config] and #[InjectAsMutable]
        // are filled in a service only: add #[AsService] for them.
        USAGE,
)]
/**
 * Marks a class whose `registerFunctions()` / `registerFilters()` the catalog
 * calls once at boot.
 *
 * An extension that needs a COLLABORATOR takes it through an
 * `#[InjectAsReadonly]` property. One that nobody can give is an error in the
 * log at boot, and the extension's functions are not there. `#[Config]` and
 * `#[InjectAsMutable]` are filled in a service only: such an extension carries
 * `#[AsService]` too.
 *
 * Most extensions need nothing and are right to declare nothing: the functions
 * they expose reach request state through a per-coroutine store rather than a
 * dependency.
 *
 * @api
 */
#[Attribute(Attribute::TARGET_CLASS)]
class AsTwigExtension
{
    public function __construct() {}
}
