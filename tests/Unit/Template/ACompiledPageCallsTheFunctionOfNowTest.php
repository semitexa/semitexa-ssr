<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Template;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\ModuleRegistry;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Ssr\Application\Service\Extension\TwigExtensionCatalog;
use Semitexa\Ssr\Application\Service\Extension\TwigExtensionRegistry;
use Semitexa\Ssr\Application\Service\Template\ModuleTemplateCatalog;
use Semitexa\Ssr\Application\Service\Template\TwigCallablesKey;

/**
 * tk-compiled-template-outlives-its-function: Twig compiles `{{ shop_nav() }}` into a call of the method registered for
 * it, by name. After an upgrade that registered another one, a page compiled before went on calling the old method: a
 * rule put into a wrapper around it was passed by, and a method that was gone was a 500, until cache:clear.
 */
final class ACompiledPageCallsTheFunctionOfNowTest extends TestCase
{
    private string $root = '';
    private string|false $cwd = false;
    private ?TwigExtensionCatalog $extensionsBefore = null;
    private ?\ReflectionProperty $projectRootRoot = null;
    private mixed $projectRootBefore = null;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/twig-callables-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src/modules/Shop/Application/View/templates', 0o777, true);
        mkdir($this->root . '/src/theme/dark/Shop/templates', 0o777, true);
        file_put_contents($this->root . '/composer.json', '{}');
        file_put_contents($this->root . '/src/modules/Shop/Application/View/templates/page.html.twig', '{{ shop_nav() }}, {{ "tea"|shop_price }}');
        file_put_contents($this->root . '/src/modules/Shop/Application/View/templates/themed.html.twig', 'not this one');
        file_put_contents($this->root . '/src/theme/dark/Shop/templates/themed.html.twig', 'dark: {{ shop_nav() }}');

        $this->extensionsBefore = TwigExtensionRegistry::getCatalog();
        $this->projectRootRoot = new \ReflectionProperty(ProjectRoot::class, 'root');
        $this->projectRootBefore = $this->projectRootRoot->getValue();
        $this->cwd = getcwd();
        chdir($this->root);
        ProjectRoot::reset();
    }

    protected function tearDown(): void
    {
        if ($this->cwd !== false) {
            chdir($this->cwd);
        }
        $this->projectRootRoot?->setValue(null, $this->projectRootBefore);
        TwigExtensionRegistry::setCatalog($this->extensionsBefore);
        shell_exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function a_page_compiled_before_an_upgrade_calls_what_is_registered_after_it(): void
    {
        $before = $this->worker(ShopNav::everyScreen(...), ShopNav::price(...));
        self::assertSame(['every screen, tea: 3', 'dark: every screen'], $before);
        // The premise: both pages were compiled, and into a call of the method by its name.
        $compiled = $this->compiled();
        self::assertCount(2, $compiled);
        self::assertStringContainsString('ShopNav::everyScreen()', implode('', $compiled));

        // Another function, then another filter.
        $openScreens = static fn (): string => 'open screens';
        self::assertSame(['open screens, tea: 3', 'dark: open screens'], $this->worker($openScreens, ShopNav::price(...)));
        self::assertSame(['open screens, tea: 4', 'dark: open screens'], $this->worker($openScreens, ShopNav::newPrice(...)));
        self::assertCount(6, $this->compiled());

        // Those registered before, again: nothing is compiled anew.
        self::assertSame($before, $this->worker(ShopNav::everyScreen(...), ShopNav::price(...)));
        self::assertCount(6, $this->compiled());
    }

    /** @return iterable<string, array{callable, array<string, mixed>}> */
    public static function changes(): iterable
    {
        yield 'another method' => [ShopNav::newPrice(...), []];
        yield 'a method of that name of another class' => [ShopNavOfAnotherModule::price(...), []];
        yield 'one written in place' => [static fn (string $of): string => $of, []];
        yield 'an object to call it on' => [(new ShopNav())->ownPrice(...), []];
        yield 'an option' => [ShopNav::price(...), ['is_safe' => ['html']]];
        yield 'an option that is a method' => [ShopNav::price(...), ['is_safe_callback' => ShopNav::everyScreen(...)]];
    }

    /** @param array<string, mixed> $options */
    #[Test]
    #[DataProvider('changes')]
    public function whatever_twig_writes_into_a_call_changes_the_key(callable $callable, array $options): void
    {
        $before = TwigCallablesKey::of(['shop_price' => ['callback' => ShopNav::price(...), 'options' => []]], []);

        self::assertNotSame($before, TwigCallablesKey::of(['shop_price' => ['callback' => $callable, 'options' => $options]], []));
    }

    /** One method of one name in two releases, each in a process of its own: a body may change, how it is called may not. */
    #[Test]
    public function a_method_a_release_calls_another_way_changes_the_key(): void
    {
        $key = static function (string $method, string $on = 'ShopPrices::class'): string {
            $code = 'require ' . var_export((string) (new \ReflectionClass(TwigCallablesKey::class))->getFileName(), true) . ';'
                . 'final class ShopPrices { ' . $method . ' { return ""; } }'
                . 'echo ' . TwigCallablesKey::class . '::of([], ["shop_price" => [' . $on . ', "price"]]);';

            return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1');
        };
        $before = $key('public static function price(string $of): string');

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $before);
        self::assertSame($before, $key('/** Said better. */ public static function price(string $of): string'));
        self::assertNotSame($before, $key('public function price(string $of): string', 'new ShopPrices()'));
        self::assertNotSame($before, $key('public static function price(string $of, string $currency = "EUR"): string'));
    }

    #[Test]
    public function the_same_functions_give_the_same_key_however_they_are_written(): void
    {
        $nav = ['callback' => ShopNav::everyScreen(...), 'options' => ['is_safe' => ['html']]];
        $price = ['callback' => ShopNav::price(...), 'options' => []];
        $key = TwigCallablesKey::of(['nav' => $nav, 'price' => $price], ['a' => 'strtoupper', 'b' => 'strtolower']);

        self::assertSame($key, TwigCallablesKey::of(['price' => $price, 'nav' => $nav], ['b' => 'strtolower', 'a' => 'strtoupper']));
        self::assertSame($key, TwigCallablesKey::of(
            ['nav' => $nav, 'price' => ['callback' => [ShopNav::class, 'price'], 'options' => []]],
            ['a' => strtoupper(...), 'b' => strtolower(...)],
        ));
        self::assertNotSame($key, TwigCallablesKey::of(['nav' => $nav, 'price' => $price], ['a' => 'strtolower', 'b' => 'strtoupper']));
        self::assertNotSame($key, TwigCallablesKey::of(['nav' => $nav, 'prize' => $price], ['a' => 'strtoupper', 'b' => 'strtolower']));
        self::assertNotSame($key, TwigCallablesKey::of(['nav' => ['options' => ['is_safe' => ['js']]] + $nav, 'price' => $price], ['a' => 'strtoupper', 'b' => 'strtolower']));
        // One written in place is asked for at each call: where it stands in its file says nothing.
        self::assertSame(
            TwigCallablesKey::of([], ['a' => static fn (string $of): string => $of]),
            TwigCallablesKey::of([], ['a' => static fn (string $of): string => $of . '!']),
        );
    }

    /**
     * A worker started on what is registered now, over the compiled pages of those before it.
     *
     * @return list<string> what the module's page says, and the one the theme overrides
     */
    private function worker(callable $nav, callable $price): array
    {
        $extensions = new TwigExtensionCatalog();
        $extensions->setClassDiscovery(new class extends ClassDiscovery {
            public function __construct() {}

            public function initialize(): void {}

            public function findClassesWithAttribute(string $attributeClass): array
            {
                return [];
            }
        });
        $extensions->registerFunction('shop_nav', $nav);
        $extensions->registerFilter('shop_price', $price);
        TwigExtensionRegistry::setCatalog($extensions);

        $catalog = new ModuleTemplateCatalog();
        $catalog->setModuleRegistry(new ModuleRegistry());
        $catalog->setChainResolver(static fn (): array => ['dark']);
        $twig = $catalog->getTwig();

        return [$twig->render('@Shop/page.html.twig'), $twig->render('@Shop/themed.html.twig')];
    }

    /** @return list<string> the compiled pages */
    private function compiled(): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root . '/var/cache/twig', \FilesystemIterator::SKIP_DOTS)) as $file) {
            \assert($file instanceof \SplFileInfo);
            $files[] = (string) file_get_contents($file->getPathname());
        }

        return $files;
    }
}

final class ShopNav
{
    public static function everyScreen(): string
    {
        return 'every screen';
    }

    public static function price(string $of): string
    {
        return $of . ': 3';
    }

    public static function newPrice(string $of): string
    {
        return $of . ': 4';
    }

    public function ownPrice(string $of): string
    {
        return $of . ': 5';
    }
}

final class ShopNavOfAnotherModule
{
    public static function price(string $of): string
    {
        return $of . ': 6';
    }
}
