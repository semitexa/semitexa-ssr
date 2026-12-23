<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Template;

use Twig\Environment;
use Twig\Error\Error;
use Twig\Node\EmbedNode;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\ImportNode;
use Twig\Node\IncludeNode;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\Source;

/**
 * Compiles templates without rendering them: a syntax error, an unknown filter or function, and a
 * parent or an include that does not exist are found with no page opened. Nothing is written to the
 * compile cache. A template named by an expression cannot be checked here.
 */
final class TemplateCheck
{
    private int $checked = 0;

    public function __construct(private readonly Environment $twig) {}

    /**
     * @param array<string, string> $roots the namespace a page names it by (`@name/…`) => the directory read for *.twig
     *
     * @return list<array{file: string, line: int|null, message: string}>
     */
    public function problems(array $roots): array
    {
        $problems = [];
        foreach (self::templates($roots) as $path => $name) {
            $this->checked++;
            $code = @file_get_contents($path);
            if ($code === false) {
                $problems[] = ['file' => $path, 'line' => null, 'message' => 'The template could not be read.'];
                continue;
            }
            $source = new Source($code, $name, $path);
            try {
                $module = $this->twig->parse($this->twig->tokenize($source));
                $this->twig->compile($module);
            } catch (Error $error) {
                $problems[] = ['file' => $path, 'line' => $error->getTemplateLine() > 0 ? $error->getTemplateLine() : null, 'message' => $error->getRawMessage()];
                continue;
            }
            foreach ($this->missing($module) as [$name, $line]) {
                $problems[] = ['file' => $path, 'line' => $line, 'message' => sprintf('Template "%s" does not exist.', $name)];
            }
        }

        return $problems;
    }

    public function checked(): int
    {
        return $this->checked;
    }

    /** @return list<array{string, int}> */
    private function missing(Node $node, bool $parentMayBeMissing = false): array
    {
        $missing = [];
        $named = match (true) {
            $node instanceof ModuleNode => $node->hasNode('parent') && !$parentMayBeMissing ? $node->getNode('parent') : null,
            // An embed's own body is a template of its own, whose parent is the one named.
            $node instanceof EmbedNode => null,
            $node instanceof IncludeNode => $node->getAttribute('ignore_missing') === true ? null : $node->getNode('expr'),
            $node instanceof ImportNode => $node->getNode('expr'),
            $node instanceof FunctionExpression && $node->getAttribute('name') === 'include' => self::included($node),
            default => null,
        };
        if ($named instanceof ConstantExpression) {
            $name = $named->getAttribute('value');
            if (is_string($name) && !$this->twig->getLoader()->exists($name)) {
                $missing[] = [$name, $named->getTemplateLine()];
            }
        }
        foreach ($node as $child) {
            array_push($missing, ...$this->missing($child));
        }
        if ($node instanceof ModuleNode) {
            $bodies = $node->getAttribute('embedded_templates');
            $waived = self::embedsThatMayMiss($node);
            foreach (is_iterable($bodies) ? $bodies : [] as $embedded) {
                if ($embedded instanceof Node) {
                    array_push($missing, ...$this->missing($embedded, in_array($embedded->getAttribute('index'), $waived, true)));
                }
            }
        }

        return $missing;
    }

    /** @return list<mixed> the bodies of `embed … ignore missing`, by the index Twig gives each */
    private static function embedsThatMayMiss(Node $node): array
    {
        $found = $node instanceof EmbedNode && $node->getAttribute('ignore_missing') === true ? [$node->getAttribute('index')] : [];
        foreach ($node as $child) {
            array_push($found, ...self::embedsThatMayMiss($child));
        }

        return $found;
    }

    /** What `include('x')` names, unless it says a missing one is fine, or may say so when drawn. */
    private static function included(FunctionExpression $call): ?Node
    {
        /** @var array<int|string, Node> $given */
        $given = [];
        foreach ($call->getNode('arguments') as $name => $argument) {
            // Twig takes ignoreMissing and ignore_missing for one name.
            $given[strtolower(str_replace('_', '', (string) $name))] = $argument;
        }
        $waiver = $given['ignoremissing'] ?? $given[3] ?? null;
        if ($waiver !== null && !($waiver instanceof ConstantExpression && !$waiver->getAttribute('value'))) {
            return null;
        }

        return $given[0] ?? $given['template'] ?? null;
    }

    /**
     * @param array<string, string> $roots
     *
     * @return array<string, string> file => the name it is known by
     */
    private static function templates(array $roots): array
    {
        $found = [];
        foreach ($roots as $namespace => $root) {
            if (!is_dir($root)) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'twig') {
                    $found[$file->getPathname()] = '@' . $namespace . '/' . ltrim(substr($file->getPathname(), strlen($root)), '/');
                }
            }
        }
        ksort($found);

        return $found;
    }
}
