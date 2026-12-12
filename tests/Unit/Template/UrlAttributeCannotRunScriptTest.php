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
 * A value a page prints into href, src or action cannot carry a javascript:
 * URL. Autoescape keeps a value inside the attribute, but `javascript:...`
 * needs no quote: a profile link or a return-to parameter printed into href
 * ran script on click (idea-twig-url-attribute-refuses-script-scheme).
 */
final class UrlAttributeCannotRunScriptTest extends TestCase
{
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
    public function a_script_url_at_the_start_of_href_renders_inert(string $url): void
    {
        $html = $this->render('<a href="{{ link }}">x</a>', ['link' => $url]);

        self::assertSame('<a href="about:invalid">x</a>', $html);
    }

    #[Test]
    public function every_url_attribute_and_quote_style_is_covered(): void
    {
        $html = $this->render(
            "<img src='{{ u }}'><form action={{ u }}><button formaction=\"{{ u }}\"></button></form>",
            ['u' => 'javascript:alert(1)'],
        );

        self::assertStringNotContainsString('javascript', $html);
        self::assertSame(3, substr_count($html, 'about:invalid'));
    }

    #[Test]
    public function an_entity_in_a_plain_value_is_escaped_and_stays_text(): void
    {
        // Escaped to &amp;#x3A;: the browser reads the characters "&#x3A;",
        // not a colon, so the value has no scheme and runs nothing.
        self::assertSame(
            '<a href="javascript&amp;#x3A;alert(1)">x</a>',
            $this->render('<a href="{{ link }}">x</a>', ['link' => 'javascript&#x3A;alert(1)']),
        );
    }

    #[Test]
    public function an_already_escaped_script_url_is_caught_too(): void
    {
        $html = $this->render('<a href="{{ link|e(\'html_attr\') }}">x</a>', ['link' => 'javascript:alert(1)']);

        self::assertSame('<a href="about:invalid">x</a>', $html);
    }

    #[Test]
    public function an_ordinary_url_is_printed_and_escaped_as_before(): void
    {
        self::assertSame(
            '<a href="https://example.com/?a=1&amp;b=&quot;2&quot;">x</a>',
            $this->render('<a href="{{ link }}">x</a>', ['link' => 'https://example.com/?a=1&b="2"']),
        );
        self::assertSame('<a href="/users/7">x</a>', $this->render('<a href="{{ link }}">x</a>', ['link' => '/users/7']));
        self::assertSame(
            '<img src="data:image/png;base64,AAAA">',
            $this->render('<img src="{{ u }}">', ['u' => 'data:image/png;base64,AAAA']),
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
    public function a_print_after_a_fixed_prefix_or_outside_a_url_attribute_is_left_alone(): void
    {
        // The prefix already sets the scheme; title is not a URL.
        self::assertSame(
            '<a href="/go/javascript:x" title="javascript:x">x</a>',
            $this->render('<a href="/go/{{ v }}" title="{{ v }}">x</a>', ['v' => 'javascript:x']),
        );
    }

    #[Test]
    public function the_filter_by_hand_works_where_the_visitor_cannot_see(): void
    {
        self::assertSame(
            '<a href="about:invalid">x</a>',
            $this->render('<a href="{% if true %}{{ link|semitexa_safe_url }}{% endif %}">x</a>', ['link' => 'javascript:alert(1)']),
        );
        self::assertSame(SafeUrl::INERT, SafeUrl::filter('javascript:alert(1)'));
    }

    #[Test]
    public function whitespace_after_the_quote_does_not_hide_the_value(): void
    {
        $html = $this->render("<a href=\" {{ u }}\">x</a><a href=\"\n    {{ u }}\n\">y</a>", ['u' => 'javascript:alert(1)']);

        self::assertStringNotContainsString('javascript', $html);
        self::assertSame(2, substr_count($html, 'about:invalid'));
    }

    #[Test]
    public function an_svg_shows_in_an_image_but_is_not_a_link(): void
    {
        $svg = 'data:image/svg+xml;base64,PHN2Zy8+';

        self::assertSame('<img alt="" src="' . $svg . '">', $this->render('<img alt="" src="{{ u }}">', ['u' => $svg]));
        self::assertSame('<a href="about:invalid">x</a>', $this->render('<a href="{{ u }}">x</a>', ['u' => $svg]));
        self::assertSame('<iframe src="about:invalid"></iframe>', $this->render('<iframe src="{{ u }}"></iframe>', ['u' => $svg]));
        self::assertSame('<link rel="icon" href="' . $svg . '">', $this->render('<link rel="icon" href="{{ u }}">', ['u' => $svg]));
    }

    #[Test]
    public function a_data_download_link_keeps_its_url(): void
    {
        self::assertSame(
            '<a href="data:text/csv;charset=utf-8,a%2Cb" download>x</a>',
            $this->render('<a href="{{ u }}" download>x</a>', ['u' => 'data:text/csv;charset=utf-8,a%2Cb']),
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
            $this->render('<a href="{{ c ? "/a" : u }}">x</a>', ['c' => false, 'u' => 'javascript:alert(1)']),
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
    public function a_template_that_is_not_html_is_left_alone(): void
    {
        $this->twig->setLoader(new \Twig\Loader\ArrayLoader(['config.js.twig' => 'var src = "{{ u }}";']));

        self::assertSame('var src = "javascript\\u003Aalert\\u00281\\u0029";', $this->twig->render('config.js.twig', ['u' => 'javascript:alert(1)']));
    }

    #[Test]
    public function the_value_is_checked_whole_across_adjacent_prints(): void
    {
        // An empty first print, and a scheme split across prints or around
        // the template's own colon: each part alone looks harmless.
        self::assertSame('<a href="about:invalid">x</a>', $this->render('<a href="{{ a }}{{ b }}">x</a>', ['a' => '', 'b' => 'javascript:alert(1)']));
        self::assertSame('<a href="about:invalid">x</a>', $this->render('<a href="{{ a }}{{ b }}">x</a>', ['a' => 'java', 'b' => 'script:alert(1)']));
        self::assertSame('<a href="about:invalid">x</a>', $this->render('<a href="{{ s }}:{{ r }}">x</a>', ['s' => 'javascript', 'r' => 'alert(1)']));
        self::assertSame(
            '<a href="https://example.com/a?b=1&amp;c=2" class="k">x</a>',
            $this->render('<a href="{{ base }}/{{ path }}" class="k">x</a>', ['base' => 'https://example.com', 'path' => 'a?b=1&c=2']),
        );
    }

    #[Test]
    public function href_in_a_paragraphs_text_is_not_an_attribute(): void
    {
        self::assertSame(
            '<p>Use href="javascript:alert(1)" here.</p>',
            $this->render('<p>Use href="{{ label }}" here.</p>', ['label' => 'javascript:alert(1)']),
        );
    }

    #[Test]
    public function a_closing_bracket_inside_another_value_does_not_end_the_tag(): void
    {
        self::assertSame(
            '<a title="1 > 0" href="about:invalid">x</a>',
            $this->render('<a title="1 > 0" href="{{ url }}">x</a>', ['url' => 'javascript:alert(1)']),
        );
        self::assertSame(
            '<a title=">" href="about:invalid">x</a>',
            $this->render('<a title=">" href="{{ a }}{{ b }}">x</a>', ['a' => '', 'b' => 'javascript:alert(1)']),
        );
    }

    #[Test]
    public function href_inside_another_attributes_value_is_that_values_text(): void
    {
        self::assertSame(
            "<p title='Use href=\"javascript:alert(1)\" here.'>Text</p>",
            $this->render("<p title='Use href=\"{{ label }}\" here.'>Text</p>", ['label' => 'javascript:alert(1)']),
        );
    }

    #[Test]
    public function a_tag_inside_a_script_or_style_body_does_not_hide_the_next_attribute(): void
    {
        self::assertSame(
            '<script>const s = \'<a href="\';</script><a href="about:invalid">x</a>',
            $this->render('<script>const s = \'<a href="\';</script><a href="{{ url }}">x</a>', ['url' => 'javascript:alert(1)']),
        );
        self::assertSame(
            '<STYLE>a[title="<b x=\'"]{}</style ><a href="about:invalid">x</a>',
            $this->render('<STYLE>a[title="<b x=\'"]{}</style ><a href="{{ url }}">x</a>', ['url' => 'javascript:alert(1)']),
        );
        self::assertSame(
            '<textarea><img alt="</textarea><a href="about:invalid">x</a>',
            $this->render('<textarea><img alt="</textarea><a href="{{ url }}">x</a>', ['url' => 'javascript:alert(1)']),
        );
    }

    #[Test]
    public function a_script_elements_own_src_is_still_checked(): void
    {
        self::assertSame(
            '<script src="about:invalid"></script>',
            $this->render('<script src="{{ url }}"></script>', ['url' => 'javascript:alert(1)']),
        );
    }

    #[Test]
    public function an_unquoted_value_and_a_comment_are_read_right(): void
    {
        self::assertSame(
            '<!-- <a href="x"> --><a href=about:invalid>x</a>',
            $this->render('<!-- <a href="x"> --><a href={{ u }}>x</a>', ['u' => 'javascript:alert(1)']),
        );
    }

    #[Test]
    public function a_dynamic_attribute_before_src_keeps_the_element(): void
    {
        $svg = 'data:image/svg+xml;base64,PHN2Zy8+';

        self::assertSame(
            '<img alt="Logo" src="' . $svg . '">',
            $this->render('<img alt="{{ alt }}" src="{{ u }}">', ['alt' => 'Logo', 'u' => $svg]),
        );
    }

    #[Test]
    public function a_value_with_a_block_inside_still_gets_the_first_print_checked(): void
    {
        self::assertSame(
            '<a href="about:invalid">x</a>',
            $this->render('<a href="{{ u }}{% if false %}?x{% endif %}">x</a>', ['u' => 'javascript:alert(1)']),
        );
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function valuesBuiltWithBlocks(): iterable
    {
        $js = 'javascript:alert(1)';
        $inert = '<a href="about:invalid">x</a>';
        yield 'a print inside an if' => ['<a href="{% if u %}{{ u }}{% endif %}">x</a>', ['u' => $js], $inert];
        yield 'an if with an else' => ['<a href="{% if u %}{{ u }}{% else %}#{% endif %}">x</a>', ['u' => $js], $inert];
        yield 'a block' => ['<a href="{% block l %}{{ u }}{% endblock %}">x</a>', ['u' => $js], $inert];
        yield 'an apply' => ['<a href="{% apply trim %} {{ u }} {% endapply %}">x</a>', ['u' => $js], $inert];
        yield 'a scheme split across loop turns' => ['<a href="{% for p in ps %}{{ p }}{% endfor %}">x</a>', ['ps' => ['java', 'script:alert(1)']], $inert];
        yield 'a conditional attribute' => ['<a class="b" {% if u %}href="{{ u }}"{% endif %}>x</a>', ['u' => $js], '<a class="b" href="about:invalid">x</a>'];
        yield 'a tag opened in two branches' => ['{% if s %}<a class="s"{% else %}<a{% endif %} href="{{ u }}">x</a>', ['s' => false, 'u' => $js], $inert];
        yield 'an if that prints nothing first' => ['<a href="{% if abs %}{{ base }}{% endif %}{{ u }}">x</a>', ['abs' => false, 'base' => '', 'u' => $js], $inert];
        yield 'a set first' => ['<a href="{% set q = 1 %}{{ u }}">x{{ q }}</a>', ['u' => $js], '<a href="about:invalid">x1</a>'];
        yield 'an empty print, then a block' => ['<a href="{{ a }}{% if b %}{{ b }}{% endif %}">x</a>', ['a' => '', 'b' => $js], $inert];
        yield 'a dynamic tag name' => ['<{{ tag }} href="{{ u }}">x</a>', ['tag' => 'a', 'u' => $js], $inert];
        yield 'after an empty comment' => ['<!--><a href="{{ u }}">x</a>', ['u' => $js], '<!-->' . $inert];
        yield 'after a comment closed with --!>' => ['<!-- a --!><a href="{{ u }}">x</a>', ['u' => $js], '<!-- a --!>' . $inert];
        yield 'inside noscript' => ['<noscript><a href="{{ u }}">x</a></noscript>', ['u' => $js], '<noscript>' . $inert . '</noscript>'];
        yield 'a quote closed in both branches, nothing after' => ['<a href="{{ u }}{% if c %}">x{% else %}">y{% endif %}</a>', ['c' => true, 'u' => $js], $inert];
        yield 'object data' => ['<object data="{{ u }}"></object>', ['u' => 'data:text/html,<script>alert(1)</script>'], '<object data="about:invalid"></object>'];
        yield 'data on an element named by a print' => ['<{{ t }} data="{{ u }}"></object>', ['t' => 'object', 'u' => 'data:text/html,<b>'], '<object data="about:invalid"></object>'];
    }

    /** @param array<string, mixed> $context */
    #[Test]
    #[DataProvider('valuesBuiltWithBlocks')]
    public function a_value_built_with_blocks_is_checked_whole(string $source, array $context, string $expected): void
    {
        self::assertSame($expected, $this->render($source, $context));
    }

    #[Test]
    public function data_is_a_url_only_on_object(): void
    {
        self::assertSame(
            '<x-preview data="data:text/html,example"></x-preview>',
            $this->render('<x-preview data="{{ v }}"></x-preview>', ['v' => 'data:text/html,example']),
        );
    }

    #[Test]
    public function branches_that_open_different_elements_get_no_exemption_of_either(): void
    {
        $svg = 'data:image/svg+xml;base64,PHN2Zy8+';
        $source = '{% if e %}<img{% else %}<embed{% endif %} src="{{ u }}">';

        self::assertSame('<embed src="about:invalid">', $this->render($source, ['e' => false, 'u' => $svg]));
        // The price: the image branch loses its SVG too. A PNG still shows.
        self::assertSame('<img src="about:invalid">', $this->render($source, ['e' => true, 'u' => $svg]));
        self::assertSame('<img src="data:image/png;base64,AAAA">', $this->render($source, ['e' => true, 'u' => 'data:image/png;base64,AAAA']));
        self::assertSame(
            '<object data="about:invalid"></object>',
            $this->render('{% if o %}<object{% else %}<div{% endif %} data="{{ u }}"></object>', ['o' => true, 'u' => 'data:text/html,<b>']),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function templatesThatDoNotCompile(): iterable
    {
        // HTML ignores the slash: the script body would hide the href after it.
        yield 'a self-closing script in html' => [
            "<p>a</p>\n<script/>var s='<a href=\"';</script><a href=\"{{ u }}\">x</a>",
            'Write <script></script> in "%s" at line 2.',
        ];
        yield 'a self-closing textarea in html' => [
            '<textarea/><a href="{{ u }}"></textarea>',
            'Write <textarea></textarea> in "%s" at line 1.',
        ];
        // Inside <svg> the slash is honoured, except under an HTML integration
        // point: refused everywhere rather than told apart.
        yield 'a self-closing script under a foreignObject' => [
            "<svg><foreignObject><script/>var s='<a href=\"';</script><a href=\"{{ u }}\">x</a></foreignObject></svg>",
            'Write <script></script> in "%s" at line 1.',
        ];
        yield 'a self-closing script in svg' => [
            '<svg><script href="/a.js"/></svg><a href="{{ u }}">x</a>',
            'Write <script></script> in "%s" at line 1.',
        ];
        yield 'a self-closing script after the svg closed' => [
            '<svg><script/></svg><script src="/a.js"/><a href="{{ u }}">x</a>',
            'Write <script></script> in "%s" at line 1.',
        ];
        // Closed or not depends on what the print renders.
        yield 'a closing script tag a print may finish' => [
            "<script>\n0\n</scr{{ suffix }}><a href=\"{{ u }}\">x</a>",
            'Write the closing tag whole (</script>), or keep "</" and the print apart in "%s" at line 3.',
        ];
        yield 'a closing tag named by a print' => [
            '<textarea></{{ t }}><a href="{{ u }}"></textarea>',
            'Write the closing tag whole (</textarea>), or keep "</" and the print apart in "%s" at line 1.',
        ];
        // The macros would be imported into the capture and lost after it.
        yield 'an import inside the value' => [
            "{% macro label() %}L{% endmacro %}\n<a href=\"{% import _self as labels %}{{ u }}\">x</a>{{ labels.label() }}",
            'An {%% import %%} or {%% from %%} inside the value of "href" is not seen after it: the value is rendered apart to be checked. Move it before the tag in "%s" at line 2.',
        ];
        yield 'a from inside the value' => [
            '{% macro label() %}L{% endmacro %}<form action="{% from _self import label %}{{ u }}">{{ label() }}</form>',
            'inside the value of "action" is not seen after it: the value is rendered apart to be checked. Move it before the tag in "%s" at line 1.',
        ];
        // The capture would run on to the quote of title and swallow the markup between.
        yield 'a value closed in a nested if, with a quote after it' => [
            '<a href="{{ u }}{% if c %}">yes{% else %}">no{% endif %}</a><p title="tail">x</p>',
            'Open and close the value in the same block: put the block inside the quotes, or the whole attribute inside the block in "%s" at line 1.',
        ];
        // After the if, `{{ u }}` is the value of title in one branch and of href in the other.
        $fix = 'Write the whole attribute, name and both quotes, in each branch in "%s" at line 2.';
        yield 'branches inside the values of different attributes' => [
            "<p>a</p>\n<a {% if c %}title=\"{% else %}href=\"{% endif %}{{ u }}\">x</a>",
            '(inside title="..."; inside href="...")%A' . $fix,
        ];
        yield 'one branch inside a value, the other not' => [
            "<p>a</p>\n<a class=\"b\" {% if c %}href=\"{{ u }}{% endif %}\">x</a>",
            '(inside href="..."; between attributes)%A' . $fix,
        ];
        yield 'branches inside values with different quotes' => [
            "<p>a</p>\n<a {% if c %}href=\"{% else %}href='{% endif %}{{ u }}\">x</a>",
            '(inside href="..."; inside href=\'...\')%A' . $fix,
        ];
        yield 'one branch after the equals sign, the other inside the quotes' => [
            "<p>a</p>\n<a {% if c %}href={% else %}href=\"{% endif %}{{ u }}>x</a>",
            '(right after href=; inside href="...")%A' . $fix,
        ];
        yield 'an attribute name that depends on the branch' => [
            "<p>a</p>\n<a {% if c %}title{% else %}href{% endif %}=\"{{ u }}\">x</a>",
            'The attribute name before "=" depends on the branch of an {%% if %%}%AWrite the whole attribute, name and quoted value, in each branch in "%s" at line 2.',
        ];
    }

    #[Test]
    public function branches_between_attributes_may_differ(): void
    {
        self::assertSame(
            '<input disabled class="a" value="x"><a  href="about:invalid">x</a>',
            $this->render(
                '<input {% if c %}checked{% else %}disabled{% endif %} class="{% if c %}b{% else %}a{% endif %}" value="{% if c %}{% else %}x{% endif %}">'
                . '<a {% if c %}hidden{% endif %} href="{{ u }}">x</a>',
                ['c' => false, 'u' => 'javascript:alert(1)'],
            ),
        );
    }

    #[Test]
    #[DataProvider('templatesThatDoNotCompile')]
    public function a_template_that_cannot_be_read_one_way_is_refused_with_the_line_and_the_fix(string $source, string $message): void
    {
        try {
            $html = $this->render($source, ['u' => '/help', 'c' => true, 'suffix' => 'ipt', 't' => 'textarea']);
        } catch (\Twig\Error\SyntaxError $e) {
            self::assertStringMatchesFormat('%A' . $message, $e->getMessage());

            return;
        }

        self::fail('Compiled and rendered: ' . $html);
    }

    #[Test]
    public function an_import_before_the_tag_is_seen_after_the_value(): void
    {
        self::assertSame(
            '<a href="/help">x</a>L',
            $this->render(
                '{% macro label() %}L{% endmacro %}{% import _self as labels %}<a href="{{ u }}">x</a>{{ labels.label() }}',
                ['u' => '/help'],
            ),
        );
    }

    #[Test]
    public function a_value_built_with_blocks_keeps_a_good_url(): void
    {
        self::assertSame(
            '<a href="/p?a=1&amp;b=2">x</a>',
            $this->render('<a href="{% if u %}{{ u }}{% else %}#{% endif %}">x</a>', ['u' => '/p?a=1&b=2']),
        );
        self::assertSame(
            '<a class="b" href="https://e.com/x">x</a>',
            $this->render('<a class="b" {% if u %}href="{{ u }}"{% endif %}>x</a>', ['u' => 'https://e.com/x']),
        );
        self::assertSame(
            '<a href="#">x</a>',
            $this->render('<a href="{% if u %}{{ u }}{% else %}#{% endif %}">x</a>', ['u' => '']),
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
