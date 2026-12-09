<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Asset;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\ModuleRegistry;
use Semitexa\Core\Server\ShadowHosts;
use Semitexa\Core\Support\CoroutineLocal;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Ssr\Application\Service\Asset\AssetBundler;
use Semitexa\Ssr\Application\Service\Asset\AssetCollector;
use Semitexa\Ssr\Application\Service\Asset\AssetEntry;
use Semitexa\Ssr\Application\Service\Asset\AssetManager;
use Semitexa\Ssr\Application\Service\Asset\AssetRenderer;
use Semitexa\Ssr\Application\Service\Asset\ModuleAssetRegistry;
use Semitexa\Ssr\Application\Service\Asset\ShadowAssetPaths;
use Semitexa\Ssr\Application\Service\Asset\ShadowMarkup;
use Semitexa\Ssr\Application\Service\Asset\StaticAssetHandler;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;

/**
 * On a shadow host a page's assets are linked and served at /_/<id>/..., never
 * /assets/<module>/...: the 39 asset URLs of the demo home named the packages
 * it is built from (tk-shadow-ssr-plain-render, slice 1).
 */
final class ShadowAssetPathsTest extends TestCase
{
    private string $originalCwd;

    private string $projectRoot;

    private string|false $previousSecret = false;

    private string|false $previousBundle = false;

    /** ShadowHosts' coroutine-local entry; only it is cleared and put back. */
    private const SHADOW_HOST_KEY = 'semitexa.shadow_host';

    private mixed $previousShadowHost = null;

    /** @var array<string, mixed> the registries' instances before this test, put back after */
    private array $previousRegistries = [];

    protected function setUp(): void
    {
        $this->originalCwd = getcwd() ?: sys_get_temp_dir();
        $this->projectRoot = sys_get_temp_dir() . '/semitexa-shadow-assets-' . uniqid('', true);
        mkdir($this->projectRoot . '/src/modules/site/Application/Static/css', 0777, true);
        mkdir($this->projectRoot . '/src/modules/site/Application/Static/fonts', 0777, true);
        file_put_contents($this->projectRoot . '/composer.json', "{}\n");
        file_put_contents($this->projectRoot . '/src/modules/site/Application/Static/css/a.css', ".a{background:url(../fonts/f.woff2)}\n");
        file_put_contents($this->projectRoot . '/src/modules/site/Application/Static/css/b.css', ".b{color:blue}\n");
        file_put_contents($this->projectRoot . '/src/modules/site/Application/Static/fonts/f.woff2', 'font');

        $this->previousSecret = getenv('APP_SECRET');
        $this->previousBundle = getenv('SEMITEXA_ASSET_BUNDLE');
        putenv('APP_SECRET=shadow-asset-test-secret-0123456789abcdef');

        // Fresh registries of this test's own; the process's are put back
        // after, with whatever declarations and theme chain they held.
        foreach (self::registries() as $name => $property) {
            $this->previousRegistries[$name] = $property->getValue();
            $property->setValue(null, null);
        }

        chdir($this->projectRoot);
        ProjectRoot::reset();
        AssetManager::reset();
        AssetBundler::reset();
        ShadowAssetPaths::reset();
        $this->previousShadowHost = CoroutineLocal::get(self::SHADOW_HOST_KEY);
        CoroutineLocal::set(self::SHADOW_HOST_KEY, null);

        $moduleRegistry = new ModuleRegistry();
        ModuleAssetRegistry::setModuleRegistry($moduleRegistry);
        AssetCollector::setModuleRegistry($moduleRegistry);
    }

    protected function tearDown(): void
    {
        CoroutineLocal::set(self::SHADOW_HOST_KEY, $this->previousShadowHost);
        $this->previousSecret === false ? putenv('APP_SECRET') : putenv('APP_SECRET=' . $this->previousSecret);
        $this->previousBundle === false ? putenv('SEMITEXA_ASSET_BUNDLE') : putenv('SEMITEXA_ASSET_BUNDLE=' . $this->previousBundle);
        foreach (self::registries() as $name => $property) {
            $property->setValue(null, $this->previousRegistries[$name] ?? null);
        }
        chdir($this->originalCwd);
        ProjectRoot::reset();
        AssetManager::reset();
        AssetBundler::reset();
        ShadowAssetPaths::reset();
        $this->deleteDirectory($this->projectRoot);
    }

    #[Test]
    public function a_page_on_a_shadow_host_links_its_assets_by_a_neutral_path(): void
    {
        putenv('SEMITEXA_ASSET_BUNDLE=0');
        $collector = new AssetCollector();
        $collector->require('site:css:a');

        $normal = AssetRenderer::renderHead($collector);
        self::assertStringContainsString('/assets/site/css/a.css', $normal, 'another host is unchanged');

        ShadowHosts::enter('landing.test');
        $shadow = AssetRenderer::renderHead($collector);
        $id = ShadowAssetPaths::id('site');

        self::assertMatchesRegularExpression('/^[0-9a-f]{10}$/', $id);
        self::assertStringContainsString('/_/' . $id . '/css/a.css', $shadow);
        self::assertStringNotContainsString('/assets/', $shadow);
        self::assertStringNotContainsString('site', $shadow, 'the module is not named');
    }

    #[Test]
    public function the_versioned_url_and_the_entry_url_are_neutral_too(): void
    {
        ShadowHosts::enter('landing.test');
        $id = ShadowAssetPaths::id('site');

        self::assertStringStartsWith('/_/' . $id . '/css/a.css?v=', AssetManager::getUrl('css/a.css', 'site'));
        $entry = new AssetEntry(key: 'site:css:a', module: 'site', type: 'css', path: 'css/a.css');
        self::assertSame('/_/' . $id . '/css/a.css', $entry->toUrl());
    }

    #[Test]
    public function a_shadow_bundle_rewrites_its_urls_to_neutral_paths(): void
    {
        $entries = [
            new AssetEntry(key: 'site:css:a', module: 'site', type: 'css', path: 'css/a.css'),
            new AssetEntry(key: 'site:css:b', module: 'site', type: 'css', path: 'css/b.css'),
        ];
        $normal = AssetBundler::bundle($entries);
        self::assertIsArray($normal);
        self::assertStringStartsWith('/assets/ssr/bundle/', $normal[0]);

        ShadowHosts::enter('landing.test');
        $shadow = AssetBundler::bundle($entries);
        self::assertIsArray($shadow);
        self::assertCount(1, $shadow);
        self::assertStringStartsWith('/_/' . ShadowAssetPaths::id(ShadowAssetPaths::BUNDLES) . '/', $shadow[0], 'not the memo of the other host');
        self::assertStringNotContainsString(ShadowAssetPaths::id('ssr'), $shadow[0], "the bundle does not publish the id of ssr's runtime");

        $handler = new StaticAssetHandler(new ModuleRegistry());
        $served = self::spy();
        self::assertTrue($handler->handleShadow(self::request('GET', $shadow[0]), $served));
        self::assertSame(200, $served->statusCode);
        $bundles = ShadowAssetPaths::id(ShadowAssetPaths::BUNDLES);
        foreach (['/_/' . $bundles . '/../../../composer.json', '/_/' . $bundles . '/composer.json', '/_/' . $bundles . '/css/a.css'] as $uri) {
            self::assertFalse($handler->handleShadow(self::request('GET', $uri), self::spy()), "$uri: the bundles' id serves bundle files only");
        }

        $file = $this->projectRoot . '/public/assets/ssr/bundle/' . basename($shadow[0]);
        $css = (string) file_get_contents($file);
        self::assertStringContainsString('/_/' . ShadowAssetPaths::id('site') . '/fonts/f.woff2', $css);
        self::assertStringNotContainsString('/assets/', $css);
    }

    /**
     * The page's data-ui-* names are renamed on a shadow host (ShadowMarkup), so
     * a stylesheet served at a neutral path is too, bundled or not: dev links
     * platform-ui's components.css on its own (tk-shadow-ssr-plain-render).
     */
    #[Test]
    public function a_shadow_stylesheet_selects_by_the_renamed_attributes(): void
    {
        file_put_contents($this->projectRoot . '/src/modules/site/Application/Static/css/c.css', '[data-ui-component="button"]{color:red}' . "\n");
        $handler = new StaticAssetHandler(new ModuleRegistry());
        $uri = '/_/' . ShadowAssetPaths::id('site') . '/css/c.css';

        $served = self::spy();
        self::assertTrue($handler->handleShadow(self::request('GET', $uri), $served));
        self::assertSame(200, $served->statusCode);
        self::assertIsString($served->sentFile);
        $css = (string) file_get_contents($served->sentFile);
        self::assertStringContainsString('[data-' . ShadowMarkup::token() . '-component="button"]', $css, 'the page and its styles carry the same names');
        self::assertStringNotContainsString('data-ui-', $css);
        self::assertSame('"' . hash('sha256', $css) . '"', $served->headersSet['ETag'] ?? null, 'the ETag names the bytes served');

        $plain = self::spy();
        self::assertTrue($handler->handleShadow(self::request('GET', '/_/' . ShadowAssetPaths::id('site') . '/css/b.css'), $plain));
        self::assertSame($this->projectRoot . '/src/modules/site/Application/Static/css/b.css', $plain->sentFile, 'nothing to rename: the file itself');
    }

    /**
     * A deploy that keeps a stylesheet's size and mtime and changes its bytes
     * is served the new bytes: the worker's memo is keyed by content, as the
     * gzip twin is (CodeRabbit, ssr#215).
     */
    #[Test]
    public function a_shadow_stylesheet_changed_in_place_is_served_anew(): void
    {
        $file = $this->projectRoot . '/src/modules/site/Application/Static/css/e.css';
        $uri = '/_/' . ShadowAssetPaths::id('site') . '/css/e.css';
        $handler = new StaticAssetHandler(new ModuleRegistry());
        file_put_contents($file, '[data-ui-x]{color:red}');
        touch($file, 1_700_000_000);
        $first = self::spy();
        self::assertTrue($handler->handleShadow(self::request('GET', $uri), $first));

        file_put_contents($file, '[data-ui-x]{color:tan}');
        touch($file, 1_700_000_000);
        clearstatcache();
        $second = self::spy();
        self::assertTrue($handler->handleShadow(self::request('GET', $uri), $second));

        self::assertIsString($second->sentFile);
        self::assertSame('[data-' . ShadowMarkup::token() . '-x]{color:tan}', file_get_contents($second->sentFile));
        self::assertNotSame($first->headersSet['ETag'] ?? null, $second->headersSet['ETag'] ?? null);
    }

    /** No cache to write to: the renamed bytes from memory, never the original (Fable on ssr#215). */
    #[Test]
    public function a_shadow_stylesheet_that_cannot_be_cached_is_still_served_renamed(): void
    {
        file_put_contents($this->projectRoot . '/src/modules/site/Application/Static/css/d.css', '[data-ui-part="label"]{gap:2px}' . "\n");
        @mkdir($this->projectRoot . '/var/cache/assets', 0777, true);
        file_put_contents($this->projectRoot . '/var/cache/assets/shadow', 'a file where the directory should be');
        $handler = new StaticAssetHandler(new ModuleRegistry());

        $served = self::spy();
        self::assertTrue($handler->handleShadow(self::request('GET', '/_/' . ShadowAssetPaths::id('site') . '/css/d.css'), $served));

        self::assertSame(200, $served->statusCode);
        self::assertNull($served->sentFile, 'not the original file');
        self::assertSame('[data-' . ShadowMarkup::token() . '-part="label"]{gap:2px}' . "\n", $served->body);
        self::assertSame('"' . hash('sha256', (string) $served->body) . '"', $served->headersSet['ETag'] ?? null);
    }

    #[Test]
    public function a_neutral_path_is_served_and_nothing_else_is(): void
    {
        $handler = new StaticAssetHandler(new ModuleRegistry());
        $id = ShadowAssetPaths::id('site');

        $response = self::spy();
        self::assertTrue($handler->handleShadow(self::request('GET', '/_/' . $id . '/css/a.css'), $response));
        self::assertSame(200, $response->statusCode);
        self::assertSame('text/css', $response->headersSet['Content-Type'] ?? null);
        self::assertSame(
            realpath($this->projectRoot . '/src/modules/site/Application/Static/css/a.css'),
            $response->sentFile,
        );

        $head = self::spy();
        self::assertTrue($handler->handleShadow(self::request('HEAD', '/_/' . $id . '/css/a.css'), $head));
        self::assertNull($head->sentFile, 'HEAD sends no body');

        // Left to the caller, whose answer on a shadow host is the neutral 404.
        foreach ([
            ['GET', '/_/0123456789/css/a.css'],
            ['GET', '/_/' . $id . '/css/missing.css'],
            ['GET', '/_/' . $id . '/../site/css/a.css'],
            ['GET', '/_/' . $id . '/'],
            ['GET', '/assets/site/css/a.css'],
            ['POST', '/_/' . $id . '/css/a.css'],
        ] as [$method, $uri]) {
            $untouched = self::spy();
            self::assertFalse($handler->handleShadow(self::request($method, $uri), $untouched), "$method $uri");
            self::assertNull($untouched->statusCode, "$method $uri wrote nothing");
        }
    }

    #[Test]
    public function a_published_template_is_not_served_on_a_shadow_host(): void
    {
        file_put_contents($this->projectRoot . '/src/modules/site/Application/Static/css/slot.twig', '{{ x }}');
        $handler = new StaticAssetHandler(new ModuleRegistry());
        $uri = '/_/' . ShadowAssetPaths::id('site') . '/css/slot.twig';

        $response = self::spy();
        self::assertFalse($handler->handleShadow(self::request('GET', $uri), $response));
        self::assertNull($response->statusCode);
        self::assertNotNull(ModuleAssetRegistry::resolve('site', 'css/slot.twig'), 'another host would serve it: the refusal is the shadow one');
    }

    #[Test]
    public function the_id_is_the_secrets_and_names_its_module_back(): void
    {
        $id = ShadowAssetPaths::id('site');
        self::assertSame('site', ShadowAssetPaths::moduleFor($id));
        self::assertNull(ShadowAssetPaths::moduleFor('zzzzzzzzzz'));

        putenv('APP_SECRET=another-secret-for-the-same-project-000000');
        self::assertNotSame($id, ShadowAssetPaths::id('site'), 'no secret, no guess');
        self::assertNull(ShadowAssetPaths::moduleFor($id));
    }

    #[Test]
    public function a_rooted_module_url_in_a_shadow_bundle_is_neutral_too(): void
    {
        file_put_contents($this->projectRoot . '/src/modules/site/Application/Static/css/b.css', ".b{background:url(/assets/site/fonts/f.woff2?x=1)}\n");
        $entries = [
            new AssetEntry(key: 'site:css:a', module: 'site', type: 'css', path: 'css/a.css'),
            new AssetEntry(key: 'site:css:b', module: 'site', type: 'css', path: 'css/b.css'),
        ];

        ShadowHosts::enter('landing.test');
        $urls = AssetBundler::bundle($entries);
        self::assertIsArray($urls);
        $css = (string) file_get_contents($this->projectRoot . '/public/assets/ssr/bundle/' . basename($urls[0]));

        self::assertStringContainsString('/_/' . ShadowAssetPaths::id('site') . '/fonts/f.woff2?x=1', $css);
        self::assertStringNotContainsString('/assets/', $css);
    }

    #[Test]
    public function a_link_to_a_template_under_another_name_is_not_served(): void
    {
        $static = $this->projectRoot . '/src/modules/site/Application/Static/css';
        file_put_contents($static . '/slot.twig', '{{ x }}');
        symlink($static . '/slot.twig', $static . '/slot.css');
        self::assertStringEndsWith('.twig', (string) ModuleAssetRegistry::resolve('site', 'css/slot.css'), 'the link resolves to the template');

        $response = self::spy();
        $uri = '/_/' . ShadowAssetPaths::id('site') . '/css/slot.css';
        self::assertFalse((new StaticAssetHandler(new ModuleRegistry()))->handleShadow(self::request('GET', $uri), $response));
        self::assertNull($response->sentFile);
    }

    /** @return array<string, \ReflectionProperty> */
    private static function registries(): array
    {
        return [
            'resolver' => new \ReflectionProperty(ModuleAssetRegistry::class, 'resolver'),
            'manifests' => new \ReflectionProperty(AssetCollector::class, 'manifests'),
        ];
    }

    private static function request(string $method, string $uri): SwooleRequest
    {
        $request = new SwooleRequest();
        $request->server = ['request_method' => $method, 'request_uri' => $uri];
        $request->header = [];

        return $request;
    }

    /**
     * @return SwooleResponse&object{headersSet: array<string, mixed>, statusCode: ?int, sentFile: ?string, body: ?string}
     */
    private static function spy(): SwooleResponse
    {
        return new class extends SwooleResponse {
            /** @var array<string, mixed> */
            public array $headersSet = [];
            public ?int $statusCode = null;
            public ?string $sentFile = null;

            public function header($key, $value, $format = true): bool
            {
                $this->headersSet[is_string($key) ? $key : ''] = $value;

                return true;
            }

            public function status($http_code, $reason = ''): bool
            {
                $this->statusCode = is_int($http_code) ? $http_code : null;

                return true;
            }

            public ?string $body = null;

            public function end($content = null): bool
            {
                $this->body = is_string($content) ? $content : null;

                return true;
            }

            public function sendfile($filename, $offset = 0, $length = 0): bool
            {
                $this->sentFile = is_string($filename) ? $filename : null;

                return true;
            }
        };
    }

    private function deleteDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
