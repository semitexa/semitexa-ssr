<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Twig;

use Twig\Environment;
use Twig\Error\SyntaxError;
use Twig\FileExtensionEscapingStrategy;
use Twig\Node\BlockReferenceNode;
use Twig\Node\EmptyNode;
use Twig\Node\Expression\AbstractExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Expression\OperatorEscapeInterface;
use Twig\Node\Expression\Variable\LocalVariable;
use Twig\Node\IfNode;
use Twig\Node\ImportNode;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\Node\Nodes;
use Twig\Node\PrintNode;
use Twig\Node\SetNode;
use Twig\Node\TextNode;
use Twig\NodeVisitor\NodeVisitorInterface;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * A URL attribute whose value does not start with the template's own text is
 * checked as a whole, once it is rendered:
 *
 *     <a href="{% if u %}{{ u }}{% endif %}">
 *         →  {% set v %}{% if u %}{{ u }}{% endif %}{% endset %}{{ semitexa_safe_url_join(v) }}
 *
 * Autoescape keeps a value from leaving the attribute, but `javascript:...`
 * needs no quote to run: a profile URL, a return-to parameter or a CMS link
 * printed into href was a stored or reflected XSS. Everything between the
 * value's quotes (prints, ifs, loops, blocks, an apply) is captured as the
 * escaper renders it, and the captured HTML is checked: an empty first print,
 * a block that prints nothing, or a scheme split across prints or loop turns
 * cannot get past. A value that starts with the template's own text
 * (`href="/users/{{ id }}"`) already has its scheme and is left alone.
 *
 * The template is read in document order ({@see HtmlAttributeState}), quote
 * by quote and into the bodies of ifs, loops and blocks with the state they
 * start in, so a conditional attribute (`{% if u %}href="{{ u }}"{% endif %}`)
 * is seen, and a `>` or an `href="` inside another attribute's value is that
 * value's text. Where the closing quote is not in the same body as the
 * opening one, each print in the value gets `semitexa_safe_url` instead. Only
 * templates escaped as HTML.
 *
 * A template that cannot be read one way does not compile (a SyntaxError with
 * its line and what to write instead): a value closed inside a nested `{% if %}`
 * with another quote after it, an `{% import %}` or `{% from %}` inside a
 * value (rendered apart, its macros would not be seen after it), and what
 * {@see HtmlAttributeState} refuses. Not seen: a macro argument, srcset, or a URL
 * attribute assembled in PHP; those need the filter by hand.
 */
final class UrlAttributeNodeVisitor implements NodeVisitorInterface
{
    /** Attributes whose value is a URL a browser may navigate to or load. */
    private const URL_ATTRIBUTES = ['href', 'src', 'action', 'formaction', 'xlink:href', 'poster', 'cite', 'background', 'ping', 'data'];

    /** `data` is a URL only there ('?': an element the template does not spell out). */
    private const DATA_ELEMENTS = ['object', '?'];

    /** Elements whose src only displays media: an SVG there cannot run script. */
    private const MEDIA_ELEMENTS = ['img', 'source', 'video', 'audio', 'track', 'input'];

    private bool $html = true;

    private ?TwigFilter $filter = null;

    private ?TwigFunction $join = null;

    private ?ModuleNode $module = null;

    /** @var array<string, true> */
    private array $walkedBlocks = [];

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
        if (!$node instanceof ModuleNode || !$this->html) {
            return $node;
        }
        $this->filter = $env->getFilter(SafeUrl::FILTER);
        $this->join = $env->getFunction(SafeUrl::JOIN);
        if ($this->filter === null || $this->join === null) {
            return $node;
        }
        $this->module = $node;
        $this->walkedBlocks = [];

        $this->walk($node->getNode('body'), new HtmlAttributeState());
        // A block of a child template renders where its parent puts it, and a
        // macro where it is called: read from outside a tag.
        foreach ($node->getNode('blocks') as $name => $block) {
            if (!isset($this->walkedBlocks[(string) $name])) {
                $this->walkedBlocks[(string) $name] = true;
                $this->walk($block, new HtmlAttributeState());
            }
        }
        foreach ($node->getNode('macros') as $macro) {
            $this->walk($macro, new HtmlAttributeState());
        }
        $this->module = null;

        return $node;
    }

    public function getPriority(): int
    {
        // Before the escaper (0): the prints a value captures are escaped as usual.
        return -5;
    }

    /** Read $node in document order from $state, leaving $state where its output ends. */
    private function walk(Node $node, HtmlAttributeState $state): void
    {
        if ($node instanceof TextNode) {
            $text = $node->getAttribute('data');
            if (is_string($text)) {
                $state->scan($text, $node->getTemplateLine());
            }

            return;
        }
        if ($node instanceof PrintNode) {
            $this->printAt($node, $state);

            return;
        }
        if ($node instanceof AbstractExpression) {
            return;
        }
        if ($node instanceof SetNode) {
            // A captured body goes into a variable, printed who knows where.
            if ($node->getAttribute('capture') === true) {
                $this->walk($node->getNode('values'), new HtmlAttributeState());
            }

            return;
        }
        if ($node instanceof BlockReferenceNode) {
            $name = $node->getAttribute('name');
            $blocks = $this->module?->getNode('blocks');
            if (is_string($name) && $blocks !== null && $blocks->hasNode($name) && !isset($this->walkedBlocks[$name])) {
                $this->walkedBlocks[$name] = true;
                $this->walk($blocks->getNode($name), $state);

                return;
            }
            $state->sawDynamic($node->getTemplateLine());

            return;
        }
        if ($node instanceof IfNode) {
            $this->walkIf($node, $state);

            return;
        }
        $this->walkChildren($node, $state);
    }

    /** Each branch from where the if starts; after it, a branch that ends inside a tag wins. */
    private function walkIf(IfNode $node, HtmlAttributeState $state): void
    {
        $ends = [];
        $tests = $node->getNode('tests');
        for ($i = 1, $count = count($tests); $i < $count; $i += 2) {
            $branch = clone $state;
            $this->walk($tests->getNode((string) $i), $branch);
            $ends[] = $branch;
        }
        $branch = clone $state;
        if ($node->hasNode('else')) {
            $this->walk($node->getNode('else'), $branch);
        }
        $ends[] = $branch;
        $state->becomeOneOf($ends, $node->getTemplateLine());
    }

    private function walkChildren(Node $node, HtmlAttributeState $state): void
    {
        $children = [];
        foreach ($node as $key => $child) {
            $children[] = [$key, $child];
        }
        $count = count($children);
        for ($i = 0; $i < $count; $i++) {
            $child = $children[$i][1];
            $this->walk($child, $state);
            if (!$child instanceof TextNode || $i + 1 >= $count || !$this->atUrlValueStart($state)) {
                continue;
            }
            $end = $this->capture($node, $children, $i + 1, $state);
            if ($end !== null) {
                // The closing text now starts with the value's closing quote
                // (or the whitespace or `>` after an unquoted value).
                $state->sawDynamic();
                $i = $end - 1;
            }
        }
    }

    /**
     * Capture the value that starts at child $from, up to its closing quote
     * (or, unquoted, whitespace or `>`) in a later text of the same body, and
     * print it through semitexa_safe_url_join. Returns the index of the text
     * that closed the value, or null when this body does not close it.
     *
     * @param list<array{int|string, Node}> $children
     */
    private function capture(Node $parent, array $children, int $from, HtmlAttributeState $state): ?int
    {
        $join = $this->join;
        if ($join === null) {
            return null;
        }
        $quote = $state->quote;
        $count = count($children);
        for ($j = $from; $j < $count; $j++) {
            $text = $children[$j][1];
            if (!$text instanceof TextNode) {
                continue;
            }
            $data = $text->getAttribute('data');
            if (!is_string($data)) {
                return null;
            }
            $close = $quote !== '' ? strpos($data, $quote) : (preg_match('/[\s>]/', $data, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] : false);
            if ($close === false) {
                // Text inside the value; it is captured with the rest.
                continue;
            }

            $line = $children[$from][1]->getTemplateLine();
            $body = [];
            for ($k = $from; $k < $j; $k++) {
                $this->refuseInValue($children[$k][1], $quote, $state->attribute);
                $body[] = $children[$k][1];
            }
            if ($close > 0) {
                $body[] = new TextNode(substr($data, 0, $close), $text->getTemplateLine());
            }
            $value = new LocalVariable(null, $line);
            $media = $this->isMedia($state->tag, $state->attribute);
            $parent->setNode((string) $children[$from][0], new Nodes([
                new SetNode(true, $value, new Nodes($body, $line), $line),
                new PrintNode(new FunctionExpression(
                    $join,
                    new Nodes([new ConstantExpression($media, $line), $value]),
                    $line,
                ), $line),
            ], $line));
            for ($k = $from + 1; $k < $j; $k++) {
                $parent->setNode((string) $children[$k][0], new EmptyNode($line));
            }
            $text->setAttribute('data', substr($data, $close));

            return $j;
        }

        return null;
    }

    /**
     * What a captured value cannot hold: an import, whose macros would stay in
     * the capture, and the value's own closing quote in a nested body, which
     * would put the markup after it into the capture.
     *
     * @throws SyntaxError
     */
    private function refuseInValue(Node $node, string $quote, string $attribute): void
    {
        if ($node instanceof AbstractExpression || $node instanceof SetNode) {
            return;
        }
        if ($node instanceof ImportNode) {
            throw new SyntaxError(sprintf(
                'An {%% import %%} or {%% from %%} inside the value of "%s" is not seen after it: the value is rendered apart to be checked. Move it before the tag.',
                $attribute,
            ), $node->getTemplateLine());
        }
        if ($node instanceof TextNode) {
            $data = $node->getAttribute('data');
            if (is_string($data) && ($quote !== '' ? str_contains($data, $quote) : preg_match('/[\s>]/', $data) === 1)) {
                throw new SyntaxError(sprintf(
                    'The value of "%s" is closed inside a nested block ({%% if %%}, {%% for %%}, ...) and the template goes on to another closing quote. Open and close the value in the same block: put the block inside the quotes, or the whole attribute inside the block.',
                    $attribute,
                ), $node->getTemplateLine());
            }

            return;
        }
        foreach ($node as $child) {
            $this->refuseInValue($child, $quote, $attribute);
        }
    }

    private function atUrlValueStart(HtmlAttributeState $state): bool
    {
        return $state->atUrlValueStart(self::URL_ATTRIBUTES)
            && ($state->attribute !== 'data' || in_array($state->tag, self::DATA_ELEMENTS, true));
    }

    /** A print in a URL value that could not be captured: filtered on its own. */
    private function printAt(PrintNode $node, HtmlAttributeState $state): void
    {
        if ($this->filter !== null && $this->atUrlValueStart($state)) {
            $expr = $node->getNode('expr');
            if ($expr instanceof AbstractExpression) {
                $node->setNode('expr', $this->wrap($expr, $this->filter, $this->isMedia($state->tag, $state->attribute)));
            }
        }
        $state->sawDynamic($node->getTemplateLine());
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
