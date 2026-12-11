<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Payload\Request;

use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Core\Http\Response\ResourceResponse;

#[AsPublicPayload(
    path: '/sitemap-{part}.xml',
    methods: ['GET'],
    responseWith: ResourceResponse::class,
    produces: ['application/xml'],
)]
final class SitemapPartPayload
{
    public string $part = '';

    /**
     * The hydrator binds `{part}` through this setter only: without it every
     * /sitemap-N.xml reached the handler with an empty part and answered 404.
     */
    public function setPart(string $part): void
    {
        $this->part = $part;
    }

    public function getPart(): string
    {
        return $this->part;
    }
}
