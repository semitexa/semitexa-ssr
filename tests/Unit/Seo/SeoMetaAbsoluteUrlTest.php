<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Seo;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Support\CoroutineLocal;
use Semitexa\Ssr\Application\Service\Routing\CurrentRequestUrl;
use Semitexa\Ssr\Application\Service\Seo\SeoMeta;

/**
 * A path-only og:image reached the page relative, and crawlers drop it: the
 * CMS editor field and theme partials hand SeoMeta '/media/cover.png'. Tags a
 * crawler fetches are resolved against the site's origin (no request here, so
 * APP_URL); an absolute URL and every other tag are printed as written.
 */
final class SeoMetaAbsoluteUrlTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $saved = [];

    /** The CLI store as other tests left it, put back afterwards. */
    private mixed $previous = null;

    protected function setUp(): void
    {
        foreach (['APP_URL', 'APP_HOST', 'APP_ENV', 'APP_SCHEME'] as $key) {
            $this->saved[$key] = getenv($key);
            putenv($key . '=');
        }
        putenv('APP_URL=https://example.test');
        $this->previous = self::cliStore()->getValue();
        SeoMeta::reset();
    }

    protected function tearDown(): void
    {
        self::cliStore()->setValue(null, $this->previous);
        foreach ($this->saved as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }

    #[Test]
    public function a_path_only_og_image_is_resolved_against_the_origin(): void
    {
        SeoMeta::setDefault('og:image', '/media/cover.png');

        self::assertSame('<meta property="og:image" content="https://example.test/media/cover.png">', SeoMeta::tag('og:image'));
    }

    #[Test]
    public function every_tag_a_crawler_fetches_is_resolved(): void
    {
        self::assertSame('<meta name="twitter:image" content="https://example.test/a.png">', SeoMeta::tag('twitter:image', '/a.png'));
        self::assertSame('<meta property="og:url" content="https://example.test/post/1">', SeoMeta::tag('og:url', '/post/1'));
        self::assertSame('<meta property="og:video" content="https://example.test/v.mp4">', SeoMeta::tag('og:video', '/v.mp4'));
    }

    #[Test]
    public function an_absolute_url_is_printed_as_written(): void
    {
        self::assertSame(
            '<meta property="og:image" content="https://cdn.example.org/c.png">',
            SeoMeta::tag('og:image', 'https://cdn.example.org/c.png'),
        );
        self::assertSame('<meta property="og:image" content="//cdn.example.org/c.png">', SeoMeta::tag('og:image', '//cdn.example.org/c.png'));
    }

    #[Test]
    public function other_tags_and_a_value_without_a_slash_are_printed_as_written(): void
    {
        self::assertSame('<meta name="description" content="/not-a-url">', SeoMeta::tag('description', '/not-a-url'));
        self::assertSame('<meta property="og:image" content="media/cover.png">', SeoMeta::tag('og:image', 'media/cover.png'));
    }

    #[Test]
    public function a_forwarded_scheme_other_than_http_or_https_is_not_used(): void
    {
        self::assertSame('http://example.test', CurrentRequestUrl::originFrom(['host' => 'example.test', 'x-forwarded-proto' => 'javascript'], []));
        self::assertSame('https://example.test', CurrentRequestUrl::originFrom(['host' => 'example.test', 'x-forwarded-proto' => 'HTTPS'], []));
        self::assertSame('https://example.test', CurrentRequestUrl::originFrom(['host' => 'example.test', 'x-forwarded-proto' => 'javascript'], ['https' => 'on']));
    }

    #[Test]
    public function with_no_origin_known_the_path_is_printed_as_written(): void
    {
        putenv('APP_URL=');

        self::assertSame('<meta property="og:image" content="/media/cover.png">', SeoMeta::tag('og:image', '/media/cover.png'));
    }

    /** CoroutineLocal has no snapshot API; SeoMeta::reset() alone would wipe keys other tests had set. */
    private static function cliStore(): \ReflectionProperty
    {
        return new \ReflectionProperty(CoroutineLocal::class, 'cliStore');
    }
}
