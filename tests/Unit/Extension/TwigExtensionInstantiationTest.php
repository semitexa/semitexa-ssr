<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Extension;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionMethod;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Container\Exception\InjectionException;
use Semitexa\Ssr\Application\Service\Extension\TwigExtensionCatalog;

/** Known by #[AsTwigExtension] alone, as an application writes it. */
final class ExtensionThatAsksForAZone
{
    #[InjectAsReadonly]
    protected \DateTimeZone $zone;

    public function zone(): \DateTimeZone
    {
        return $this->zone;
    }
}

/** A container that has never heard of the class. */
final class UnknownToTheContainer extends \RuntimeException implements NotFoundExceptionInterface {}

/**
 * How a Twig extension is built, and which container failures may be absorbed.
 *
 * The catalog builds extensions through the container so #[InjectAs*] property
 * injection runs, and falls back to `new` for the extensions the container does
 * not manage, which it gives what they ask for. The fallback has to be narrow: "the container does
 * not know this class" is the one failure `new` answers. Anything else means
 * the container KNEW it and could not build it — a collaborator that is missing,
 * a boot that raised — and building it anyway with `new` hands back an
 * extension without its dependencies, which does not fail here. It fails inside
 * a template, as a typed property accessed before initialization, naming Twig
 * instead of the wiring that actually broke.
 */
final class TwigExtensionInstantiationTest extends TestCase
{
    private function instantiate(TwigExtensionCatalog $catalog, string $class): object
    {
        $method = new ReflectionMethod(TwigExtensionCatalog::class, 'instantiate');

        return $method->invoke($catalog, $class, new \ReflectionClass($class));
    }

    private function catalogWith(ContainerInterface $container): TwigExtensionCatalog
    {
        $catalog = (new \ReflectionClass(TwigExtensionCatalog::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(TwigExtensionCatalog::class, 'container'))->setValue($catalog, $container);

        return $catalog;
    }

    /** The container is what runs property injection, so it is asked first. */
    #[Test]
    public function an_extension_the_container_manages_comes_from_the_container(): void
    {
        $managed = new \stdClass();

        $catalog = $this->catalogWith(new class ($managed) implements ContainerInterface {
            public function __construct(private object $managed) {}

            public function get(string $id): object
            {
                return $this->managed;
            }

            public function has(string $id): bool
            {
                return true;
            }
        });

        self::assertSame($managed, $this->instantiate($catalog, \stdClass::class));
    }

    /** The one absorbed failure: a static-only extension the container does not manage. */
    #[Test]
    public function an_extension_the_container_does_not_know_falls_back_to_new(): void
    {
        $catalog = $this->catalogWith(new class implements ContainerInterface {
            public function get(string $id): object
            {
                throw new UnknownToTheContainer($id);
            }

            public function has(string $id): bool
            {
                return false;
            }
        });

        self::assertInstanceOf(\stdClass::class, $this->instantiate($catalog, \stdClass::class));
    }

    /**
     * tk-verify-passes-an-extension-nobody-injects: without #[AsService] the property stayed unset, and the page that called
     * the function failed.
     */
    #[Test]
    public function an_extension_the_container_does_not_know_is_given_what_it_asks_for(): void
    {
        $zone = new \DateTimeZone('UTC');

        $extension = $this->instantiate($this->catalogWith(self::containerOf($zone)), ExtensionThatAsksForAZone::class);

        self::assertInstanceOf(ExtensionThatAsksForAZone::class, $extension);
        self::assertSame($zone, $extension->zone());
    }

    /** At boot, by the property's name, and not on a page. */
    #[Test]
    public function what_nobody_can_give_is_said_when_the_extension_is_built(): void
    {
        $this->expectException(InjectionException::class);
        $this->expectExceptionMessage(ExtensionThatAsksForAZone::class . '::$zone');

        $this->instantiate($this->catalogWith(self::containerOf(null)), ExtensionThatAsksForAZone::class);
    }

    /** A catalog put together by hand has no container to ask. */
    #[Test]
    public function an_extension_is_built_without_a_container_too(): void
    {
        self::assertInstanceOf(\stdClass::class, $this->instantiate((new \ReflectionClass(TwigExtensionCatalog::class))->newInstanceWithoutConstructor(), \stdClass::class));
    }

    /** Knows a zone, when there is one, and nothing else. */
    private static function containerOf(?\DateTimeZone $zone): ContainerInterface
    {
        return new class ($zone) implements ContainerInterface {
            public function __construct(private readonly ?\DateTimeZone $zone) {}

            public function get(string $id): object
            {
                return $this->has($id) && $this->zone !== null ? $this->zone : throw new UnknownToTheContainer($id);
            }

            public function has(string $id): bool
            {
                return $id === \DateTimeZone::class && $this->zone !== null;
            }
        };
    }

    /**
     * A container that knew the class and could not build it must not be
     * absorbed. Swallowing it produces an extension missing its collaborators
     * and moves the failure into a template, several layers from the cause.
     */
    #[Test]
    public function a_real_construction_failure_is_not_swallowed(): void
    {
        $catalog = $this->catalogWith(new class implements ContainerInterface {
            public function get(string $id): object
            {
                throw new \RuntimeException('Cannot inject FooRepository into ' . $id);
            }

            public function has(string $id): bool
            {
                return true;
            }
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot inject FooRepository');

        $this->instantiate($catalog, \stdClass::class);
    }
}
