<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Twig;

use Twig\Environment;
use Twig\FileExtensionEscapingStrategy;
use Twig\Node\EmptyNode;
use Twig\Node\Expression\AbstractExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Expression\OperatorEscapeInterface;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\Node\Nodes;
use Twig\Node\PrintNode;
use Twig\Node\TextNode;
use Twig\NodeVisitor\NodeVisitorInterface;
use Twig\TwigFilter;

/**
 * A print right after the opener of a URL attribute goes through
 * `semitexa_safe_url`:
 *
 *     <a href="{{ link }}">   →   <a href="{{ link|semitexa_safe_url }}">
 *
 * Autoescape keeps a value from leaving the attribute, but `javascript:...`
 * needs no quote to run: a profile URL, a return-to parameter or a CMS link
 * printed into href was a stored or reflected XSS.
 *
 * The whole rule: in a template escaped as HTML, a `{{ ... }}` is filtered
 * when the template text right before it, in the same body, ends with
 * whitespace (or starts there), a URL attribute name, `=` and an optional
 * quote. Nothing is carried from one node to the next and no HTML is
 * modelled, so the rule also matches where the text is not an attribute at
 * all: inside a script, a comment, a textarea or a paragraph. That is
 * accepted: the filter changes only a value that is itself a script URL.
 *
 * The element is known only when the same text holds its `<name` and the
 * attributes after it up to this one; then the src of an image-like element,
 * a poster and a <link href> may show an SVG `data:` URL, and `data` counts
 * only on <object>. An element that is not known gets the strict check.
 *
 * Outside the rule, and in need of `|semitexa_safe_url` by hand:
 *  - a value put together from several prints (`href="{{ scheme }}:{{ rest }}"`,
 *    `href="{{ a }}{{ b }}"`): only the first print is filtered, alone;
 *  - a value whose start comes from a tag, a block, an include, a macro or an
 *    `{% if %}` (`href="{% if u %}{{ u }}{% endif %}"`);
 *  - an attribute whose name is printed, a macro argument, srcset, and a URL
 *    attribute assembled in PHP.
 * A value that starts with the template's own text (`href="/users/{{ id }}"`)
 * already has its scheme and is left alone.
 */
final class UrlAttributeNodeVisitor implements NodeVisitorInterface
{
    /** Attributes whose value is a URL a browser may navigate to or load. */
    private const URL_ATTRIBUTES = 'href|src|action|formaction|xlink:href|poster|cite|background|ping|data';

    /** The text right before a print that starts a URL attribute's value. */
    private const OPENER = '/(?:^|\s)(' . self::URL_ATTRIBUTES . ')\s*=\s*["\']?\z/i';

    /**
     * The same opener with its element in sight: `<name`, whole attributes
     * (no `>` anywhere, quotes paired), then the URL attribute. Matched only
     * against the text from the one `<` after the last `>`.
     */
    private const ELEMENT = '/^<([a-z][a-z0-9:-]*)'
        . '(?:[\s\/]++[^\s"\'>\/=]++(?:\s*+=\s*+(?:"[^">]*+"|\'[^\'>]*+\'|[^\s"\'>]++))?+)*?'
        . '\s++(?:' . self::URL_ATTRIBUTES . ')\s*+=\s*+["\']?+\z/i';

    /** Elements whose src only displays media: an SVG there cannot run script. */
    private const MEDIA_ELEMENTS = ['img', 'source', 'video', 'audio', 'track', 'input'];

    private bool $html = true;

    public function enterNode(Node $node, Environment $env): Node
    {
        if ($node instanceof ModuleNode) {
            $name = $node->getSourceContext()?->getName() ?? '';
            $this->html = FileExtensionEscapingStrategy::guess($name) === 'html';
        }
        if (!$this->html || $node instanceof AbstractExpression) {
            return $node;
        }
        $filter = $env->getFilter(SafeUrl::FILTER);
        if ($filter === null) {
            return $node;
        }

        $before = null;
        foreach ($node as $child) {
            if ($child instanceof PrintNode && $before instanceof TextNode) {
                $this->filterAfter($before, $child, $filter);
            }
            $before = $child;
        }

        return $node;
    }

    public function leaveNode(Node $node, Environment $env): Node
    {
        return $node;
    }

    public function getPriority(): int
    {
        // Before the escaper (0): the filtered print is escaped as usual.
        return -5;
    }

    private function filterAfter(TextNode $before, PrintNode $print, TwigFilter $filter): void
    {
        $text = $before->getAttribute('data');
        $expr = $print->getNode('expr');
        if (!is_string($text) || !$expr instanceof AbstractExpression || preg_match(self::OPENER, $text, $m) !== 1) {
            return;
        }
        $attribute = strtolower($m[1]);
        // null: the text does not show the element this attribute is on. It is
        // ambiguous, and so unknown, when a second `<` follows the last `>`
        // (`<a <link href=`) or that `>` may sit inside a quoted value: an odd
        // number of either quote before it (`<object a="><b c="" data=`).
        $p = strrpos($text, '>');
        $head = $p === false ? '' : substr($text, 0, $p + 1);
        $tail = $p === false ? $text : substr($text, $p + 1);
        $open = strpos($tail, '<');
        $element = $open !== false && substr_count($tail, '<') === 1
            && substr_count($head, '"') % 2 === 0 && substr_count($head, "'") % 2 === 0
            && preg_match(self::ELEMENT, substr($tail, $open), $m) === 1
            ? strtolower($m[1])
            : null;
        if ($attribute === 'data' && $element !== null && $element !== 'object') {
            return;
        }

        $download = $attribute === 'href' && ($element === 'a' || $element === 'area');
        $print->setNode('expr', $this->wrap($expr, $filter, $this->isMedia($element, $attribute), $download));
    }

    private function wrap(AbstractExpression $expr, TwigFilter $filter, bool $media, bool $download): AbstractExpression
    {
        if ($expr instanceof OperatorEscapeInterface) {
            foreach ($expr->getOperandNamesToEscape() as $name) {
                $operand = $expr->getNode($name);
                if ($operand instanceof AbstractExpression) {
                    $expr->setNode($name, $this->wrap($operand, $filter, $media, $download));
                }
            }

            return $expr;
        }
        if ($expr instanceof ConstantExpression || $this->alreadyFiltered($expr)) {
            return $expr;
        }

        $line = $expr->getTemplateLine();
        $arguments = match (true) {
            $download => new Nodes([new ConstantExpression(false, $line), new ConstantExpression(true, $line)]),
            $media => new Nodes([new ConstantExpression(true, $line)]),
            default => new EmptyNode(),
        };

        return new FilterExpression($expr, $filter, $arguments, $expr->getTemplateLine());
    }

    /** `src` of an <img>, <source>, <video>, ..., `href` of a <link>, or any `poster`: the URL is only displayed. */
    private function isMedia(?string $element, string $attribute): bool
    {
        return match ($attribute) {
            'poster' => true,
            // <link href> is an icon or a stylesheet: fetched, never navigated to.
            'href' => $element === 'link',
            'src' => in_array($element, self::MEDIA_ELEMENTS, true),
            default => false,
        };
    }

    private function alreadyFiltered(AbstractExpression $expr): bool
    {
        if (!$expr instanceof FilterExpression || !$expr->hasAttribute('twig_callable')) {
            return false;
        }
        $callable = $expr->getAttribute('twig_callable');

        return $callable instanceof TwigFilter && $callable->getName() === SafeUrl::FILTER;
    }
}
