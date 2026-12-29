<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Integration\Template;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\ModuleRegistry;
use Semitexa\Ssr\Application\Service\Extension\TwigExtensionRegistry;
use Semitexa\Ssr\Application\Service\Template\ModuleTemplateCatalog;
use Semitexa\Ssr\Tests\Support\SetsAsideStatics;

/**
 * The template contract: every Twig function a `.twig` file may call.
 *
 * This list is public API in the most literal sense — every template in every
 * module and every marketing site calls into it, and Twig resolves those names
 * at *render* time. A dropped name is therefore not a test failure or a boot
 * failure; it is a 500 on whichever page happens to use it, discovered by
 * whoever opens that page first. Nothing else in the suite would notice.
 *
 * ep-slay-template-catalog moves these twenty out of the 382-line
 * `ModuleTemplateCatalog::registerFunctions()` and into `#[AsTwigExtension]`
 * classes — the discovery seam that method already drains. This test is
 * deliberately indifferent to *where* a function comes from: it boots the real
 * catalog and asks the real Twig environment, so it holds identically before,
 * during and after that move. That is the whole point of pinning here rather
 * than on the source.
 *
 * A failure means a name vanished. Restore it or, if the removal is intended,
 * delete it from this list in the same commit — and check the templates first.
 */
final class TwigFunctionContractTest extends TestCase
{
    use SetsAsideStatics;

    // verify:accept-test-change ssr#220 scope cut after five review rounds: the cross-node HTML scanner, the value capture (semitexa_safe_url_join) and the compile-time refusals were removed; the narrower contract keeps its own cases.
    /**
     * @return list<array{string}>
     */
    public static function contractFunctions(): array
    {
        return array_map(
            static fn (string $name): array => [$name],
            [
                // layout + components
                'layout_slot',
                'layout_slot_deferred',
                'component',
                'slot',
                // SEO / document head
                'page_title',
                'meta',
                'semantic_head',
                // assets
                'asset',
                'asset_head',
                'asset_body',
                'asset_require',
                // the module prelude alone, for a page that writes its own head
                'asset_import_map',
                // content-security-policy — the nonce a template stamps on the
                // script tag it writes itself, so the page survives a policy
                // with no unsafe-inline
                'csp_nonce_attr',
                'csp_nonce',
                'csrf_field',
                'csrf_token',
                // app shell — the one mark a layout makes to say which of its
                // regions change per page
                'shell_region',
                'is_shell_request',
                // urls
                'url',
                'current_url',
                'current_absolute_url',
                'locale_url',
                'locale_switch_url',
                // i18n
                'trans',
                'trans_choice',
                'locale',
                // contributed by existing #[AsTwigExtension] classes — listed so
                // this stays the single written-down template surface, and so a
                // package silently losing its extension shows up here
                'enum',
                'enum_cases',
                'primitive',
                'icon',
                'ui_href',
                'ui_field_props',
                'ui_form_fields',
                'ui_chart',
                'ui_dashboard', 'ui_dashboard_entries', 'ui_dashboard_widget',
                // feature flags (FeatureFlagTwigExtension): is a flag on for this visitor
                'feature',
                // platform-ui: the visitor's permissions, as the Authorizer answers them
                'can',
                'signed_in',
                'inject_scripts',
                // the release the application is running, for a footer to
                // print; null on a working tree, where core resolves to a dev
                // version rather than a tag
                'semitexa_version',
                'ui_part',
                'ui_part_props',
                'ui_component_instance',
                'ui_component_instance_for',
                'ui_event_manifest',
                'ui_collab_manifest',
                'ui_field_rules',
                'ui_form_submit_fields',
                'ui_form_field_submit_marker',
                'ui_form_resolve_submit_fields',
                'ui_form_resolve_submit_action',
                'ui_form_strip_submit_markers',
                'ui_component_events',
                'ui_upload_context',
                'ui_upload_ceiling',
                'ui_form_issue_submit_csrf',
                'ui_page_sse_session',
                'ui_page_sse_session_meta',
                'ui_page_live_channel',
                'theme_asset',
                'theme_info',
                'theme_layout',
                'theme_skin_css',
                'theme_template',
            ],
        );
    }

    /**
     * Names contributed by packages an app may or may not install.
     *
     * The always-on list above can demand every name unconditionally because the
     * packages behind it are part of every app. These are not: `semitexa/demo`
     * and `semitexa/showcase-kit` are optional, and the surface they add appears
     * only where they are required. Declaring them in the list above would fail
     * the per-name check in every app without them — declaring them nowhere let
     * six functions register unwritten-down, which is what the release clone
     * (which does install the demo) caught.
     *
     * Keyed by the extension that owns each name, so the per-name check can ask
     * whether the owner is installed before demanding its functions, and so a
     * name that outlives its extension is visible here rather than mysterious.
     *
     * @return array<string, list<string>>
     */
    public static function optionalContractFunctions(): array
    {
        return [
            // Written as strings, not ::class — these classes are absent from the
            // apps where the packages are not installed, and a ::class constant
            // would make static analysis of this package chase a class it cannot
            // see.
            // semitexa/crud is optional (semitexa/dev only suggests it): the
            // app shell's navigation plus every #[AsCrud] screen the visitor
            // may read.
            'Semitexa\\Crud\\Application\\Service\\Twig\\CrudTwigExtension' => [
                'crud_nav',
            ],
            // semitexa/os: the site's product name in the shell's title and on the
            // sign-in pages (tk-osbase-product-branding, os#64).
            'Semitexa\\Os\\Application\\Service\\OsProductNameTwigExtension' => [
                'os_product_name',
            ],
            // semitexa/os: the typefaces and the app's theme in the head of the shell and of
            // the sign-in pages (tk-os-app-theme).
            'Semitexa\\Os\\Application\\Service\\OsThemeTwigExtension' => [
                'os_theme_head',
            ],
            // semitexa/os: how the window a page stands in behaves, for layouts/window.html.twig
            // (tk-os-window-holds-a-data-grid).
            'Semitexa\\Os\\Application\\Service\\OsWindowTwigExtension' => [
                'os_window',
            ],
            'Semitexa\\Demo\\Application\\Service\\Twig\\CodeHighlightTwigExtension' => [
                'highlight_php',
                'highlight_php_lines',
                'highlight_snippet',
            ],
            'Semitexa\\Demo\\Application\\Service\\Twig\\DemoTitleIconTwigExtension' => [
                'demo_title_icon',
            ],
            'App\\Modules\\ShowcaseKit\\Application\\Service\\ShowcaseKitAssetsTwigExtension' => [
                'require_module',
            ],
            'App\\Modules\\ShowcaseKit\\Application\\Service\\ShowcaseKitCodeTwigExtension' => [
                'sk_code_block',
                'sk_code_tabs',
            ],
            // The statement/printer pair a CMS-backed page uses to show what the
            // CMS knows about it: cms_seo(ref) fills the request's metadata,
            // cms_seo_head() prints the canonical link and the JSON-LD block that
            // the meta store cannot carry. Same shape as asset_require/asset_head.
            'Semitexa\\Cms\\Application\\Service\\Twig\\ContentSeoTwigExtension' => [
                'cms_seo',
                'cms_seo_head',
            ],
            // A page written as blocks, printed: decodes the stored field and
            // requires the default block stylesheet when a block has a layout.
            'Semitexa\\Cms\\Application\\Service\\Twig\\ContentBlocksTwigExtension' => [
                'cms_blocks',
            ],
        ];
    }

    /**
     * @return list<array{string, string}>
     */
    public static function optionalContractRows(): array
    {
        $rows = [];
        foreach (self::optionalContractFunctions() as $owner => $names) {
            foreach ($names as $name) {
                $rows[] = [$name, $owner];
            }
        }

        return $rows;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('contractFunctions')]
    #[Test]
    public function the_template_contract_still_offers(string $function): void
    {
        // assertInstanceOf, NOT assertNotFalse: Twig answers an unknown name
        // with null, and assertNotFalse(null) passes — which made an earlier
        // version of this test assert nothing at all for all 46 names. Caught
        // only by deliberately renaming a function and seeing the suite stay
        // green. Demand the real object.
        self::assertInstanceOf(
            \Twig\TwigFunction::class,
            self::bootedTwig()->getFunction($function),
            "Twig function '{$function}' is no longer registered. Every .twig calling it now fails at "
            . 'render time, not at boot — restore it, or remove it from this contract in the same commit.',
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('optionalContractRows')]
    #[Test]
    public function the_optional_contract_still_offers(string $function, string $owner): void
    {
        // Same demand as the check above, conditioned on the owner being here.
        // Skipping when it is not keeps this honest in both directions: the app
        // that installs the package still has its functions pinned, and the app
        // that does not is not asked for a surface it never claimed.
        if (!class_exists($owner)) {
            self::markTestSkipped("{$owner} is not installed in this app; '{$function}' is not expected.");
        }

        self::assertInstanceOf(
            \Twig\TwigFunction::class,
            self::bootedTwig()->getFunction($function),
            "Twig function '{$function}' is no longer registered, but {$owner} is installed. Every .twig "
            . 'calling it now fails at render time — restore it, or drop it from this contract in the same commit.',
        );
    }

    #[Test]
    public function the_contract_list_matches_what_is_actually_registered(): void
    {
        // The counterpart to the per-name checks: those catch a *removal*, this
        // catches an *addition* nobody wrote down. A new template function is
        // fine — it just has to be declared here so the contract stays the one
        // place that says what templates may call.
        $declared = array_map(static fn (array $row): string => $row[0], self::contractFunctions());
        foreach (self::optionalContractFunctions() as $names) {
            foreach ($names as $name) {
                $declared[] = $name;
            }
        }

        $undeclared = [];
        foreach (self::frameworkFunctionNames() as $name) {
            if (!in_array($name, $declared, true)) {
                $undeclared[] = $name;
            }
        }
        sort($undeclared);

        self::assertSame(
            [],
            $undeclared,
            'Twig functions are registered that this contract does not list. Add them here (or to the '
            . 'extension that owns them) so the template surface stays written down.',
        );
    }

    /**
     * Function names this framework adds, with stock Twig subtracted.
     *
     * Twig ships its own (`parent`, `block`, `date`, `include`, …) and those are
     * not ours to declare; diffing against a bare environment keeps the contract
     * about the framework's surface rather than Twig's release notes.
     *
     * The application's own extensions are subtracted too. The booted Twig is
     * the PROJECT's, so it carries whatever #[AsTwigExtension] a project module
     * declares — and a framework test that went red because an application
     * added a template function (as the UI Playground's wallet demo did,
     * 2026-10-07) is asking every consumer to edit a vendor file. A function
     * belongs to the extension class its callable was written in.
     *
     * @return list<string>
     */
    private static function frameworkFunctionNames(): array
    {
        $stock = array_keys(
            (new \Twig\Environment(new \Twig\Loader\ArrayLoader()))->getFunctions(),
        );

        $names = [];
        foreach (self::bootedTwig()->getFunctions() as $name => $function) {
            if (in_array($name, $stock, true) || self::isApplicationFunction($function->getCallable())) {
                continue;
            }
            $names[] = $name;
        }

        return $names;
    }

    protected function setUp(): void
    {
        $this->setAsideStatics([[TwigExtensionRegistry::class, 'catalog']]);
    }

    protected function tearDown(): void
    {
        $this->putBackStatics();
    }

    /** A callable written in a project module (Semitexa\Modules\…) rather than a framework package. */
    private static function isApplicationFunction(mixed $callable): bool
    {
        $class = match (true) {
            $callable instanceof \Closure => (new \ReflectionFunction($callable))->getClosureScopeClass()?->getName(),
            is_array($callable) && is_object($callable[0] ?? null) => $callable[0]::class,
            is_array($callable) && is_string($callable[0] ?? null) => $callable[0],
            default => null,
        };

        return is_string($class) && str_starts_with($class, 'Semitexa\\Modules\\');
    }

    #[Test]
    public function a_text_template_is_not_html_escaped_and_every_other_one_is(): void
    {
        // Mail subjects and text bodies (.txt.twig) were HTML-escaped:
        // "O'Brien" arrived as "O&#039;Brien".
        $escaper = self::bootedTwig()->getExtension(\Twig\Extension\EscaperExtension::class);

        self::assertFalse($escaper->getDefaultStrategy('@project-layouts-Shop/mail/welcome.subject.txt.twig'));
        self::assertSame('html', $escaper->getDefaultStrategy('@project-layouts-Shop/pages/home.html.twig'));
        self::assertSame('html', $escaper->getDefaultStrategy('@project-layouts-Shop/layouts/base.skeleton.html.twig'));
        self::assertSame('html', $escaper->getDefaultStrategy('__string_template__0f3a'));
    }

    private static function bootedTwig(): \Twig\Environment
    {
        static $twig = null;
        if ($twig !== null) {
            return $twig;
        }

        $classDiscovery = new ClassDiscovery();
        $classDiscovery->initialize();
        // The catalog drains TwigExtensionRegistry as part of building its
        // environment, and the registry discovers #[AsTwigExtension] classes —
        // so this wiring is what makes extension-provided functions visible here.
        TwigExtensionRegistry::setClassDiscovery($classDiscovery);

        $moduleRegistry = new ModuleRegistry();
        $moduleRegistry->initialize();

        $catalog = new ModuleTemplateCatalog();
        $catalog->setModuleRegistry($moduleRegistry);

        return $twig = $catalog->getTwig();
    }
}
