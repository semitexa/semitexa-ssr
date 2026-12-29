<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Template;

/**
 * What compiled templates take from the functions and filters they call, as a
 * short hash: part of the compiled cache key, as {@see TemplateContentKey} is.
 *
 * Twig writes a call of a function into the compiled template as a call of the
 * method behind it, by name, with the arguments its options and parameters ask
 * for, and none of that is in Twig's own key. After an upgrade that registered
 * the name with another method, a page compiled before went on calling the old
 * one: a rule put into a wrapper was passed by, a method that was gone was a
 * 500, until cache:clear (tk-compiled-template-outlives-its-function).
 */
final class TwigCallablesKey
{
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
            $said[] = ['function', $name, self::callable($function['callback']), self::option($function['options'])];
        }
        foreach ($filters as $name => $filter) {
            $said[] = ['filter', $name, self::callable($filter)];
        }

        return hash('xxh128', serialize($said));
    }

    /** @return list<string> the method called, whether it can be called by its name, and its parameters */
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
            $named ? ($class === null ? '' : $class . '::') . $function->getName() : 'closure',
            $method === null ? '' : implode(' ', \Reflection::getModifierNames($method->getModifiers())),
            ...array_map(strval(...), $function->getParameters()),
        ];
    }

    private static function option(mixed $option): mixed
    {
        return match (true) {
            is_array($option) => array_map(self::option(...), $option),
            $option instanceof \Closure => self::callable($option),
            is_object($option) => $option::class,
            default => $option,
        };
    }
}
