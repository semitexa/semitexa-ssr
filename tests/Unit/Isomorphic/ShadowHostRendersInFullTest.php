<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Isomorphic;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Server\ShadowHosts;
use Semitexa\Core\Support\CoroutineLocal;
use Semitexa\Ssr\Application\Service\Http\Response\HtmlResponse;
use Semitexa\Ssr\Application\Service\Isomorphic\FullRender;
use Semitexa\Ssr\Application\Service\Layout\LayoutRenderer;
use Semitexa\Ssr\Configuration\IsomorphicConfig;

/**
 * A shadow host renders deferred slots and components in full, as for a
 * crawler (tk-shadow-ssr-plain-render, slice 2): a placeholder there would
 * need semitexa-twig.js, data-ssr-* and the /__semitexa_kiss stream, which a
 * shadow host never opens. HtmlResponse and LayoutRenderer both ask
 * FullRender::applies().
 */
final class ShadowHostRendersInFullTest extends TestCase
{
    /** ShadowHosts' coroutine-local entry; only it is changed and put back. */
    private const SHADOW_HOST_KEY = 'semitexa.shadow_host';

    private mixed $previousShadowHost = null;

    protected function setUp(): void
    {
        $this->previousShadowHost = CoroutineLocal::get(self::SHADOW_HOST_KEY);
        CoroutineLocal::set(self::SHADOW_HOST_KEY, null);
    }

    protected function tearDown(): void
    {
        CoroutineLocal::set(self::SHADOW_HOST_KEY, $this->previousShadowHost);
    }

    #[Test]
    public function another_host_defers_as_before(): void
    {
        self::assertFalse(FullRender::applies(new IsomorphicConfig(crawlerFullRender: false)));
        self::assertFalse(FullRender::applies(new IsomorphicConfig(crawlerFullRender: true)), 'no crawler asked');
    }

    #[Test]
    public function a_shadow_host_renders_in_full_even_with_crawler_full_render_off(): void
    {
        ShadowHosts::enter('landing.test');

        self::assertTrue(FullRender::applies(new IsomorphicConfig(crawlerFullRender: false)));
    }

    #[Test]
    public function both_renderers_ask_the_one_answer(): void
    {
        foreach ([HtmlResponse::class, LayoutRenderer::class] as $renderer) {
            $file = (new \ReflectionClass($renderer))->getFileName();
            self::assertIsString($file);
            $source = (string) file_get_contents($file);
            self::assertStringContainsString('FullRender::applies($config)', $source, $renderer);
            self::assertStringNotContainsString('Googlebot', $source, $renderer . ' keeps no crawler list of its own');
        }
    }
}
