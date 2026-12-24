<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Exception\NotFoundException;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Server\SwooleBootstrap;
use Semitexa\Ssr\Application\Payload\Request\SseKissPayload;
use Semitexa\Ssr\Application\Service\Async\SseServer;
use Semitexa\Ssr\Application\Service\I18n\PageLanguage;

#[AsPayloadHandler(payload: SseKissPayload::class, resource: ResourceResponse::class)]
final class SseKissHandler implements TypedHandlerInterface
{
    #[InjectAsReadonly]
    protected SseServer $sseServer;

    public function handle(SseKissPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $context = SwooleBootstrap::getCurrentSwooleRequestResponse();
        if ($context === null || $context[2] === null) {
            throw new NotFoundException('SSE endpoint', 'not available');
        }

        [$swooleRequest, $swooleResponse, $server] = $context;

        PageLanguage::ofStream($payload->getLocale());
        $this->sseServer->setServer($server);
        $this->sseServer->handle($swooleRequest, $swooleResponse);

        // The injected SseServer owns the raw Swoole Response end-to-end
        // (status, headers, chunked frames, end()). The framework emitter
        // must not touch it again — a second status/header/end pass on the
        // same Swoole Response SIGSEGVs Swoole 6.2.1 workers.
        $resource->setContent('');
        $resource->markAsAlreadySent();
        return $resource;
    }
}
