<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Twig;

use Twig\Error\SyntaxError;

/**
 * Where a template's HTML stands between its prints, read character by
 * character across the template's text: outside a tag, inside an opening tag,
 * just after `name=`, or inside an attribute value (quoted or not).
 *
 * Quote-aware, which is the point: in `<a title="1 > 0" href="{{ url }}">`
 * the `>` belongs to the title's value and the tag is still open; in
 * `<p title='Use href="{{ label }}"'>` the `href="` is title text, not an
 * attribute. A comment is skipped, and the body of a raw-text element
 * (`<script>`, `<style>`, `<textarea>`, `<title>`, ...) is read as the
 * browser reads it: text up to its own closing tag, so a `<a href="` inside
 * a script string opens nothing.
 *
 * What cannot be read one way is refused, with the template line, rather than
 * guessed: `<script/>` outside `<svg>`/`<math>` (HTML ignores the slash, so a
 * body follows), a print right after `</` in a raw-text body (it may or may
 * not close the element), and `{% if %}` branches that leave a tag in
 * different places (one inside a value, another not, or in another
 * attribute's).
 */
final class HtmlAttributeState
{
    private const OUT = 0;
    private const TAG = 1;
    private const AFTER_NAME = 2;
    private const EQ = 3;
    private const VALUE = 4;
    private const UNQUOTED = 5;
    private const COMMENT = 6;
    private const RAW = 7;

    /** Elements whose body is text up to their own closing tag. */
    private const RAW_TEXT = ['script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'plaintext'];

    /** Elements whose content is foreign (SVG, MathML). */
    private const FOREIGN = ['svg', 'math'];

    /** The element of the tag being read, lowercase; '' for a closing tag, '?' when unknown. */
    public string $tag = '';

    /** The attribute whose value is being read, lowercase. */
    public string $attribute = '';

    /** The value's quote, or '' when unquoted. */
    public string $quote = '';

    private int $state = self::OUT;

    /** The raw-text element whose body is being read. */
    private string $rawTag = '';

    /** Whether the value has the template's own text (not whitespace) so far. */
    private bool $valueStarted = false;

    /** The text ended on `<`: a print there is a tag's name. */
    private bool $openBracket = false;

    /** The tag being read has a `/` before its `>`. */
    private bool $selfClosing = false;

    /** A raw-text body's text ended on the start of its closing tag (`</scr`). */
    private bool $closingSplit = false;

    /** The element a closing tag being read names, lowercase. */
    private string $closing = '';

    /** How many `<svg>` / `<math>` elements are open. */
    private int $foreign = 0;

    /** The attribute name just read is one of several: `{% if %}` branches ended on different ones. */
    private bool $nameVaries = false;

    /** The line of the `{% if %}` that left $nameVaries. */
    private int $nameVariesLine = 0;

    /**
     * @param int $line the template line $text starts on, for a refusal
     *
     * @throws SyntaxError
     */
    public function scan(string $text, int $line = 0): void
    {
        $length = strlen($text);
        $this->openBracket = false;
        $this->closingSplit = false;
        for ($i = 0; $i < $length; $i++) {
            $c = $text[$i];
            switch ($this->state) {
                case self::OUT:
                    if ($c !== '<') {
                        break;
                    }
                    if ($i === $length - 1) {
                        $this->openBracket = true;
                    } elseif (substr($text, $i, 4) === '<!--') {
                        // `<!-->` and `<!--->` are whole (empty) comments.
                        $empty = preg_match('/\G<!---?>/', $text, $m, 0, $i) === 1;
                        $this->state = $empty ? self::OUT : self::COMMENT;
                        $i += $empty ? strlen($m[0]) - 1 : 3;
                    } elseif (preg_match('/\G<([a-zA-Z][a-zA-Z0-9-]*)/', $text, $m, 0, $i) === 1) {
                        $this->tag = strtolower($m[1]);
                        $this->closing = '';
                        $this->selfClosing = false;
                        $this->state = self::TAG;
                        $i += strlen($m[0]) - 1;
                    } elseif (($text[$i + 1] ?? '') === '/') {
                        $this->tag = '';
                        $this->closing = preg_match('/\G<\/([a-zA-Z][a-zA-Z0-9-]*)/', $text, $m, 0, $i) === 1 ? strtolower($m[1]) : '';
                        $this->state = self::TAG;
                    }
                    break;
                case self::RAW:
                    $close = '</' . $this->rawTag;
                    if ($c === '<' && strncasecmp(substr($text, $i, strlen($close)), $close, strlen($close)) === 0
                        && preg_match('/\G[\s\/>]|\G$/', $text, $m, 0, $i + strlen($close)) === 1) {
                        $this->rawTag = '';
                        $this->tag = '';
                        $this->closing = '';
                        $this->state = self::TAG;
                        $i += strlen($close) - 1;
                    }
                    break;
                case self::COMMENT:
                    if (preg_match('/\G--!?>/', $text, $m, 0, $i) === 1) {
                        $this->state = self::OUT;
                        $i += strlen($m[0]) - 1;
                    }
                    break;
                case self::AFTER_NAME:
                    if ($c === '=') {
                        if ($this->nameVaries) {
                            throw new SyntaxError(
                                'The attribute name before "=" depends on the branch of an {% if %}, so which attribute the value belongs to is not known. Write the whole attribute, name and quoted value, in each branch.',
                                $this->nameVariesLine > 0 ? $this->nameVariesLine : -1,
                            );
                        }
                        $this->state = self::EQ;
                        break;
                    }
                    if (ctype_space($c)) {
                        break;
                    }
                    $this->nameVaries = false;
                    // Another attribute, or the end of the tag.
                    $this->state = self::TAG;
                    // no break
                case self::TAG:
                    if ($c === '/') {
                        $this->selfClosing = true;
                        break;
                    }
                    if ($c === '>') {
                        $this->closeTag($line + substr_count($text, "\n", 0, $i));
                    } elseif (!ctype_space($c)) {
                        $this->selfClosing = false;
                        preg_match('/\G[^\s=>\/]+/', $text, $m, 0, $i);
                        $this->attribute = strtolower($m[0] ?? $c);
                        $this->state = self::AFTER_NAME;
                        $i += strlen($m[0] ?? $c) - 1;
                    }
                    break;
                case self::EQ:
                    if ($c === '"' || $c === "'") {
                        $this->quote = $c;
                        $this->valueStarted = false;
                        $this->state = self::VALUE;
                    } elseif ($c === '>') {
                        $this->closeTag($line + substr_count($text, "\n", 0, $i));
                    } elseif (!ctype_space($c)) {
                        $this->quote = '';
                        $this->valueStarted = true;
                        $this->state = self::UNQUOTED;
                    }
                    break;
                case self::VALUE:
                    if ($c === $this->quote) {
                        $this->state = self::TAG;
                    } elseif (!ctype_space($c)) {
                        $this->valueStarted = true;
                    }
                    break;
                case self::UNQUOTED:
                    if ($c === '>') {
                        $this->closeTag($line + substr_count($text, "\n", 0, $i));
                    } elseif (ctype_space($c)) {
                        $this->state = self::TAG;
                    }
                    break;
            }
        }
        // `</scr{{ x }}>`: the print may finish the closing tag.
        if ($this->state === self::RAW && preg_match('#</([a-zA-Z]*)$#', $text, $m) === 1
            && str_starts_with($this->rawTag, strtolower($m[1]))) {
            $this->closingSplit = true;
        }
    }

    /**
     * The `>` of a tag: a raw-text element's body follows, else plain HTML.
     *
     * @throws SyntaxError
     */
    private function closeTag(int $line): void
    {
        $this->state = self::OUT;
        if ($this->tag === '') {
            if (in_array($this->closing, self::FOREIGN, true) && $this->foreign > 0) {
                $this->foreign--;
            }

            return;
        }
        if (in_array($this->tag, self::FOREIGN, true)) {
            $this->foreign += $this->selfClosing ? 0 : 1;

            return;
        }
        if (!in_array($this->tag, self::RAW_TEXT, true)) {
            return;
        }
        if (!$this->selfClosing) {
            $this->rawTag = $this->tag;
            $this->state = self::RAW;

            return;
        }
        // `<script/>` is empty in SVG and MathML, but HTML ignores the slash
        // and a body follows, also inside <svg> under a <foreignObject>,
        // <desc> or <title> (HTML integration points), and a block or an
        // include does not say which one it is rendered into. Refused
        // everywhere rather than told apart.
        throw new SyntaxError(sprintf(
            'A self-closing <%1$s/> is not empty in HTML: the slash is ignored and what follows is read as the %1$s body (in <svg> too, under <foreignObject>, <desc> or <title>). Write <%1$s></%1$s>.',
            $this->tag,
        ), $line > 0 ? $line : -1);
    }

    /**
     * A print here is in the value of one of these attributes, and the value
     * has none of the template's own text before it (whitespace aside): right
     * after `name=`, inside its quotes, or after other prints and blocks.
     *
     * @param list<string> $attributes
     */
    public function atUrlValueStart(array $attributes): bool
    {
        if ($this->tag === '' || !in_array($this->attribute, $attributes, true)) {
            return false;
        }
        if ($this->state === self::EQ) {
            $this->quote = '';

            return true;
        }

        return ($this->state === self::VALUE || $this->state === self::UNQUOTED) && !$this->valueStarted;
    }

    /**
     * Something the template does not spell out was printed here (a print, a
     * block, an include): after `name=` it starts an unquoted value; after a
     * bare `<` it is a tag's name, unknown.
     *
     * @param int $line the template line of what was printed, for a refusal
     *
     * @throws SyntaxError
     */
    public function sawDynamic(int $line = 0): void
    {
        if ($this->state === self::EQ) {
            $this->quote = '';
            $this->valueStarted = false;
            $this->state = self::UNQUOTED;
        } elseif ($this->state === self::RAW && $this->closingSplit) {
            // `</scr{{ x }}>`: closed or not is known only when it renders.
            throw new SyntaxError(sprintf(
                'A print right after "</" in a <%1$s> body may or may not close the element. Write the closing tag whole (</%1$s>), or keep "</" and the print apart.',
                $this->rawTag,
            ), $line > 0 ? $line : -1);
        } elseif ($this->state === self::OUT && $this->openBracket) {
            $this->tag = '?';
            $this->selfClosing = false;
            $this->state = self::TAG;
        }
        $this->openBracket = false;
        $this->closingSplit = false;
    }

    /**
     * After branches that each started here: those that end inside a tag, so
     * the attributes after it are still read; else the first.
     *
     * Where they end inside different elements (`{% if e %}<img{% else %}
     * <embed{% endif %} src=`), the element is unknown: no exemption one of
     * them has is given to the other. Between attributes they may differ
     * (`{% if c %}checked{% endif %}`); a `=` after a name only some of them
     * wrote is refused when it is read. Inside or right before a value they
     * must agree on the attribute and its quote, or the template is refused;
     * the value counts as started only when every branch started it.
     *
     * @param non-empty-list<self> $ends
     * @param int                  $line the template line of the if, for a refusal
     *
     * @throws SyntaxError
     */
    public function becomeOneOf(array $ends, int $line = 0): void
    {
        $chosen = null;
        $tags = [];
        $places = [];
        $names = [];
        $started = true;
        foreach ($ends as $end) {
            if (in_array($end->state, [self::OUT, self::COMMENT, self::RAW], true)) {
                continue;
            }
            $tags[$end->tag] = true;
            if ($end->state === self::TAG || $end->state === self::AFTER_NAME) {
                $places['between attributes'] = true;
                $names[$end->state === self::AFTER_NAME && !$end->nameVaries ? $end->attribute : ''] = true;
                if ($chosen === null || ($chosen->state === self::TAG && $end->state === self::AFTER_NAME)) {
                    $chosen = $end;
                }

                continue;
            }
            $chosen ??= $end;
            $started = $started && $end->valueStarted;
            $places[match ($end->state) {
                self::EQ => 'right after ' . $end->attribute . '=',
                self::VALUE => 'inside ' . $end->attribute . '=' . $end->quote . '...' . $end->quote,
                default => 'inside the unquoted value of ' . $end->attribute,
            }] = true;
        }
        if (count($places) > 1) {
            throw new SyntaxError(sprintf(
                'The branches of this {%% if %%} leave the tag in different places (%s), so which attribute the text after it belongs to depends on the branch. Write the whole attribute, name and both quotes, in each branch.',
                implode('; ', array_keys($places)),
            ), $line > 0 ? $line : -1);
        }
        foreach (get_object_vars($chosen ?? $ends[0]) as $name => $value) {
            $this->{$name} = $value;
        }
        if ($chosen === null) {
            return;
        }
        if (count($tags) > 1) {
            $this->tag = '?';
        }
        if ($this->state === self::AFTER_NAME && count($names) > 1) {
            $this->nameVaries = true;
            $this->nameVariesLine = $line;
        } elseif ($this->state !== self::TAG && $this->state !== self::AFTER_NAME) {
            $this->valueStarted = $started;
        }
    }
}
