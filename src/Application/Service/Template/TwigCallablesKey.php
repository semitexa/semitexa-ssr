<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Template;

/**
 * What compiled templates take from the functions and filters they call, as a
 * short hash: part of the compiled cache key, as {@see TemplateContentKey} is.
 *
 * Twig writes a call of a function into the compiled template as a call of the
 * method behind it, by name, with the arguments its options and parameters ask
 * for. Twig's own key says nothing of that before 3.32, and since then not what
 * a constant named as a default holds. After an upgrade that registered the name
 * with another method, a page compiled before went on calling the old one: a rule
 * put into a wrapper was passed by, a method that was gone was a 500, until
 * cache:clear (tk-compiled-template-outlives-its-function).
 */
final class TwigCallablesKey
{
    /** The options that are code Twig runs while it compiles a page. */
    private const RUN_WHILE_COMPILING = ['is_safe_callback', 'parser_callable', 'node_class'];

    /**
     * The functions with such an option. What the code answers is in the page, and may hang on anything: no key says
     * whether it would answer the same today, so a page compiled with it is not kept.
     *
     * @param array<string, array{callback: callable, options: array<string, mixed>}> $functions
     * @return list<string>
     */
    public static function decidedWhileCompiling(array $functions): array
    {
        return array_keys(array_filter(
            $functions,
            static fn (array $function): bool => array_filter(array_intersect_key($function['options'], array_flip(self::RUN_WHILE_COMPILING))) !== [],
        ));
    }

    /**
     * @param array<string, array{callback: callable, options: array<string, mixed>}> $functions
     * @param array<string, callable>                                                  $filters
     */
    public static function of(array $functions, array $filters): string
    {
        // The order they were registered in says nothing about a template.
        ksort($functions);
        ksort($filters);
        $said = [];
        foreach ($functions as $name => $function) {
            $said[] = ['function', $name, self::callable($function['callback']), self::value($function['options'])];
        }
        foreach ($filters as $name => $filter) {
            $said[] = ['filter', $name, self::callable($filter)];
        }

        return hash('xxh128', serialize($said));
    }

    /** @return list<mixed> the method called, whether it can be called by its name, and its parameters */
    private static function callable(callable $callable): array
    {
        $function = new \ReflectionFunction(\Closure::fromCallable($callable));
        $class = $function->getClosureCalledClass()?->getName();
        // One written in place has no name to call: Twig asks for it at each call.
        $named = !str_contains($function->getName(), '{closure');
        $method = $named && $class !== null && method_exists($class, $function->getName())
            ? new \ReflectionMethod($class, $function->getName())
            : null;

        return [
            $named ? ($class === null ? '' : self::nameOf($class) . '::') . $function->getName() : 'closure',
            $method === null ? '' : implode(' ', \Reflection::getModifierNames($method->getModifiers())),
            ...array_map(self::parameter(...), $function->getParameters()),
        ];
    }

    /** @return array{string, mixed} the parameter as it is declared, and the value Twig writes for one a template leaves out */
    private static function parameter(\ReflectionParameter $parameter): array
    {
        $declared = (string) $parameter;
        // An object is made anew at each call, and no page can hold it. Asked for here, its constructor would run.
        $isMade = preg_match("/(?<!\\$)\\bnew /", (string) preg_replace("/'(?:[^'\\\\]|\\\\.)*'/s", '', $declared)) === 1;
        try {
            $default = $parameter->isDefaultValueAvailable() && !$isMade ? self::value($parameter->getDefaultValue()) : null;
        } catch (\Throwable) {
            // It names a constant nobody defined: the call fails, and says so, where a template makes it.
            $default = null;
        }

        return [$declared, $default];
    }

    private static function value(mixed $value): mixed
    {
        return match (true) {
            is_array($value) => array_map(self::value(...), $value),
            $value instanceof \Closure => self::callable($value),
            is_object($value) => self::nameOf($value::class),
            default => $value,
        };
    }

    /** PHP ends the name of a class written in place with a number of the process: every worker would have a key of its own. */
    private static function nameOf(string $class): string
    {
        return explode("\0", $class, 2)[0];
    }
}
