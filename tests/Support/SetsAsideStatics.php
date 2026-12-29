<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Support;

/**
 * Gives a test static entry points of its own: what the process has in them is set aside untouched, and put back after.
 *
 * All the tests of a workspace run in one process, and any of them may have connected these to the project's services,
 * as a worker does. A reset() then empties a service the container goes on giving out, and what a test registers is
 * looked for in the project's.
 */
trait SetsAsideStatics
{
    /** @var list<array{\ReflectionProperty, mixed}> */
    private array $staticsSetAside = [];

    /** @param list<array{class-string, string}> $statics nullable properties: each is null for the test */
    private function setAsideStatics(array $statics): void
    {
        foreach ($statics as [$class, $name]) {
            $property = new \ReflectionProperty($class, $name);
            $this->staticsSetAside[] = [$property, $property->getValue()];
            $property->setValue(null, null);
        }
    }

    private function putBackStatics(): void
    {
        foreach ($this->staticsSetAside as [$property, $value]) {
            $property->setValue(null, $value);
        }
        $this->staticsSetAside = [];
    }
}
