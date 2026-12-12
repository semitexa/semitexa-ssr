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
 * Wraps a print that opens a URL attribute's value in {@see SafeUrl}:
 *
 *     <a href="{{ link }}">    →    <a href="{{ link|semitexa_safe_url }}">
 *
 * Autoescape keeps a value from leaving the attribute, but `javascript:...`
 * needs no quote to run: a profile URL, a return-to parameter or a CMS link
 * printed into href was a stored or reflected XSS. Only a print at the START
 * of the value (whitespace aside, which a browser strips) can set the scheme;
 * `href="/users/{{ id }}"` already has one, so it is left alone.
 *
 * It runs before the escaper (lower priority runs first), and the filter
 * preserves the value's safety, so a value already marked safe (asset(),
 * route URLs) is not escaped twice. A ternary is wrapped branch by branch, as
 * the escaper does, and a literal branch is the author's own and left as it
 * is. Only templates escaped as HTML are touched (a .js, .css or .txt
 * template has no attributes).
 *
 * What it does not see: a print whose attribute opens in another node (the
 * value inside an {% if %}, {% block %} or {% apply %} within the attribute,
 * a macro argument), srcset and <object data>, or a URL attribute assembled
 * in PHP. Those still need `|semitexa_safe_url` by hand.
 */
final class UrlAttributeNodeVisitor implements NodeVisitorInterface
{
    /** A URL attribute whose value starts here: `href="`, `src='`, `action=`. */
    private const OPENS_URL_VALUE = '/(?:^|[\s"\'\/])(href|src|action|formaction|xlink:href|poster|cite|background|ping)\s*=\s*["\']?\s*$/i';

    /** Elements whose src only displays media: an SVG there cannot run script. */
    private const MEDIA_ELEMENTS = ['img', 'source', 'video', 'audio', 'track', 'input'];

    private bool $html = true;

    public function enterNode(Node $node, Environment $env): Node
    {
        if ($node instanceof ModuleNode) {
            $name = $node->getSourceContext()?->getName() ?? '';
            $this->html = FileExtensionEscapingStrategy::guess($name) === 'html';
        }

        return $node;
    }

    public function leaveNode(Node $node, Environment $env): Node
    {
        $filter = $env->getFilter(SafeUrl::FILTER);
        if ($filter === null || !$this->html) {
            return $node;
        }

        $previous = null;
        foreach ($node as $child) {
            $text = $previous instanceof TextNode ? $previous->getAttribute('data') : null;
            if ($child instanceof PrintNode && is_string($text) && preg_match(self::OPENS_URL_VALUE, $text, $m) === 1) {
                $expr = $child->getNode('expr');
                if ($expr instanceof AbstractExpression) {
                    $child->setNode('expr', $this->wrap($expr, $filter, $this->isMedia($text, strtolower($m[1]))));
                }
            }
            $previous = $child;
        }

        return $node;
    }

    public function getPriority(): int
    {
        // Before the escaper (0): it must see the filter to keep the safety.
        return -5;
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

    /** `src` of an <img>, <source>, <video>, ..., `href` of a <link>, or any `poster`: the URL is only displayed. */
    private function isMedia(string $text, string $attribute): bool
    {
        if ($attribute === 'poster') {
            return true;
        }
        if (!in_array($attribute, ['src', 'href'], true) || preg_match_all('/<([a-z][a-z0-9-]*)/i', $text, $tags) < 1) {
            return false;
        }
        $tag = strtolower((string) end($tags[1]));

        // <link href> is an icon or a stylesheet: fetched, never navigated to.
        return $attribute === 'href' ? $tag === 'link' : in_array($tag, self::MEDIA_ELEMENTS, true);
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
