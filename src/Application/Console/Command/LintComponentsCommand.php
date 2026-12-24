<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\ModuleRegistry;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Ssr\Application\Service\Component\ComponentCatalog;
use Semitexa\Ssr\Application\Service\Component\ComponentReferenceScanner;
use Semitexa\Ssr\Application\Service\Extension\TwigExtensionRegistry;
use Semitexa\Ssr\Application\Service\Template\ModuleTemplateRegistry;
use Semitexa\Ssr\Application\Service\Template\TemplateCheck;
use Semitexa\Ssr\Application\Service\Template\ThemeTemplates;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'lint:components',
    description: 'Check that every template compiles, and that what it extends, includes and calls by component(\'…\') exists.',
)]
final class LintComponentsCommand extends Command
{
    /** Why this check exists, and what taught us; ai:verify prints it when the lint fails. */
    public const RATIONALE = 'Why: a component is declared by name in #[AsComponent(name: …)] and used by that name in component(\'…\'), and the two drift apart on a typo or a one-sided rename. The renderer answered an unknown name with an HTML comment, so the page had a hole only view-source showed; development now throws, but only when that page is opened — this finds it before. Learned 2026-10-07, asking whether a component name repeated in a template is a second source of truth: it is a reference, and references need a check. Compiling joined it on 2026-12-24: Twig compiles a template when its page is first opened, so a typo in one nobody opened waited for a visitor, and a host that checks a site\'s code with no database has no page to open.';

    #[InjectAsReadonly]
    protected ModuleRegistry $moduleRegistry;

    #[InjectAsReadonly]
    protected ComponentCatalog $catalog;

    #[InjectAsReadonly]
    protected ClassDiscovery $classDiscovery;

    protected function configure(): void
    {
        $this->setName('lint:components')
            ->setDescription('Check that every template compiles, and that what it extends, includes and calls by component(\'…\') exists.')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output findings as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = (bool) $input->getOption('json');
        ModuleTemplateRegistry::setModuleRegistry(isset($this->moduleRegistry) ? $this->moduleRegistry : new ModuleRegistry());
        // The template catalog builds Twig to answer, and Twig needs its extensions found.
        TwigExtensionRegistry::setClassDiscovery(isset($this->classDiscovery) ? $this->classDiscovery : new ClassDiscovery());

        $named = array_map(static fn (array $module): string => $module['path'], ModuleTemplateRegistry::getModulePaths());
        $themes = new ThemeTemplates(ProjectRoot::get());
        $roots = [...array_values($named), ...array_keys(array_merge([], ...array_column($themes->themes(), 'own')))];
        $known = array_keys($this->catalog->all());
        $issues = [];
        foreach ((new ComponentReferenceScanner())->unknownReferences($roots, $known) as $issue) {
            $issues[] = $issue + ['message' => $issue['unreadable']
                ? 'could not be read, so its component references were not checked'
                : sprintf('component(\'%s\') — no #[AsComponent] has this name%s', $issue['name'], $issue['suggestion'] === null ? '' : sprintf("; did you mean '%s'?", $issue['suggestion']))];
        }
        $templates = new TemplateCheck(ModuleTemplateRegistry::getTwig());
        $broken = $templates->problems($named, $themes->themes());
        foreach ($themes->unreadable() as $path) {
            $broken[] = ['file' => $path, 'line' => null, 'message' => 'could not be read, so the templates of this theme were not all checked'];
        }
        $errors = [...$issues, ...array_map(static fn (array $problem): array => ['path' => $problem['file'], 'line' => $problem['line'] ?? 0, 'message' => $problem['message']], $broken)];

        if ($json) {
            $output->writeln((string) json_encode(['clean' => $errors === [], 'errors' => $errors], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);

            return $errors === [] ? Command::SUCCESS : Command::FAILURE;
        }

        $io = new SymfonyStyle($input, $output);
        if ($errors === []) {
            $io->success(sprintf('%d templates in %d roots compile, and every component(\'…\') in them names one of %d registered components.', $templates->checked(), count($roots), count($known)));

            return Command::SUCCESS;
        }
        foreach ($errors as $error) {
            $io->writeln(sprintf('  %s%s  %s', $error['path'], $error['line'] > 0 ? ':' . $error['line'] : '', $error['message']), OutputInterface::OUTPUT_RAW);
        }
        $io->error(sprintf('%d problem(s): a template does not compile, or names a template or a component that does not exist.', count($errors)));

        return Command::FAILURE;
    }
}
