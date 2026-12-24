<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Template;

use Twig\Environment;
use Twig\Error\Error;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Node\EmbedNode;
use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\BlockReferenceExpression;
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

    /** @var array<string, string> directory of a theme's overrides => the namespace they stand in for, while one is read */
    private array $drawsFrom = [];

    public function __construct(private readonly Environment $twig) {}

    /**
     * @param array<string, string> $roots the namespace a page names it by (`@name/…`) => the directory read for *.twig
     * @param list<array{own: array<string, string>, drawsFrom: array<string, string>}> $themes {@see ThemeTemplates::themes()}
     *
     * @return list<array{file: string, line: int|null, message: string}>
     */
    public function problems(array $roots, array $themes = []): array
    {
        $problems = [];
        foreach ($roots as $namespace => $root) {
            array_push($problems, ...$this->under($root, $namespace));
        }
        // A theme may add a part that only its own templates, and those of a theme that extends it, name.
        foreach ($themes as $theme) {
            $this->drawsFrom = $theme['drawsFrom'];
            foreach ($theme['own'] as $root => $namespace) {
                array_push($problems, ...$this->under($root, $namespace));
            }
        }
        $this->drawsFrom = [];

        return $problems;
    }

    /** @return list<array{file: string, line: int|null, message: string}> */
    private function under(string $root, string $namespace): array
    {
        $problems = [];
        foreach (self::templates($root, $namespace) as $path => $name) {
            $this->checked++;
            $code = @file_get_contents($path);
            if ($code === false) {
                $problems[] = ['file' => $path, 'line' => null, 'message' => 'The template could not be read.'];
                continue;
            }
            $source = new Source($code, $name, $path);
            $loader = $this->twig->getLoader();
            if (!$loader->exists($name)) {
                // Compiling asks the loader for its own name, and a part only a theme has is unknown to it.
                $this->twig->setLoader(new ChainLoader([$loader, new ArrayLoader([$name => $code])]));
            }
            try {
                $module = $this->twig->parse($this->twig->tokenize($source));
                $this->twig->compile($module);
            } catch (Error $error) {
                $problems[] = ['file' => $path, 'line' => $error->getTemplateLine() > 0 ? $error->getTemplateLine() : null, 'message' => $error->getRawMessage()];
                continue;
            } finally {
                $this->twig->setLoader($loader);
            }
            foreach ($this->missing($module) as [$names, $line]) {
                $problems[] = ['file' => $path, 'line' => $line, 'message' => match (count($names)) {
                    0 => 'The list of templates is empty: there is none to take.',
                    1 => sprintf('Template "%s" does not exist.', $names[0]),
                    default => sprintf('None of the templates "%s" exists.', implode('", "', $names)),
                }];
            }
        }

        return $problems;
    }

    public function checked(): int
    {
        return $this->checked;
    }

    /** @return list<array{list<string>, int}> what is named, one or a list to take the first of, and where */
    private function missing(Node $node, bool $parentMayBeMissing = false): array
    {
        $missing = [];
        $named = match (true) {
            $node instanceof ModuleNode => $node->hasNode('parent') && !$parentMayBeMissing ? $node->getNode('parent') : null,
            // An embed's own body is a template of its own, whose parent is the one named.
            $node instanceof EmbedNode => null,
            $node instanceof IncludeNode => $node->getAttribute('ignore_missing') === true ? null : $node->getNode('expr'),
            $node instanceof ImportNode => $node->getNode('expr'),
            $node instanceof FunctionExpression && $node->getAttribute('name') === 'include' => self::included($node, 3),
            $node instanceof FunctionExpression && $node->getAttribute('name') === 'source' => self::included($node, 1),
            $node instanceof BlockReferenceExpression && $node->hasNode('template') => $node->getNode('template'),
            default => null,
        };
        // `use` keeps what it names beside the body, in a node of no class of its own.
        $all = [$named, ...array_map(static fn (Node $trait): Node => $trait->getNode('template'), $node instanceof ModuleNode ? iterator_to_array($node->getNode('traits'), false) : [])];
        foreach ($all as $one) {
            $names = self::constant($one);
            if ($one !== null && $names !== null && array_filter($names, $this->exists(...)) === []) {
                $missing[] = [$names, $one->getTemplateLine()];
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

    /** @return list<string>|null the names a template or a list of them is given by; null where one is known only when drawn */
    private static function constant(?Node $named): ?array
    {
        $names = [];
        foreach ($named instanceof ArrayExpression ? array_column($named->getKeyValuePairs(), 'value') : [$named] as $one) {
            $name = $one instanceof ConstantExpression ? $one->getAttribute('value') : null;
            if (!is_string($name)) {
                return null;
            }
            $names[] = $name;
        }

        return $names;
    }

    private function exists(string $name): bool
    {
        if ($this->twig->getLoader()->exists($name)) {
            return true;
        }
        // As ThemeAwareTwigLoader finds it: by the module's name, in either spelling, and inside that directory.
        if (preg_match('#^@(?:project-layouts-)?([^/]+)/([^/].*)$#', $name, $asked) === 1 && !str_contains($asked[2], '..')) {
            foreach ($this->drawsFrom as $root => $namespace) {
                $file = $namespace === $asked[1] ? realpath("{$root}/{$asked[2]}") : false;
                if ($file !== false && str_starts_with($file, realpath($root) . '/') && is_file($file)) {
                    return true;
                }
            }
        }

        return false;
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

    /** What `include('x')` or `source('x')` names, unless it says a missing one is fine, or may say so when drawn. */
    private static function included(FunctionExpression $call, int $waiverAt): ?Node
    {
        /** @var array<int|string, Node> $given */
        $given = [];
        foreach ($call->getNode('arguments') as $name => $argument) {
            // Twig takes ignoreMissing and ignore_missing for one name.
            $given[strtolower(str_replace('_', '', (string) $name))] = $argument;
        }
        $waiver = $given['ignoremissing'] ?? $given[$waiverAt] ?? null;
        if ($waiver !== null && !($waiver instanceof ConstantExpression && !$waiver->getAttribute('value'))) {
            return null;
        }

        return $given[0] ?? $given['template'] ?? $given['name'] ?? null;
    }

    /** @return array<string, string> file => the name it is known by */
    private static function templates(string $root, string $namespace): array
    {
        $found = [];
        if (!is_dir($root)) {
            return [];
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'twig') {
                $found[$file->getPathname()] = '@' . $namespace . '/' . ltrim(substr($file->getPathname(), strlen($root)), '/');
            }
        }
        ksort($found);

        return $found;
    }
}
