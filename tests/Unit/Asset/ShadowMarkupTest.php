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
        $other = ShadowMarkup::token();
        self::assertMatchesRegularExpression('/^k[0-9a-f]{5}$/', $other);
        self::assertNotSame($token, $other, 'two apps do not share a marker');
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

    /** Fable's inputs on ssr#215, each one a tag the first pattern cut short or missed. */
    #[Test]
    public function every_name_in_a_tag_is_renamed_whatever_its_values_hold(): void
    {
        $p = 'data-' . ShadowMarkup::token() . '-';
        $cases = [
            '<input value=">" data-ui-field="q">' => '<input value=">" ' . $p . 'field="q">',
            '<div title="a > b" data-ui-component="card">' => '<div title="a > b" ' . $p . 'component="card">',
            '<button onclick="xs.map(x => x.id)" data-ui-command="go">' => '<button onclick="xs.map(x => x.id)" ' . $p . 'command="go">',
            '<div class="a"data-ui-x="1">' => '<div class="a"' . $p . 'x="1">',
            '<div DATA-UI-X="1">' => '<div ' . $p . 'X="1">',
            "<p title=it's data-ui-a='1' data-ui-b='2'>" => "<p title=it's " . $p . "a='1' " . $p . "b='2'>",
            '<br data-ssr-slot/>' => '<br ' . $p . 'slot/>',
        ];
        foreach ($cases as $in => $out) {
            self::assertSame($out, ShadowMarkup::html($in), $in);
        }
    }

    #[Test]
    public function a_scripts_and_a_textareas_contents_are_kept_and_a_style_block_is_renamed(): void
    {
        $p = 'data-' . ShadowMarkup::token() . '-';

        self::assertSame(
            '<script ' . $p . 'island="x">t=`<div data-ui-c="1">`</script><textarea>data-ui-x <b data-ui-y></textarea>',
            ShadowMarkup::html('<script data-ui-island="x">t=`<div data-ui-c="1">`</script><textarea>data-ui-x <b data-ui-y></textarea>'),
        );
        self::assertSame(
            '<!-- <div data-ui-old="1"> --><div ' . $p . 'new="1">',
            ShadowMarkup::html('<!-- <div data-ui-old="1"> --><div data-ui-new="1">'),
            'a comment is kept as written',
        );
        // An unquoted value with an apostrophe in the raw-text element's own tag.
        self::assertSame(
            "<script title=it's " . $p . 'island="x">t=`<b data-ui-example="1">`</script>'
                . "<textarea title=it's>data-ui-x <b data-ui-y></textarea>"
                . "<style title=it's>[" . $p . 'part]{}</style>',
            ShadowMarkup::html(
                "<script title=it's data-ui-island=\"x\">t=`<b data-ui-example=\"1\">`</script>"
                . "<textarea title=it's>data-ui-x <b data-ui-y></textarea>"
                . "<style title=it's>[data-ui-part]{}</style>",
            ),
        );
        self::assertSame(
            '<style media="all">[' . $p . 'component="card"]{color:red}</style><div ' . $p . 'component="card"></div>',
            ShadowMarkup::html('<style media="all">[data-ui-component="card"]{color:red}</style><div data-ui-component="card"></div>'),
        );
    }

    #[Test]
    public function stylesheet_selectors_get_the_same_names(): void
    {
        $prefix = '[data-' . ShadowMarkup::token() . '-';

        self::assertSame(
            $prefix . 'component="button"]{color:red}[ ' . substr($prefix, 1) . 'primitive~="stack"] ' . $prefix . 'part]{gap:1px}.data-ui-x{}',
            ShadowMarkup::css('[data-ui-component="button"]{color:red}[ data-ui-primitive~="stack"] [data-ssr-part]{gap:1px}.data-ui-x{}'),
        );
        self::assertSame('a::after{content:attr(data-' . ShadowMarkup::token() . '-label)}', ShadowMarkup::css('a::after{content:attr(data-ui-label)}'));
        // Strings and comments are kept, as the markup's values are (CodeRabbit, ssr#215).
        self::assertSame(
            $prefix . 'label="[data-ui-x]"]{content:\'[data-ssr-y]\'}/* [data-ui-z] */',
            ShadowMarkup::css('[data-ui-label="[data-ui-x]"]{content:\'[data-ssr-y]\'}/* [data-ui-z] */'),
        );
        // An unquoted url() keeps its file; a comment before a name is no shield.
        self::assertSame(
            '.x{background:url(/icons/[data-ui-x].svg)}' . $prefix . 'a]' . '[/* c */ ' . substr($prefix, 1) . 'b]{}',
            ShadowMarkup::css('.x{background:url(/icons/[data-ui-x].svg)}[data-ui-a][/* c */ data-ui-b]{}'),
        );
        // An escaped parenthesis does not end the url().
        self::assertSame(
            '.y{background:url(/icons/foo\)[data-ui-x].svg)}' . $prefix . 'c]{}',
            ShadowMarkup::css('.y{background:url(/icons/foo\)[data-ui-x].svg)}[data-ui-c]{}'),
        );
    }

    /** A lazy match over a long body ran into pcre.backtrack_limit and left the whole page unrenamed (CodeRabbit, ssr#215). */
    #[Test]
    public function a_long_script_comment_and_stylesheet_are_read_to_their_end(): void
    {
        $p = 'data-' . ShadowMarkup::token() . '-';
        $long = str_repeat('a', 1_100_000);

        self::assertSame(
            '<script>' . $long . '</script><!--' . $long . '--><div ' . $p . 'after="1">',
            ShadowMarkup::html('<script>' . $long . '</script><!--' . $long . '--><div data-ui-after="1">'),
        );
        self::assertSame('/*' . $long . '*/[' . $p . 'x]{}', ShadowMarkup::css('/*' . $long . '*/[data-ui-x]{}'));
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
