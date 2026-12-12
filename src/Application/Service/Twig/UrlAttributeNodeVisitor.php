<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Twig;

use Twig\Environment;
use Twig\FileExtensionEscapingStrategy;
use Twig\Node\EmptyNode;
use Twig\Node\Expression\AbstractExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Expression\OperatorEscapeInterface;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\Node\Nodes;
use Twig\Node\PrintNode;
use Twig\Node\TextNode;
use Twig\NodeTraverser;
use Twig\NodeVisitor\NodeVisitorInterface;
use Twig\NodeVisitor\SafeAnalysisNodeVisitor;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * A URL attribute whose value begins with a print is checked as a whole:
 *
 *     <a href="{{ a }}{{ b }}">    →    one semitexa_safe_url_join(a, b)
 *
 * Autoescape keeps a value from leaving the attribute, but `javascript:...`
 * needs no quote to run: a profile URL, a return-to parameter or a CMS link
 * printed into href was a stored or reflected XSS. The value is collected up
 * to its closing quote, the template's text and its prints together, and
 * checked once every part is printed: an empty first print or a scheme split
 * across prints (`{{ scheme }}:{{ rest }}`) cannot get past. A value that
 * starts with the template's own text (`href="/users/{{ id }}"`) already has
 * its scheme and is left alone.
 *
 * Each print in the value is escaped here as the escaper would have done it
 * (a literal and a value marked safe as they are; a ternary branch by
 * branch), so the joined value is HTML and the escaper leaves it. Only an
 * opening tag counts (not `href="` in a paragraph's text), and only templates
 * escaped as HTML.
 *
 * Where the value cannot be collected (an {% if %}, {% block %} or {% apply %}
 * inside it), the first print alone gets `semitexa_safe_url`. Not seen at all:
 * a print whose attribute opens in another node, a macro argument, srcset,
 * <object data>, or a URL attribute assembled in PHP; those need the filter
 * by hand.
 */
final class UrlAttributeNodeVisitor implements NodeVisitorInterface
{
    /** A URL attribute whose value starts here: `href="`, `src='`, `action=`. */
    private const OPENS_URL_VALUE = '/(?:^|[\s"\'\/])(href|src|action|formaction|xlink:href|poster|cite|background|ping)\s*=\s*(["\']?)\s*$/i';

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
        $join = $env->getFunction(SafeUrl::JOIN);
        $escape = $env->getFilter('escape');
        if ($filter === null || $join === null || $escape === null || !$this->html) {
            return $node;
        }

        $children = [];
        foreach ($node as $key => $child) {
            $children[] = [$key, $child];
        }

        $inTag = false;
        $tag = '';
        $count = count($children);
        for ($i = 0; $i < $count; $i++) {
            $child = $children[$i][1];
            if (!$child instanceof TextNode) {
                continue;
            }
            $text = $child->getAttribute('data');
            if (!is_string($text)) {
                continue;
            }
            [$inTag, $tag] = $this->tagState($text, $inTag, $tag);
            $next = $children[$i + 1][1] ?? null;
            if (!$inTag || !$next instanceof PrintNode || preg_match(self::OPENS_URL_VALUE, $text, $m) !== 1) {
                continue;
            }
            $media = $this->isMedia($tag, strtolower($m[1]));
            $end = $this->collect($node, $children, $i + 1, $m[2], $join, $escape, $media, $env);
            if ($end === null) {
                $expr = $next->getNode('expr');
                if ($expr instanceof AbstractExpression) {
                    $next->setNode('expr', $this->wrap($expr, $filter, $media));
                }
                continue;
            }
            // Carry on from the text that closed the value.
            $i = $end - 1;
        }

        return $node;
    }

    public function getPriority(): int
    {
        // Before the escaper (0): it must see the filter to keep the safety.
        return -5;
    }

    /**
     * Join the value that starts at $from into its first print, up to the
     * closing quote (or, unquoted, whitespace or `>`); the other parts become
     * empty text. Returns the index of the text that closed the value, or
     * null when something other than text and prints comes first.
     *
     * @param list<array{int|string, Node}> $children
     */
    private function collect(Node $parent, array $children, int $from, string $quote, TwigFunction $join, TwigFilter $escape, bool $media, Environment $env): ?int
    {
        $parts = [];
        $consumed = [];
        $count = count($children);
        for ($j = $from; $j < $count; $j++) {
            [$key, $child] = $children[$j];
            if ($child instanceof PrintNode) {
                $expr = $child->getNode('expr');
                if (!$expr instanceof AbstractExpression) {
                    return null;
                }
                $parts[] = $this->escaped($expr, $escape, $env);
                $consumed[] = $key;
                continue;
            }
            if (!$child instanceof TextNode) {
                return null;
            }
            $text = $child->getAttribute('data');
            if (!is_string($text)) {
                return null;
            }
            $close = $quote !== '' ? strpos($text, $quote) : (preg_match('/[\s>]/', $text, $mm, PREG_OFFSET_CAPTURE) === 1 ? $mm[0][1] : false);
            if ($close === false) {
                $parts[] = new ConstantExpression($text, $child->getTemplateLine());
                $consumed[] = $key;
                continue;
            }
            if ($close > 0) {
                $parts[] = new ConstantExpression(substr($text, 0, $close), $child->getTemplateLine());
            }

            $first = $parent->getNode((string) $consumed[0]);
            $line = $first->getTemplateLine();
            $first->setNode('expr', new FunctionExpression(
                $join,
                new Nodes([new ConstantExpression($media, $line), ...$parts]),
                $line,
            ));
            foreach (array_slice($consumed, 1) as $other) {
                $parent->setNode((string) $other, new TextNode('', $line));
            }
            $child->setAttribute('data', substr($text, $close));

            return $j;
        }

        return null;
    }

    /**
     * The print as the escaper would print it in HTML, by the escaper's own
     * safety analysis: a literal, a value marked safe or already escaped
     * (`|e('html_attr')`, `|raw`) as it is, a ternary branch by branch, and
     * a Markup at run time untouched (the escape filter's autoescape flag).
     */
    private function escaped(AbstractExpression $expr, TwigFilter $escape, Environment $env): AbstractExpression
    {
        if ($expr instanceof OperatorEscapeInterface) {
            foreach ($expr->getOperandNamesToEscape() as $name) {
                $operand = $expr->getNode($name);
                if ($operand instanceof AbstractExpression) {
                    $expr->setNode($name, $this->escaped($operand, $escape, $env));
                }
            }

            return $expr;
        }
        $analysis = new SafeAnalysisNodeVisitor();
        (new NodeTraverser($env, [$analysis]))->traverse($expr);
        $safe = $analysis->getSafe($expr);
        if (in_array('html', $safe, true) || in_array('all', $safe, true)) {
            return $expr;
        }
        $line = $expr->getTemplateLine();
        $arguments = new Nodes([
            new ConstantExpression('html', $line),
            new ConstantExpression(null, $line),
            new ConstantExpression(true, $line),
        ]);

        return new FilterExpression($expr, $escape, $arguments, $line);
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

    /**
     * Whether the text leaves us inside an opening tag, and which: `<img alt="`
     * opens one, `>` closes it, text with neither keeps the state (a print's
     * value in between, `" src="`).
     *
     * @return array{bool, string}
     */
    private function tagState(string $text, bool $inTag, string $tag): array
    {
        if (preg_match_all('/<([a-z][a-z0-9-]*)|>/i', $text, $marks, PREG_SET_ORDER) > 0) {
            foreach ($marks as $mark) {
                if (($mark[1] ?? '') !== '') {
                    $inTag = true;
                    $tag = strtolower($mark[1]);
                } else {
                    $inTag = false;
                }
            }
        }

        return [$inTag, $tag];
    }

    /** `src` of an <img>, <source>, <video>, ..., `href` of a <link>, or any `poster`: the URL is only displayed. */
    private function isMedia(string $tag, string $attribute): bool
    {
        return match ($attribute) {
            'poster' => true,
            // <link href> is an icon or a stylesheet: fetched, never navigated to.
            'href' => $tag === 'link',
            'src' => in_array($tag, self::MEDIA_ELEMENTS, true),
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
