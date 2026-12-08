<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Attribute;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Attribute\Capability;
use Semitexa\Ssr\Attribute\WithTransport;

/**
 * The public-feed branch of the ssr.transport recipe is copied word for word by
 * agents (ai:ask mechanisms --id=ssr.transport). On 2026-12-04 a bare
 * openFeedChannel(...) in an inline <script> opened nothing: it is not a global.
 * The recipe has to carry the import, the page module and its manifest entry.
 */
final class WithTransportPublicFeedRecipeTest extends TestCase
{
    #[Test]
    public function the_feed_script_imports_open_feed_channel_from_platform_ui_core(): void
    {
        $usage = self::usage();

        self::assertStringContainsString("import { openFeedChannel, onReady } from 'platform-ui/core';", $usage);
        self::assertStringContainsString("feed: 'board.feed'", $usage);
        self::assertStringContainsString("name: 'board.feed'", $usage, 'the feed option names the payload route the recipe declares');
        self::assertStringContainsString("{{ asset_require('Shop:js:board-live') }}", $usage);
    }

    #[Test]
    public function the_manifest_snippet_declares_that_script_a_page_module(): void
    {
        $manifest = self::manifestSnippet(self::usage());

        self::assertSame('Shop', $manifest['module'] ?? null);
        self::assertSame(['js/**/*.js'], self::at($manifest, 'include')['js'] ?? null, 'a manifest without include is skipped');
        $entry = self::at(self::at($manifest, 'overrides'), 'js/board-live.js');
        self::assertSame('page', $entry['scope'] ?? null);
        self::assertSame('module', self::at($entry, 'attributes')['type'] ?? null, 'without type=module the import is a syntax error');
    }

    /**
     * @param array<mixed> $array
     * @return array<mixed>
     */
    private static function at(array $array, string $key): array
    {
        $value = $array[$key] ?? null;
        self::assertIsArray($value, "the manifest has '{$key}'");

        return $value;
    }

    private static function usage(): string
    {
        $attributes = (new \ReflectionClass(WithTransport::class))->getAttributes(Capability::class);
        self::assertCount(1, $attributes);

        return $attributes[0]->newInstance()->usage;
    }

    /** @return array<mixed> */
    private static function manifestSnippet(string $usage): array
    {
        $lines = explode("\n", $usage);
        $start = null;
        foreach ($lines as $i => $line) {
            if (str_contains($line, '"$schema": "semitexa://asset-manifest/v2"')) {
                $start = $i;
                break;
            }
        }
        self::assertNotNull($start, 'the recipe shows the assets.json entry');

        $json = '';
        foreach (array_slice($lines, $start) as $line) {
            $trimmed = ltrim($line);
            if (!str_starts_with($trimmed, '//')) {
                break;
            }
            $json .= substr($trimmed, 2) . "\n";
            if (str_ends_with(rtrim($trimmed), '} } }')) {
                break;
            }
        }

        $decoded = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
