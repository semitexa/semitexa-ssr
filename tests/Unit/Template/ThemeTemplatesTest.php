<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Template;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Ssr\Application\Service\Template\ThemeTemplates;

/** A theme draws from its own templates and from those of the themes it extends, never from another theme's. */
final class ThemeTemplatesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/theme-templates-' . bin2hex(random_bytes(6));
        foreach (['base/shop', 'day/shop', 'night/shop', 'night/blog'] as $directory) {
            mkdir("{$this->root}/src/theme/{$directory}/templates", 0o777, true);
        }
        mkdir("{$this->root}/src/theme/night/assets");
        $this->manifest('base', '{"id": "base"}');
        $this->manifest('day', '{"id": "day", "extends": "base"}');
        $this->manifest('night', '{"id": "night", "extends": "base"}');
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    #[Test]
    public function each_theme_has_its_own_and_its_parents_directories(): void
    {
        $themes = new ThemeTemplates($this->root);
        $at = fn (string $directory): string => "{$this->root}/src/theme/{$directory}/templates";

        self::assertSame([
            ['own' => [$at('base/shop') => 'shop'], 'drawsFrom' => [$at('base/shop') => 'shop']],
            ['own' => [$at('day/shop') => 'shop'], 'drawsFrom' => [$at('day/shop') => 'shop', $at('base/shop') => 'shop']],
            ['own' => [$at('night/blog') => 'blog', $at('night/shop') => 'shop'], 'drawsFrom' => [$at('night/blog') => 'blog', $at('night/shop') => 'shop', $at('base/shop') => 'shop']],
        ], $themes->themes());
        self::assertSame([], $themes->unreadable());
    }

    /** The packaged theme has no templates here, and stands between the project's theme and what it draws from. */
    #[Test]
    public function the_chain_goes_by_id_and_through_a_packaged_theme(): void
    {
        mkdir("{$this->root}/vendor/semitexa/theme-sky", 0o777, true);
        file_put_contents("{$this->root}/vendor/semitexa/theme-sky/theme.json", '{"id": "sky", "extends": "base"}');
        $this->manifest('night', '{"id": "night", "extends": "sky"}');

        self::assertContains('shop', $this->night());
        self::assertArrayHasKey("{$this->root}/src/theme/base/shop/templates", $this->night());

        $this->manifest('base', '{"id": "ground"}');
        file_put_contents("{$this->root}/vendor/semitexa/theme-sky/theme.json", '{"id": "sky", "extends": "ground"}');
        self::assertArrayNotHasKey("{$this->root}/src/theme/base/shop/templates", $this->night(), 'served as base only to a theme of that id');
    }

    /** @return array<string, string> */
    private function night(): array
    {
        return (new ThemeTemplates($this->root))->themes()[2]['drawsFrom'];
    }

    #[Test]
    public function a_ring_of_themes_ends_and_a_broken_manifest_is_named(): void
    {
        $this->manifest('base', '{"extends": "day"}');
        $this->manifest('night', '{"extends": ');
        $themes = new ThemeTemplates($this->root);

        self::assertCount(2, $themes->themes()[0]['drawsFrom']);
        self::assertSame(["{$this->root}/src/theme/night/theme.json"], $themes->unreadable());
    }

    #[Test]
    public function a_module_directory_that_cannot_be_listed_is_named(): void
    {
        $module = "{$this->root}/src/theme/night/blog";
        chmod($module, 0);
        try {
            // Root lists it all the same, and then nothing is missed.
            self::assertSame(is_readable($module) ? [] : [$module], (new ThemeTemplates($this->root))->unreadable());
        } finally {
            chmod($module, 0o777);
        }
    }

    #[Test]
    public function a_project_without_themes_has_none(): void
    {
        self::assertSame([], (new ThemeTemplates($this->root . '/src'))->themes());
    }

    private function manifest(string $theme, string $json): void
    {
        file_put_contents("{$this->root}/src/theme/{$theme}/theme.json", $json);
    }
}
