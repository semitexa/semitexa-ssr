<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Template;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\ModuleRegistry;
use Semitexa\Ssr\Application\Service\Extension\TwigExtensionCatalog;
use Semitexa\Ssr\Application\Service\Extension\TwigExtensionRegistry;
use Semitexa\Ssr\Application\Service\Template\ModuleTemplateCatalog;
use Semitexa\Ssr\Application\Service\Twig\SafeUrl;
use Twig\Environment as TwigEnvironment;
use Twig\Markup;

/**
 * A value a page prints right after `href="`, `src="`, `action="` (any URL
 * attribute, any quote or none) cannot carry a javascript: URL. Autoescape
 * keeps a value inside the attribute, but `javascript:...` needs no quote: a
 * profile link or a return-to parameter printed into href ran script on click
 * (idea-twig-url-attribute-refuses-script-scheme).
 *
 * The rule is the text right before the print, nothing more: see
 * UrlAttributeNodeVisitor for what is outside it.
 */
final class UrlAttributeCannotRunScriptTest extends TestCase
{
    // verify:accept-test-change ssr#220 scope cut after five review rounds: the cross-node HTML scanner, the value capture (semitexa_safe_url_join) and the compile-time refusals were removed; the narrower contract keeps its own cases.
    private ?TwigExtensionCatalog $extensionsBefore = null;

    private TwigEnvironment $twig;

    protected function setUp(): void
    {
        $this->extensionsBefore = TwigExtensionRegistry::getCatalog();
        $discovery = new class () extends ClassDiscovery {
            public function __construct()
            {
            }

            public function initialize(): void
            {
            }

            public function findClassesWithAttribute(string $attributeClass): array
            {
                return [];
            }
        };
        $extensions = new TwigExtensionCatalog();
        $extensions->setClassDiscovery($discovery);
        TwigExtensionRegistry::setCatalog($extensions);

        $catalog = new ModuleTemplateCatalog();
        $catalog->setModuleRegistry(new ModuleRegistry());
        $this->twig = $catalog->getTwig();
        // Compile every case afresh: a template compiled by another version of
        // the visitor must not answer for this one.
        $this->twig->setCache(false);
    }

    protected function tearDown(): void
    {
        TwigExtensionRegistry::setCatalog($this->extensionsBefore);
    }

    private const JS = 'javascript:alert(1)';

    private const SVG = 'data:image/svg+xml;base64,PHN2Zy8+';

    /** @return iterable<string, array{string}> */
    public static function scriptUrls(): iterable
    {
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'upper case' => ['JavaScript:alert(1)'];
        yield 'leading space and tab inside' => [" \tjava\tscript:alert(1)"];
        yield 'vbscript' => ['vbscript:msgbox(1)'];
        yield 'html document as data' => ['data:text/html,<script>alert(1)</script>'];
        yield 'svg as data' => ['data:image/svg+xml,<svg onload=alert(1)>'];
    }

    #[Test]
    #[DataProvider('scriptUrls')]
    public function a_script_url_printed_right_after_the_opener_renders_inert(string $url): void
    {
        self::assertSame('<a href="about:invalid">x</a>', $this->render('<a href="{{ link }}">x</a>', ['link' => $url]));
    }

    /** @return iterable<string, array{string, string}> */
    public static function openers(): iterable
    {
        yield 'double quotes' => ['<a href="{{ u }}">x</a>', '<a href="about:invalid">x</a>'];
        yield 'single quotes' => ["<a href='{{ u }}'>x</a>", "<a href='about:invalid'>x</a>"];
        yield 'no quotes' => ['<a href={{ u }}>x</a>', '<a href=about:invalid>x</a>'];
        yield 'spaces around the equals sign' => ['<a href = "{{ u }}">x</a>', '<a href = "about:invalid">x</a>'];
        yield 'upper case' => ['<A HREF="{{ u }}">x</A>', '<A HREF="about:invalid">x</A>'];
        yield 'on its own line' => ["<a\n    href=\"{{ u }}\">x</a>", "<a\n    href=\"about:invalid\">x</a>"];
        yield 'src of an image' => ['<img src="{{ u }}">', '<img src="about:invalid">'];
        yield 'src of a script' => ['<script src="{{ u }}"></script>', '<script src="about:invalid"></script>'];
        yield 'action' => ['<form action="{{ u }}"></form>', '<form action="about:invalid"></form>'];
        yield 'formaction' => ['<button formaction="{{ u }}"></button>', '<button formaction="about:invalid"></button>'];
        yield 'xlink:href' => ['<use xlink:href="{{ u }}"/>', '<use xlink:href="about:invalid"/>'];
        yield 'poster' => ['<video poster="{{ u }}"></video>', '<video poster="about:invalid"></video>'];
        yield 'cite' => ['<q cite="{{ u }}">x</q>', '<q cite="about:invalid">x</q>'];
        yield 'background' => ['<body background="{{ u }}">', '<body background="about:invalid">'];
        yield 'ping' => ['<a ping="{{ u }}">x</a>', '<a ping="about:invalid">x</a>'];
        yield 'data of an object' => ['<object data="{{ u }}"></object>', '<object data="about:invalid"></object>'];
        yield 'after other attributes' => ['<a class="b" title="1 > 0" href="{{ u }}">x</a>', '<a class="b" title="1 > 0" href="about:invalid">x</a>'];
        yield 'after a printed attribute' => ['<a title="{{ t }}" href="{{ u }}">x</a>', '<a title="T" href="about:invalid">x</a>'];
        yield 'on an element named by a print' => ['<{{ tag }} href="{{ u }}">x</a>', '<a href="about:invalid">x</a>'];
        yield 'more of the value after the print' => ['<a href="{{ u }}?x=1">x</a>', '<a href="about:invalid?x=1">x</a>'];
        yield 'an if after the print' => ['<a href="{{ u }}{% if false %}?x{% endif %}">x</a>', '<a href="about:invalid">x</a>'];
        // The print still follows `href="` in its own body.
        yield 'the whole attribute inside an if' => ['<a class="b" {% if u %}href="{{ u }}"{% endif %}>x</a>', '<a class="b" href="about:invalid">x</a>'];
        yield 'the whole attribute inside a loop' => ['<a{% for i in 1..1 %} href="{{ u }}"{% endfor %}>x</a>', '<a href="about:invalid">x</a>'];
        yield 'a block whose body starts with the opener' => ['<a {% block l %}href="{{ u }}{% endblock %}">x</a>', '<a href="about:invalid">x</a>'];
        yield 'the opener at the start of an if body' => ['<a {% if true %}href="{{ u }}{% endif %}">x</a>', '<a href="about:invalid">x</a>'];
    }

    #[Test]
    #[DataProvider('openers')]
    public function every_url_attribute_and_quote_style_is_filtered(string $source, string $expected): void
    {
        self::assertSame($expected, $this->render($source, ['u' => self::JS, 't' => 'T', 'tag' => 'a']));
    }

    #[Test]
    public function a_scheme_spelled_with_an_entity_is_inert_whether_the_value_is_escaped_or_not(): void
    {
        // The filter runs before the escaper and cannot know whether the
        // value will be escaped (then "&#x3A;" is text and harmless) or is
        // already HTML (then it is a colon): it reads it the dangerous way.
        self::assertSame(
            '<a href="about:invalid">x</a>',
            $this->render('<a href="{{ link }}">x</a>', ['link' => 'javascript&#x3A;alert(1)']),
        );
        self::assertSame(
            '<a href="about:invalid">x</a>',
            $this->render('<a href="{{ link|raw }}">x</a>', ['link' => 'javascript&#x3A;alert(1)']),
        );
    }

    #[Test]
    public function an_already_escaped_script_url_is_caught_too(): void
    {
        self::assertSame(
            '<a href="about:invalid">x</a>',
            $this->render('<a href="{{ link|e(\'html_attr\') }}">x</a>', ['link' => self::JS]),
        );
    }

    #[Test]
    public function a_reference_without_its_semicolon_in_a_safe_value_is_caught(): void
    {
        foreach (['javascript&#58alert(1)', 'java&#10script:alert(1)', '&#106avascript:alert(1)', '&#1;javascript:alert(1)'] as $url) {
            self::assertSame(
                '<a href="about:invalid">x</a>',
                $this->render('<a href="{{ u }}">x</a>', ['u' => new Markup($url, 'UTF-8')]),
                $url,
            );
        }
    }

    #[Test]
    public function an_ordinary_url_is_printed_and_escaped_as_before(): void
    {
        self::assertSame(
            '<a href="https://example.com/?a=1&amp;b=&quot;2&quot;">x</a>',
            $this->render('<a href="{{ link }}">x</a>', ['link' => 'https://example.com/?a=1&b="2"']),
        );
        self::assertSame('<a href="/users/7">x</a>', $this->render('<a href="{{ link }}">x</a>', ['link' => '/users/7']));
        self::assertSame('<a href="">x</a>', $this->render('<a href="{{ link }}">x</a>', ['link' => null]));
        self::assertSame(
            '<a class="b" href="https://e.com/x">x</a>',
            $this->render('<a class="b" {% if u %}href="{{ u }}"{% endif %}>x</a>', ['u' => 'https://e.com/x']),
        );
    }

    #[Test]
    public function a_media_or_download_data_url_keeps_its_value(): void
    {
        self::assertSame(
            '<img src="data:image/png;base64,AAAA">',
            $this->render('<img src="{{ u }}">', ['u' => 'data:image/png;base64,AAAA']),
        );
        // A text or PDF data: URL is a link's target only when the template says so.
        self::assertSame(
            '<a href="data:text/csv;charset=utf-8,a%2Cb" download>x</a>',
            $this->render('<a href="{{ u|semitexa_safe_url(false, true) }}" download>x</a>', ['u' => 'data:text/csv;charset=utf-8,a%2Cb']),
        );
        self::assertSame(
            '<a href="about:invalid">x</a>',
            $this->render('<a href="{{ u }}">x</a>', ['u' => 'data:application/pdf;base64,AAAA']),
        );
    }

    #[Test]
    public function a_text_data_url_is_kept_only_as_the_target_of_a_link(): void
    {
        // A classic script runs a text/plain response: a data: URL sends no nosniff.
        self::assertSame(
            '<script src="about:invalid"></script>',
            $this->render('<script src="{{ u }}"></script>', ['u' => 'data:text/plain,alert(1)']),
        );
        self::assertSame(
            '<iframe src="about:invalid"></iframe>',
            $this->render('<iframe src="{{ u }}"></iframe>', ['u' => 'data:application/json,{}']),
        );
        // The element is not in sight: it could be a script.
        self::assertSame(
            '<a class="b" href="about:invalid" download>x</a>',
            $this->render('<a class="{{ c }}" href="{{ u }}" download>x</a>', ['c' => 'b', 'u' => 'data:text/csv,a']),
        );
        // Said by hand.
        self::assertSame(
            '<a class="b" href="data:text/csv,a" download>x</a>',
            $this->render('<a class="{{ c }}" href="{{ u|semitexa_safe_url(false, true) }}" download>x</a>', ['c' => 'b', 'u' => 'data:text/csv,a']),
        );
        // A space inside the type makes it invalid: a fetch serves text/plain.
        self::assertSame(
            '<script src="about:invalid"></script>',
            $this->render('<script src="{{ u }}"></script>', ['u' => "data:im age/png,x"]),
        );
        // A tab or newline inside is dropped by the URL parser: still an image.
        self::assertSame(
            "<img src=\"data:im\tage/png;base64,AAAA\">",
            $this->render('<img src="{{ u }}">', ['u' => "data:im\tage/png;base64,AAAA"]),
        );
        // An escaped value reaches the browser as written: the entity is text
        // there, the type is invalid and a fetch serves text/plain.
        self::assertSame(
            '<script src="about:invalid"></script>',
            $this->render('<script src="{{ u }}"></script>', ['u' => 'data:image&sol;png,x']),
        );
        self::assertSame(
            '<script src="about:invalid"></script>',
            $this->render('<script src="{{ u }}"></script>', ['u' => 'data:image&#47;png,x']),
        );
        // A media data: URL is never run, not even as a script's src.
        self::assertSame(
            '<script src="data:image/png;base64,AAAA"></script>',
            $this->render('<script src="{{ u }}"></script>', ['u' => 'data:image/png;base64,AAAA']),
        );
    }

    #[Test]
    public function a_tag_spelled_inside_another_tag_leaves_the_element_unknown(): void
    {
        // A quote left open by an earlier print: still filtered, the element is never read.
        self::assertSame(
            '<p title="x"<object a="><b c="" data="about:invalid"></object>',
            $this->render('<p title="{{ t }}"<object a="><b c="" data="{{ u }}"></object>', ['t' => 'x', 'u' => 'data:text/html,x']),
        );
        // The `>` is inside a's value: a parser opens <object>, and `"` is an attribute.
        self::assertSame(
            '<object a="><b c="" data="about:invalid"></object>',
            $this->render('<object a="><b c="" data="{{ u }}"></object>', ['u' => 'data:text/html,x']),
        );
        self::assertSame(
            '<iframe a="><img c="" src="about:invalid"></iframe>',
            $this->render('<iframe a="><img c="" src="{{ u }}"></iframe>', ['u' => self::SVG]),
        );
        self::assertSame(
            '<b title="<object data="about:invalid">',
            $this->render('<b title="<object data="{{ u }}">', ['u' => 'data:text/html,x']),
        );
        self::assertSame(
            '<iframe title="<img" src="about:invalid"></iframe>',
            $this->render('<iframe title="<img" src="{{ u }}"></iframe>', ['u' => self::SVG]),
        );
    }

    #[Test]
    public function a_value_marked_safe_is_not_escaped_twice(): void
    {
        self::assertSame(
            '<a href="/a?x=1&amp;y=2">x</a>',
            $this->render('<a href="{{ link }}">x</a>', ['link' => new Markup('/a?x=1&amp;y=2', 'UTF-8')]),
        );
    }

    #[Test]
    public function a_literal_branch_of_a_ternary_is_not_escaped_twice(): void
    {
        self::assertSame(
            '<a href="/a?x=1&amp;y=2">x</a>',
            $this->render('<a href="{{ c ? "/a?x=1&amp;y=2" : u }}">x</a>', ['c' => true, 'u' => '/b']),
        );
        self::assertSame(
            '<a href="about:invalid">x</a>',
            $this->render('<a href="{{ c ? "/a" : u }}">x</a>', ['c' => false, 'u' => self::JS]),
        );
    }

    #[Test]
    public function a_value_that_starts_with_the_templates_own_text_is_left_alone(): void
    {
        // The prefix already sets the scheme (whitespace does not, but then
        // the print does not follow the opener: by hand); title is not a URL.
        self::assertSame(
            '<a href="/u/javascript:x" title="javascript:x" data-href="javascript:x">x</a>',
            $this->render('<a href="/u/{{ v }}" title="{{ v }}" data-href="{{ v }}">x</a>', ['v' => 'javascript:x']),
        );
    }

    #[Test]
    public function a_template_that_is_not_html_is_left_alone(): void
    {
        $this->twig->setLoader(new \Twig\Loader\ArrayLoader(['config.js.twig' => 'var o = { href="{{ u }}" };']));

        self::assertSame(
            'var o = { href="javascript\\u003Aalert\\u00281\\u0029" };',
            $this->twig->render('config.js.twig', ['u' => self::JS]),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function svgOnlyInAPoster(): iterable
    {
        $svg = self::SVG;
        // The element is never read: an image's src gets the strict check too.
        yield 'img src' => ['<img src="{{ u }}">', '<img src="about:invalid">'];
        yield 'img src after written attributes' => ['<img alt="" class=logo loading=\'lazy\' src="{{ u }}">', '<img alt="" class=logo loading=\'lazy\' src="about:invalid">'];
        yield 'source src' => ['<source src="{{ u }}">', '<source src="about:invalid">'];
        yield 'link href' => ['<link rel="icon" href="{{ u }}">', '<link rel="icon" href="about:invalid">'];
        yield 'poster, element or not' => ['<video {{ a }} poster="{{ u }}"></video>', '<video  poster="' . $svg . '"></video>'];
        // Navigated to or framed, an SVG runs its script.
        yield 'a href' => ['<a href="{{ u }}">x</a>', '<a href="about:invalid">x</a>'];
        yield 'iframe src' => ['<iframe src="{{ u }}"></iframe>', '<iframe src="about:invalid"></iframe>'];
        yield 'embed src' => ['<embed src="{{ u }}">', '<embed src="about:invalid">'];
        // The element is not in the text before the print: strict.
        yield 'img with a printed attribute before src' => ['<img alt="{{ a }}" src="{{ u }}">', '<img alt="" src="about:invalid">'];
        yield 'img opened in an if' => ['{% if true %}<img{% endif %} src="{{ u }}">', '<img src="about:invalid">'];
        yield 'an element named by a print' => ['<{{ t }} src="{{ u }}">', '<img src="about:invalid">'];
        yield 'a tag closed before the opener' => ['<img alt="a"> src="{{ u }}"', '<img alt="a"> src="about:invalid"'];
        // `<img` in the text of another value is not the element.
        yield 'img spelled inside a value of an embed' => ['<embed title="{{ a }}" alt="<img " src="{{ u }}">', '<embed title="" alt="<img " src="about:invalid">'];
        yield 'img spelled inside a value cut by a print' => ['<embed title="{{ a }}<img x=" src="{{ u }}">', '<embed title="<img x=" src="about:invalid">'];
        yield 'the element is the first tag opened' => ['<a <link href="{{ u }}">x</a>', '<a <link href="about:invalid">x</a>'];
    }

    #[Test]
    #[DataProvider('svgOnlyInAPoster')]
    public function an_svg_passes_only_in_a_poster(string $source, string $expected): void
    {
        self::assertSame($expected, $this->render($source, ['u' => self::SVG, 'a' => '', 't' => 'img']));
    }

    #[Test]
    public function a_png_shows_whether_the_element_is_known_or_not(): void
    {
        self::assertSame(
            '<img alt="Logo" src="data:image/png;base64,AAAA">',
            $this->render('<img alt="{{ alt }}" src="{{ u }}">', ['alt' => 'Logo', 'u' => 'data:image/png;base64,AAAA']),
        );
    }

    #[Test]
    public function data_is_a_url_attribute_on_every_element(): void
    {
        $html = 'data:text/html,example';

        self::assertSame('<object data="about:invalid"></object>', $this->render('<object data="{{ v }}"></object>', ['v' => $html]));
        self::assertSame(
            '<object data="about:invalid"></object>',
            $this->render('<{{ t }} data="{{ v }}"></object>', ['t' => 'object', 'v' => $html]),
        );
        self::assertSame(
            '<object type="text/html" data="about:invalid"></object>',
            $this->render('<object type="{{ t }}" data="{{ v }}"></object>', ['t' => 'text/html', 'v' => $html]),
        );
        // `data` counts on every element: only a script URL is changed.
        self::assertSame(
            '<x-preview data="about:invalid"></x-preview>',
            $this->render('<x-preview data="{{ v }}"></x-preview>', ['v' => $html]),
        );
        self::assertSame(
            '<div class="c" data="about:invalid" data-x="data:text/html,example"></div>',
            $this->render('<div class="c" data="{{ v }}" data-x="{{ v }}"></div>', ['v' => $html]),
        );
    }

    #[Test]
    public function text_that_only_looks_like_an_opener_is_filtered_too_and_a_plain_value_stays(): void
    {
        // Accepted over-filtering: the rule reads no HTML. Only a value that
        // is itself a script URL changes.
        self::assertSame(
            '<p>Use href="about:invalid" here.</p>',
            $this->render('<p>Use href="{{ label }}" here.</p>', ['label' => self::JS]),
        );
        self::assertSame(
            '<p>Use href="/docs" here.</p><!-- src="logo.png" --><textarea>action=/go</textarea>',
            $this->render(
                '<p>Use href="{{ a }}" here.</p><!-- src="{{ b }}" --><textarea>action={{ c }}</textarea>',
                ['a' => '/docs', 'b' => 'logo.png', 'c' => '/go'],
            ),
        );
    }

    #[Test]
    public function the_filter_by_hand_covers_a_value_the_rule_does_not_reach(): void
    {
        // The start of the value comes from an {% if %}: not after the opener.
        self::assertSame(
            '<a href="about:invalid">x</a>',
            $this->render('<a href="{% if true %}{{ link|semitexa_safe_url }}{% endif %}">x</a>', ['link' => self::JS]),
        );
        self::assertSame(
            '<a href="about:invalid">x</a>',
            $this->render('<a href="{{ link|semitexa_safe_url }}">x</a>', ['link' => self::JS]),
        );
        self::assertSame(
            '<img alt="a" src="' . self::SVG . '">',
            $this->render('<img alt="{{ a }}" src="{{ u|semitexa_safe_url(true) }}">', ['a' => 'a', 'u' => self::SVG]),
        );
        self::assertSame(SafeUrl::INERT, SafeUrl::filter(self::JS));
        self::assertSame(SafeUrl::INERT, SafeUrl::filter(self::SVG));
        self::assertSame(self::SVG, SafeUrl::filter(self::SVG, true));
        self::assertSame(7, SafeUrl::filter(7));
    }

    #[Test]
    public function an_import_and_a_macro_around_the_attribute_work_as_before(): void
    {
        self::assertSame(
            '<a href="about:invalid">x</a>L<a href="about:invalid">m</a>',
            $this->render(
                '{% macro label() %}L{% endmacro %}{% macro link(u) %}<a href="{{ u }}">m</a>{% endmacro %}'
                . '<a href="{% import _self as m %}{{ u|semitexa_safe_url }}">x</a>{{ m.label() }}{{ m.link(u) }}',
                ['u' => self::JS],
            ),
        );
    }

    #[Test]
    public function compiling_raises_no_deprecation(): void
    {
        $deprecations = [];
        set_error_handler(static function (int $no, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, E_USER_DEPRECATED);
        try {
            $this->render('<a href="{{ u }}">x</a><img src="{{ u }}">', ['u' => '/x']);
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $deprecations);
    }

    /** @param array<string, mixed> $context */
    private function render(string $source, array $context): string
    {
        return $this->twig->createTemplate($source)->render($context);
    }
}
