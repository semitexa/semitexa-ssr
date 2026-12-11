<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Seo;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\PayloadHydrator;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Request;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Ssr\Application\Handler\PayloadHandler\SitemapPartHandler;
use Semitexa\Ssr\Application\Payload\Request\SitemapPartPayload;
use Semitexa\Ssr\Application\Service\Seo\Sitemap\SitemapGenerator;
use Semitexa\Ssr\Application\Service\Seo\Sitemap\SitemapStoragePath;
use Semitexa\Ssr\Tests\Unit\Seo\Fixture\OversizedSitemapProvider;
use Semitexa\Ssr\Tests\Unit\Seo\Fixture\SitemapTestKit;
use Semitexa\Tenancy\Context\TenantContext;

/**
 * /sitemap-{part}.xml with the payload hydrated the way a request hydrates it.
 *
 * The handler tests set `$payload->part` by hand. The hydrator binds a path
 * parameter only through a setter, and the payload had none, so on a real
 * request every part, generated or a project's own file, answered 404.
 */
final class SitemapPartRouteTest extends TestCase
{
    private string $originalCwd;
    private string $root;

    protected function setUp(): void
    {
        $this->originalCwd = getcwd() ?: sys_get_temp_dir();
        $this->root = sys_get_temp_dir() . '/semitexa-sitemap-route-' . uniqid('', true);
        mkdir($this->root . '/src/modules', 0777, true);
        mkdir($this->root . '/public', 0777, true);
        file_put_contents($this->root . '/composer.json', '{}');
        chdir($this->root);
        ProjectRoot::reset();
    }

    protected function tearDown(): void
    {
        chdir($this->originalCwd);
        ProjectRoot::reset();
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function the_path_parameter_reaches_the_payload(): void
    {
        $payload = PayloadHydrator::hydrate(new SitemapPartPayload(), $this->request('/sitemap-2.xml'));

        self::assertSame('2', $payload->getPart());
    }

    #[Test]
    public function a_generated_part_is_served_as_xml(): void
    {
        $dir = SitemapStoragePath::generatedDirectory($this->tenant());
        mkdir(dirname($dir), 0777, true);
        file_put_contents($dir, 'not a directory'); // served from memory, as in production with a read-only var/

        $response = $this->get('/sitemap-2.xml', SitemapTestKit::generator([OversizedSitemapProvider::class]));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('application/xml', (string) ($response->getHeaders()['Content-Type'] ?? ''));
        self::assertStringContainsString('/item/' . OversizedSitemapProvider::COUNT . '</loc>', (string) $response->getContent());
    }

    #[Test]
    public function a_projects_own_part_file_is_served_as_xml(): void
    {
        file_put_contents($this->root . '/public/sitemap-news.xml', '<urlset><!-- news --></urlset>');

        $response = $this->get('/sitemap-news.xml', new SitemapGenerator());

        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('application/xml', (string) ($response->getHeaders()['Content-Type'] ?? ''));
        self::assertSame('<urlset><!-- news --></urlset>', $response->getContent());
    }

    private function get(string $path, SitemapGenerator $generator): ResourceResponse
    {
        $request = $this->request($path);
        $handler = new SitemapPartHandler();
        SitemapTestKit::set($handler, 'request', $request);
        SitemapTestKit::set($handler, 'tenantContext', $this->tenant());
        SitemapTestKit::set($handler, 'generator', $generator);

        return $handler->handle(PayloadHydrator::hydrate(new SitemapPartPayload(), $request), new ResourceResponse());
    }

    private function request(string $path): Request
    {
        return new Request('GET', $path, ['Host' => 'museum.test'], [], [], ['HTTP_HOST' => 'museum.test', 'request_uri' => $path], []);
    }

    private function tenant(): TenantContext
    {
        return TenantContext::fromResolution('museum', 'test');
    }
}
