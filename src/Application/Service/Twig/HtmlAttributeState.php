<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Twig;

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
    private const RAW_TEXT = ['script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'noscript', 'plaintext'];

    /** The element of the tag being read, lowercase; '' for a closing tag. */
    public string $tag = '';

    /** The attribute whose value is being read, lowercase. */
    public string $attribute = '';

    /** The value's quote, or '' when unquoted. */
    public string $quote = '';

    private int $state = self::OUT;

    /** The raw-text element whose body is being read. */
    private string $rawTag = '';

    /** Whether the value has anything but whitespace so far. */
    private bool $valueStarted = false;

    public function scan(string $text): void
    {
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $c = $text[$i];
            switch ($this->state) {
                case self::OUT:
                    if ($c !== '<') {
                        break;
                    }
                    if (substr($text, $i, 4) === '<!--') {
                        $this->state = self::COMMENT;
                        $i += 3;
                    } elseif (preg_match('/\G<([a-zA-Z][a-zA-Z0-9-]*)/', $text, $m, 0, $i) === 1) {
                        $this->tag = strtolower($m[1]);
                        $this->state = self::TAG;
                        $i += strlen($m[0]) - 1;
                    } elseif (($text[$i + 1] ?? '') === '/') {
                        $this->tag = '';
                        $this->state = self::TAG;
                    }
                    break;
                case self::RAW:
                    $close = '</' . $this->rawTag;
                    if ($c === '<' && strncasecmp(substr($text, $i, strlen($close)), $close, strlen($close)) === 0
                        && preg_match('/\G[\s\/>]|\G$/', $text, $m, 0, $i + strlen($close)) === 1) {
                        $this->rawTag = '';
                        $this->tag = '';
                        $this->state = self::TAG;
                        $i += strlen($close) - 1;
                    }
                    break;
                case self::COMMENT:
                    if (substr($text, $i, 3) === '-->') {
                        $this->state = self::OUT;
                        $i += 2;
                    }
                    break;
                case self::AFTER_NAME:
                    if ($c === '=') {
                        $this->state = self::EQ;
                        break;
                    }
                    if (ctype_space($c)) {
                        break;
                    }
                    // Another attribute, or the end of the tag.
                    $this->state = self::TAG;
                    // no break
                case self::TAG:
                    if ($c === '>') {
                        $this->closeTag();
                    } elseif (!ctype_space($c) && $c !== '/') {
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
                        $this->closeTag();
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
                        $this->closeTag();
                    } elseif (ctype_space($c)) {
                        $this->state = self::TAG;
                    }
                    break;
            }
        }
    }

    /** The `>` of a tag: a raw-text element's body follows, else plain HTML. */
    private function closeTag(): void
    {
        if (in_array($this->tag, self::RAW_TEXT, true)) {
            $this->rawTag = $this->tag;
            $this->state = self::RAW;

            return;
        }
        $this->state = self::OUT;
    }

    /**
     * A print here would open the value of one of these attributes: right
     * after `name=` or inside its quotes with nothing but whitespace before.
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

        return $this->state === self::VALUE && !$this->valueStarted;
    }

    /** Something printed here: a value it sits in has started; one after `=` is unquoted. */
    public function sawContent(): void
    {
        if ($this->state === self::VALUE) {
            $this->valueStarted = true;
        } elseif ($this->state === self::EQ) {
            $this->quote = '';
            $this->valueStarted = true;
            $this->state = self::UNQUOTED;
        }
    }
}
