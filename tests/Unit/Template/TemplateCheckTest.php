<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Template;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Ssr\Application\Service\Template\TemplateCheck;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/** lint:components: a template nobody opened yet is compiled here, and what is wrong with it is named by file and line. */
final class TemplateCheckTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/template-check-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/partials', 0o777, true);
    }

    protected function tearDown(): void
    {
        foreach ([...(glob($this->dir . '-theme/*') ?: []), ...(glob($this->dir . '/partials/*') ?: []), ...(glob($this->dir . '/*.twig') ?: [])] as $file) {
            unlink($file);
        }
        rmdir($this->dir . '/partials');
        rmdir($this->dir);
        if (is_dir($this->dir . '-theme')) {
            rmdir($this->dir . '-theme');
        }
    }

    #[Test]
    public function each_broken_template_is_named_with_its_line_and_the_good_ones_are_only_counted(): void
    {
        $this->write('a-syntax.html.twig', "<p>\n{% if x %}\n</p>");
        $this->write('b-filter.html.twig', "<p>\n\n{{ x|no_such_filter }}</p>");
        $this->write('c-function.html.twig', "{{ no_such_function() }}");
        $this->write('partials/good.html.twig', '{{ x|upper }}');

        self::assertSame([
            ['a-syntax.html.twig', 3, 'Unexpected end of template'],
            ['b-filter.html.twig', 3, 'Unknown "no_such_filter" filter'],
            ['c-function.html.twig', 1, 'Unknown "no_such_function" function'],
        ], $this->problems(4));
    }

    #[Test]
    public function a_template_it_extends_includes_embeds_or_imports_must_exist(): void
    {
        $this->write('a.html.twig', "{% extends '@shop/none-a.twig' %}");
        $this->write('b.html.twig', "\n{% include '@shop/none-b.twig' %}\n{{ include('@shop/none-c.twig') }}");
        $this->write('c.html.twig', "{% embed '@shop/none-d.twig' %}{% block x %}{% include '@shop/none-e.twig' %}{% endblock %}{% endembed %}");
        $this->write('d.html.twig', "{% import '@shop/none-f.twig' as f %}");

        self::assertSame([
            ['a.html.twig', 1, 'Template "@shop/none-a.twig" does not exist.'],
            ['b.html.twig', 2, 'Template "@shop/none-b.twig" does not exist.'],
            ['b.html.twig', 3, 'Template "@shop/none-c.twig" does not exist.'],
            ['c.html.twig', 1, 'Template "@shop/none-d.twig" does not exist.'],
            ['c.html.twig', 1, 'Template "@shop/none-e.twig" does not exist.'],
            ['d.html.twig', 1, 'Template "@shop/none-f.twig" does not exist.'],
        ], $this->problems(4));
    }

    /** Saying that a missing one is not fine, and what stands inside an embed that may be missing. */
    #[Test]
    public function a_refused_waiver_waives_nothing(): void
    {
        $this->write('a.html.twig', "{{ include('@shop/none-a.twig', ignore_missing: false) }}\n{{ include('@shop/none-b.twig', ignoreMissing: false) }}\n{{ include('@shop/none-c.twig', {}, true, false) }}");
        $this->write('b.html.twig', "{% embed '@shop/none-d.twig' ignore missing %}{% block x %}\n{% include '@shop/none-e.twig' %}{% endblock %}{% endembed %}\n{% embed '@shop/none-f.twig' %}{% endembed %}");

        self::assertSame([
            ['a.html.twig', 1, 'Template "@shop/none-a.twig" does not exist.'],
            ['a.html.twig', 2, 'Template "@shop/none-b.twig" does not exist.'],
            ['a.html.twig', 3, 'Template "@shop/none-c.twig" does not exist.'],
            ['b.html.twig', 2, 'Template "@shop/none-e.twig" does not exist.'],
            ['b.html.twig', 3, 'Template "@shop/none-f.twig" does not exist.'],
        ], $this->problems(2));
    }

    #[Test]
    public function use_source_block_and_a_list_with_nothing_in_it_that_exists_are_references_too(): void
    {
        $this->write('a.html.twig', "\n{% use '@shop/none-a.twig' %}");
        $this->write('b.html.twig', "{% include ['@shop/none-b.twig', '@shop/none-c.twig'] %}\n{{ include(['@shop/none-d.twig']) }}\n{% include [] %}{% include [] ignore missing %}");
        $this->write('c.html.twig', "{{ source('@shop/none-e.twig') }}\n{{ block('x', '@shop/none-f.twig') }}");
        $this->write('d.html.twig', "{% extends ['@shop/none-g.twig', '@shop/none-h.twig'] %}");
        $this->write('partials/fine.html.twig', "{% use '@shop/partials/fine.html.twig' %}{{ source('@shop/none.twig', true) }}{{ source('@shop/none.twig', ignore_missing: true) }}"
            . "{{ block('x') }}{{ block('x', '@shop/a.html.twig') }}{% include ['@shop/none.twig', name] %}");

        self::assertSame([
            ['a.html.twig', 2, 'Template "@shop/none-a.twig" does not exist.'],
            ['b.html.twig', 1, 'None of the templates "@shop/none-b.twig", "@shop/none-c.twig" exists'],
            ['b.html.twig', 2, 'Template "@shop/none-d.twig" does not exist.'],
            ['b.html.twig', 3, 'The list of templates is empty: there is none to take'],
            ['c.html.twig', 1, 'Template "@shop/none-e.twig" does not exist.'],
            ['c.html.twig', 2, 'Template "@shop/none-f.twig" does not exist.'],
            ['d.html.twig', 1, 'None of the templates "@shop/none-g.twig", "@shop/none-h.twig" exists'],
        ], $this->problems(5));
    }

    /** A page may be served from a theme: its version is compiled, and may name a part only the theme has. */
    #[Test]
    public function a_themes_own_version_of_a_template_is_checked_too(): void
    {
        $this->write('page.html.twig', "{% include '@shop/part.html.twig' %}");
        mkdir($this->dir . '-theme');
        $this->write('../' . basename($this->dir) . '-theme/page.html.twig', "{% include '@shop/part.html.twig' %}{% include '@project-layouts-shop/part.html.twig' %}\n{% include '@shop/none.twig' %}\n{% include '@shop/./../" . basename($this->dir) . "-theme/part.html.twig' %}");
        $this->write('../' . basename($this->dir) . '-theme/part.html.twig', '{% if x %}');
        $this->write('../' . basename($this->dir) . '-theme/whole.html.twig', '{{ x }}');
        /** @var array<string, string> $own */
        $own = [$this->dir . '-theme' => 'shop'];

        self::assertSame([
            ['page.html.twig', 1, 'Template "@shop/part.html.twig" does not exist.'],
            ['theme/page.html.twig', 2, 'Template "@shop/none.twig" does not exist.'],
            ['theme/page.html.twig', 3, 'Template "@shop/./../' . basename($this->dir) . '-theme/part.html.twig" does not exist.'],
            ['theme/part.html.twig', 1, 'Unexpected end of template'],
        ], $this->problems(4, [['own' => $own, 'drawsFrom' => $own]]));
    }

    /** What exists, what may be missing by its own word, and what is only known when the page is drawn. */
    #[Test]
    public function nothing_is_said_about_a_reference_that_is_fine(): void
    {
        $this->write('partials/base.html.twig', '{% block x %}{% endblock %}');
        $this->write('page.html.twig', "{% extends '@shop/partials/base.html.twig' %}{% block x %}"
            . "{% include '@shop/none.twig' ignore missing %}{{ include('@shop/none.twig', ignore_missing: true) }}{{ include('@shop/none.twig', ignoreMissing: true) }}"
            . "{{ include('@shop/none.twig', {}, true, true) }}{{ include('@shop/none.twig', ignore_missing: maybe) }}"
            . "{% embed '@shop/none.twig' ignore missing %}{% block x %}{% include '@shop/partials/base.html.twig' %}{% endblock %}{% endembed %}"
            . "{% include name %}{% include ['@shop/none.twig', '@shop/partials/base.html.twig'] %}{% endblock %}");

        self::assertSame([], $this->problems(2));
    }

    private function write(string $name, string $code): void
    {
        file_put_contents($this->dir . '/' . $name, $code);
    }

    /**
     * @param list<array{own: array<string, string>, drawsFrom: array<string, string>}> $themes
     *
     * @return list<array{string, int|null, string}>
     */
    private function problems(int $checked, array $themes = []): array
    {
        $loader = new FilesystemLoader();
        $loader->addPath($this->dir, 'shop');
        $check = new TemplateCheck(new Environment($loader));
        $problems = $check->problems(['shop' => $this->dir], $themes);
        self::assertSame($checked, $check->checked());

        return array_map(
            fn (array $problem): array => [substr($problem['file'], strlen($this->dir) + 1), $problem['line'], (string) preg_replace('~( \(expecting.*|\.)$~', '', $problem['message']) . (str_starts_with($problem['message'], 'Template "') ? '.' : '')],
            $problems,
        );
    }
}
