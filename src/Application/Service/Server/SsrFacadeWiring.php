<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Server;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Ssr\Application\Service\Asset\AssetCollector;
use Semitexa\Ssr\Application\Service\Asset\AssetManifestRegistry;
use Semitexa\Ssr\Application\Service\Asset\ModuleAssetRegistry;
use Semitexa\Ssr\Application\Service\Asset\ModuleAssetResolver;
use Semitexa\Ssr\Application\Service\Component\ComponentCatalog;
use Semitexa\Ssr\Application\Service\Component\ComponentHtmlRenderer;
use Semitexa\Ssr\Application\Service\Component\ComponentRegistry;
use Semitexa\Ssr\Application\Service\Component\ComponentRenderer;
use Semitexa\Ssr\Application\Service\Extension\TwigExtensionCatalog;
use Semitexa\Ssr\Application\Service\Extension\TwigExtensionRegistry;
use Semitexa\Ssr\Application\Service\Routing\RouteUrlBuilder;
use Semitexa\Ssr\Application\Service\Routing\UrlGenerator;
use Semitexa\Ssr\Application\Service\Template\ModuleTemplateCatalog;
use Semitexa\Ssr\Application\Service\Template\ModuleTemplateRegistry;

/**
 * The single place the SSR static facades that RENDER a template are wired to
 * their container-managed services.
 *
 * Every one of these facades falls back to an UNWIRED instance when nothing
 * wired it, and the unwired module template catalog then throws
 * "ModuleTemplateCatalog requires ModuleRegistry instance". The HTTP worker wires
 * them at start ({@see \Semitexa\Ssr\Application\Service\Server\Lifecycle\WireCoreInstancesListener}).
 * A process that is not that worker (`scheduler:work`, a console command, any job
 * run outside a request) has no such listener, so a templated mail sent from a
 * scheduled job failed on every retry with `render_failed`.
 *
 * So a caller that renders a template outside the HTTP worker calls {@see wire()}
 * first. It is idempotent: in the HTTP worker the listener has already done it and
 * this is a no-op, and a second call never replaces what is wired (the setters
 * replace wholesale, so a repeat would discard state written since). The listener
 * itself passes `force: true`: it is the boot, and it pushes every time it runs, as
 * it did before this service existed (the console commands that build a listener of
 * their own and call handle() rely on a fresh push).
 *
 * What stays in the listener, on purpose: the SSE server slot, the request tracer
 * and the page timeline. They are server concerns a template render does not need,
 * and the SSE facade's call sites are pinned by `semitexa.staticFacadeAccess`.
 */
#[AsService]
final class SsrFacadeWiring
{
    #[InjectAsReadonly]
    protected RouteUrlBuilder $routeUrlBuilder;

    #[InjectAsReadonly]
    protected ComponentHtmlRenderer $componentHtmlRenderer;

    #[InjectAsReadonly]
    protected AssetManifestRegistry $assetManifestRegistry;

    #[InjectAsReadonly]
    protected ModuleAssetResolver $moduleAssetResolver;

    #[InjectAsReadonly]
    protected TwigExtensionCatalog $twigExtensionCatalog;

    #[InjectAsReadonly]
    protected ModuleTemplateCatalog $moduleTemplateCatalog;

    #[InjectAsReadonly]
    protected ComponentCatalog $componentCatalog;

    private bool $wired = false;

    public function wire(bool $force = false): void
    {
        if ($this->wired && !$force) {
            return;
        }
        ComponentRegistry::setCatalog($this->componentCatalog);
        ComponentRenderer::setRenderer($this->componentHtmlRenderer);
        TwigExtensionRegistry::setCatalog($this->twigExtensionCatalog);
        ModuleTemplateRegistry::setCatalog($this->moduleTemplateCatalog);
        ModuleAssetRegistry::setResolver($this->moduleAssetResolver);
        AssetCollector::setManifestRegistry($this->assetManifestRegistry);
        UrlGenerator::setBuilder($this->routeUrlBuilder);
        $this->wired = true;
    }
}
