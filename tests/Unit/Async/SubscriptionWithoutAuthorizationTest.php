<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Async;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Attribute\AbstractPayloadRoute;
use Semitexa\Core\Attribute\WatchScopes;
use Semitexa\Core\Discovery\AttributeDiscovery;
use Semitexa\Core\Discovery\HandlerRegistry;
use Semitexa\Core\Discovery\RouteRegistry;
use Semitexa\Ssr\Application\Service\Async\PipelineSubscriptionFactory;

/**
 * tk-authorization-absent-gates-refuse: the subscription factory never
 * authorizes. It builds a subscription only for a route the registry holds,
 * and the re-run pipeline authorizes each tick as HTTP does. With
 * semitexa/authorization absent, #[AsProtectedPayload] (its class) cannot
 * load, and discovery asks for route attributes by AbstractPayloadRoute, so
 * such a payload is never a route and the factory has nothing to subscribe.
 * Refused by not existing, never served as public.
 */
final class SubscriptionWithoutAuthorizationTest extends TestCase
{
    #[Test]
    public function a_payload_whose_access_attribute_cannot_load_is_no_route(): void
    {
        $class = new \ReflectionClass(ProtectedFeedWithoutAuthorizationProbe::class);
        $names = array_map(static fn (\ReflectionAttribute $a): string => $a->getName(), $class->getAttributes());
        self::assertContains('Semitexa\\NotInstalled\\Attribute\\AsProtectedPayload', $names, 'the attribute is there by name');
        self::assertFalse(class_exists('Semitexa\\NotInstalled\\Attribute\\AsProtectedPayload'));

        // The query AttributeDiscovery::collectPayloadMetadata() makes.
        self::assertSame([], $class->getAttributes(AbstractPayloadRoute::class, \ReflectionAttribute::IS_INSTANCEOF));
    }

    #[Test]
    public function a_route_the_registry_does_not_hold_gets_no_subscription(): void
    {
        $asked = new \ArrayObject();
        $routes = new class ($asked) extends RouteRegistry {
            /** @param \ArrayObject<int, string> $asked */
            public function __construct(private \ArrayObject $asked)
            {
            }

            public function findByName(string $name): ?array
            {
                $this->asked->append($name);

                return null;
            }
        };
        $discovery = new class () extends AttributeDiscovery {
            public function __construct()
            {
            }

            public function getHandlerRegistry(): HandlerRegistry
            {
                return new HandlerRegistry();
            }
        };

        $attachment = (new PipelineSubscriptionFactory())
            ->withDiscovery($routes, $discovery, null)
            ->build(
                sessionId: 'sess-probe',
                streamingId: 'stream-probe',
                routePath: '/probe/protected-feed',
                routeMethod: 'GET',
                requestSnapshot: [],
                routeName: 'probe.protected-feed',
            );

        self::assertSame(['probe.protected-feed'], $asked->getArrayCopy(), 'the registry was asked');
        self::assertNull($attachment);
    }
}

/** A protected feed as it reads with semitexa/authorization not installed. */
#[\Semitexa\NotInstalled\Attribute\AsProtectedPayload(path: '/probe/protected-feed', methods: ['GET'], name: 'probe.protected-feed')]
#[WatchScopes('probe_rows')]
class ProtectedFeedWithoutAuthorizationProbe
{
}
