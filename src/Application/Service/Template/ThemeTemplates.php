<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Template;

/**
 * Where the themes of a project keep their own versions of the modules' templates,
 * `src/theme/<theme>/<module>/templates`, and which of those directories each theme draws from: its
 * own and those of the themes it extends, as {@see ThemeAwareTwigLoader} walks the chain.
 */
final class ThemeTemplates
{
    /** @var array<string, array<string, string>> theme, by its directory's name, which the loader takes for its id => its directories => the module each stands in for */
    private array $own = [];

    /** @var array<string, string> theme id => the one it extends */
    private array $parents = [];

    /** @var list<string> directories and manifests that could not be read */
    private array $unreadable = [];

    public function __construct(string $projectRoot)
    {
        $themes = $projectRoot . '/src/theme';
        foreach (is_dir($themes) ? $this->directories($themes) : [] as $theme) {
            $this->own[$theme] = [];
            foreach ($this->directories("{$themes}/{$theme}") as $module) {
                if (in_array('templates', $this->directories("{$themes}/{$theme}/{$module}"), true)) {
                    $this->own[$theme]["{$themes}/{$theme}/{$module}/templates"] = $module;
                }
            }
        }
        // A theme is known by the id in its manifest, and may extend one that came with a package.
        foreach (['vendor/semitexa', 'packages', 'src/theme'] as $place) {
            foreach (glob("{$projectRoot}/{$place}/*/theme.json") ?: [] as $manifest) {
                $read = json_decode((string) @file_get_contents($manifest), true);
                if (!is_array($read)) {
                    $this->unreadable[] = $manifest;
                } elseif (is_string($read['extends'] ?? null)) {
                    $this->parents[is_string($read['id'] ?? null) ? $read['id'] : basename(dirname($manifest))] = $read['extends'];
                }
            }
        }
    }

    /** @return list<array{own: array<string, string>, drawsFrom: array<string, string>}> directory => module, theme by theme */
    public function themes(): array
    {
        $themes = [];
        foreach ($this->own as $theme => $own) {
            $drawsFrom = $own;
            $seen = [$theme => true];
            while (($theme = $this->parents[$theme] ?? null) !== null && !isset($seen[$theme])) {
                $seen[$theme] = true;
                $drawsFrom += $this->own[$theme] ?? [];
            }
            $themes[] = ['own' => $own, 'drawsFrom' => $drawsFrom];
        }

        return $themes;
    }

    /** @return list<string> */
    public function unreadable(): array
    {
        return $this->unreadable;
    }

    /** @return list<string> */
    private function directories(string $in): array
    {
        $names = @scandir($in);
        if ($names === false) {
            $this->unreadable[] = $in;

            return [];
        }

        return array_values(array_filter($names, static fn (string $name): bool => $name[0] !== '.' && is_dir("{$in}/{$name}")));
    }
}
