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
 * The element is never read: which tag a parser opens cannot be told from
 * a slice of template text without modelling HTML. So every filtered value
 * gets the same strict check, `data` counts on any element, and only
 * `poster` (always an image) may show an SVG `data:` URL. An <img src> that
 * shows an SVG `data:` URL writes `|semitexa_safe_url(true)`, a link to a
 * text or PDF `data:` URL `|semitexa_safe_url(false, true)`.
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
        // A poster is always an image: an SVG there is displayed, never run.
        $print->setNode('expr', $this->wrap($expr, $filter, strtolower($m[1]) === 'poster'));
    }

    private function wrap(AbstractExpression $expr, TwigFilter $filter, bool $media): AbstractExpression
    {
        if ($expr instanceof OperatorEscapeInterface) {
            foreach ($expr->getOperandNamesToEscape() as $name) {
                $operand = $expr->getNode($name);
                if ($operand instanceof AbstractExpression) {
                    $expr->setNode($name, $this->wrap($operand, $filter, $media));
                }
            }

            return $expr;
        }
        if ($expr instanceof ConstantExpression || $this->alreadyFiltered($expr)) {
            return $expr;
        }

        $arguments = $media
            ? new Nodes([new ConstantExpression(true, $expr->getTemplateLine())])
            : new EmptyNode();

        return new FilterExpression($expr, $filter, $arguments, $expr->getTemplateLine());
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
