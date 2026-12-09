<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Asset;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Server\ShadowHosts;
use Semitexa\Core\Support\CoroutineLocal;
use Semitexa\Ssr\Application\Service\Asset\ShadowMarkup;
use Semitexa\Ssr\Application\Service\Layout\PageDocumentFinalizer;

/**
 * A shadow host's page names no framework in its attributes either
 * (tk-shadow-ssr-plain-render, slice 3): shadow:probe failed every page on
 * `data-ui-` and `data-ssr-`, and platform-ui's stylesheets select by those
 * names, so they are renamed in tags and stylesheets alike, not dropped.
 */
final class ShadowMarkupTest extends TestCase
{
    /** ShadowHosts' coroutine-local entry; only it is changed and put back. */
    private const SHADOW_HOST_KEY = 'semitexa.shadow_host';

    private mixed $previousShadowHost = null;

    private string|false $previousSecret = false;

    protected function setUp(): void
    {
        $this->previousShadowHost = CoroutineLocal::get(self::SHADOW_HOST_KEY);
        CoroutineLocal::set(self::SHADOW_HOST_KEY, null);
        $this->previousSecret = getenv('APP_SECRET');
        putenv('APP_SECRET=shadow-markup-test-secret-0123456789abcdef');
        ShadowMarkup::reset();
    }

    protected function tearDown(): void
    {
        CoroutineLocal::set(self::SHADOW_HOST_KEY, $this->previousShadowHost);
        $this->previousSecret === false ? putenv('APP_SECRET') : putenv('APP_SECRET=' . $this->previousSecret);
        ShadowMarkup::reset();
    }

    #[Test]
    public function the_token_is_neutral_stable_and_the_apps_own(): void
    {
        $token = ShadowMarkup::token();
        self::assertMatchesRegularExpression('/^k[0-9a-f]{5}$/', $token);
        self::assertSame($token, ShadowMarkup::token());

        putenv('APP_SECRET=another-app-secret-0123456789abcdef0123');
        self::assertNotSame($token, ShadowMarkup::token(), 'two apps do not share a marker');
    }

    #[Test]
    public function attribute_names_in_tags_are_renamed_and_text_is_not(): void
    {
        $prefix = 'data-' . ShadowMarkup::token() . '-';
        $html = '<div data-ui-component="button" data-ui-part=\'label\' class="x"><span data-ssr-slot=a>'
            . 'Read about data-ui-component here</span><input data-ui-field-name="q"/></div>';

        $out = ShadowMarkup::html($html);

        self::assertSame(
            '<div ' . $prefix . 'component="button" ' . $prefix . 'part=\'label\' class="x"><span ' . $prefix . 'slot=a>'
            . 'Read about data-ui-component here</span><input ' . $prefix . 'field-name="q"/></div>',
            $out,
        );
        self::assertSame('<p data-other="data-ui-x">no</p>', ShadowMarkup::html('<p data-other="data-ui-x">no</p>'), 'a value is not a name');
    }

    #[Test]
    public function stylesheet_selectors_get_the_same_names(): void
    {
        $prefix = '[data-' . ShadowMarkup::token() . '-';

        self::assertSame(
            $prefix . 'component="button"]{color:red}' . $prefix . 'primitive~="stack"] ' . $prefix . 'part]{gap:1px}.data-ui-x{}',
            ShadowMarkup::css('[data-ui-component="button"]{color:red}[ data-ui-primitive~="stack"] [data-ssr-part]{gap:1px}.data-ui-x{}'),
        );
    }

    #[Test]
    public function the_page_finalizer_renames_on_a_shadow_host_only(): void
    {
        $page = '<html><head></head><body><div data-ui-component="card">x</div></body></html>';

        self::assertStringContainsString('data-ui-component="card"', PageDocumentFinalizer::finalize($page), 'another host keeps its names');

        ShadowHosts::enter('landing.test');
        $shadow = PageDocumentFinalizer::finalize($page);
        self::assertStringContainsString('data-' . ShadowMarkup::token() . '-component="card"', $shadow);
        self::assertStringNotContainsString('data-ui-', $shadow);
    }
}
