<?php

declare(strict_types=1);

namespace Semitexa\SkinsBase\Console;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Llm\Contract\LlmProviderInterface;
use Semitexa\PlatformUi\Llm\RefinementResolver;
use Semitexa\PlatformUi\Skin\KnobResolver;
use Semitexa\PlatformUi\Skin\SkinAlgorithmRegistry;
use Semitexa\PlatformUi\Skin\SkinManifest;
use Semitexa\PlatformUi\Skin\SkinMode;
use Semitexa\PlatformUi\Skin\SkinParams;
use Semitexa\PlatformUi\Skin\TokenEmitter;
use Semitexa\Theme\Discovery\SkinDiscovery;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Refine an existing skin by adjusting its algorithm knobs.
 *
 * Two modes:
 *   - `--prompt="more impression"`  → LLM picks which knobs to move
 *   - `--set=shadow_intensity:pronounced` → explicit structured edit (repeatable)
 *
 * By default writes the same slug in place; `--as=<new-slug>` forks.
 * Default is dry-run preview; `--write` persists.
 *
 * Algorithm stays fixed; seed stays fixed; mode stays fixed. Only knobs change.
 * skin.json history[] grows by one entry per refinement so the iteration chain
 * is auditable.
 *
 * Skin lookup walks SkinDiscovery (project src/skins/ → framework default).
 * A refine on a framework-shipped skin writes the refined copy to src/skins/
 * automatically, so the framework default stays pristine.
 *
 * v1→v2 migration: if the target skin's skin.json lacks `knobs`/`history`/`mode`
 * fields (schema v1 or early v2), we fill in defaults and stamp a synthetic
 * `migrated` history entry before applying the refinement.
 */
#[AsCommand(
    name: 'skins:refine',
    description: 'Refine an existing skin by adjusting its knobs (LLM or structured).',
)]
final class RefineSkinCommand extends Command
{
    public function __construct(
        private readonly LlmProviderInterface $llmProvider,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('slug', InputArgument::REQUIRED, 'Skin slug to refine (as discovered by SkinDiscovery)')
            ->addOption('prompt', null, InputOption::VALUE_REQUIRED, 'Natural-language delta (e.g. "more impression, less transparency"). Activates LLM mode.')
            ->addOption('set', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Structured delta as name:value. Repeatable. Mutually exclusive with --prompt.')
            ->addOption('as', null, InputOption::VALUE_REQUIRED, 'Fork target slug — write to a NEW skin instead of overwriting')
            ->addOption('write', null, InputOption::VALUE_NONE, 'Persist. Default: dry-run preview.')
            ->addOption('json', null, InputOption::VALUE_NONE, 'JSON envelope output');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $slug = (string) $input->getArgument('slug');
        $prompt = $input->getOption('prompt');
        $sets = (array) $input->getOption('set');
        $forkTo = $input->getOption('as');
        $write = (bool) $input->getOption('write');
        $asJson = (bool) $input->getOption('json');

        if (is_string($prompt) && $prompt !== '' && $sets !== []) {
            return $this->fail($output, $asJson, 'Cannot combine --prompt with --set. Choose one.');
        }
        if ((!is_string($prompt) || $prompt === '') && $sets === []) {
            return $this->fail($output, $asJson, 'Either --prompt="..." or --set=name:value is required.');
        }

        // 1. Locate current skin via SkinDiscovery (project wins over framework).
        $discovery = new SkinDiscovery(ProjectRoot::get());
        $entry = $discovery->find($slug);
        if ($entry === null) {
            return $this->fail($output, $asJson, "Skin '{$slug}' not found. Available: " . implode(', ', $discovery->availableSlugs()));
        }
        $skinDir = dirname($entry->tokensFilePath);
        $manifestPath = $skinDir . '/skin.json';
        if (!is_file($manifestPath)) {
            return $this->fail($output, $asJson, "Skin '{$slug}' has no skin.json at {$manifestPath}");
        }
        $state = $this->loadAndMigrate($manifestPath);

        // 2. Resolve algorithm from registry
        $registry = new SkinAlgorithmRegistry();
        if (!$registry->has($state['algorithm'])) {
            return $this->fail($output, $asJson, "Skin references unknown algorithm '{$state['algorithm']}'");
        }
        $algorithm = $registry->get($state['algorithm']);

        // 3. Build knob deltas (LLM or structured)
        try {
            if (is_string($prompt) && $prompt !== '') {
                if (!$this->llmProvider->healthCheck()) {
                    return $this->fail($output, $asJson, "LLM provider '{$this->llmProvider->name()}' at {$this->llmProvider->baseUrl()} is unreachable.");
                }
                $resolver = new RefinementResolver($this->llmProvider);
                $llmOutcome = $resolver->resolve($algorithm, $state['knobs'], $prompt);
                $deltas = $llmOutcome['deltas'];
                $rationale = $llmOutcome['rationale'];
                $source = 'prompt';
            } else {
                $deltas = $this->parseSets($sets);
                $rationale = '(structured --set edit)';
                $source = 'set';
            }
        } catch (\Throwable $e) {
            return $this->fail($output, $asJson, $e->getMessage());
        }

        if ($deltas === []) {
            $output->writeln("<comment>No knob changes proposed.</comment>");
            if (isset($rationale)) {
                $output->writeln("  Rationale: {$rationale}");
            }
            return Command::SUCCESS;
        }

        // 4. Merge + validate full knob set
        try {
            $newKnobs = KnobResolver::resolve(
                array_merge($state['knobs'], $deltas),
                $algorithm->knobSchema(),
            );
        } catch (\InvalidArgumentException $e) {
            return $this->fail($output, $asJson, $e->getMessage());
        }

        // 5. Regenerate palette with same algorithm + new knobs + same seed + same mode
        try {
            $palette = $algorithm->generate(new SkinParams(
                seedHex: $state['seed'],
                mode: $state['mode'],
                knobs: $newKnobs,
            ));
        } catch (\Throwable $e) {
            return $this->fail($output, $asJson, 'Regeneration failed: ' . $e->getMessage());
        }

        $now = gmdate('c');
        $historyEntry = [
            'at' => $now,
            'kind' => 'refine',
            'source' => $source,
            'deltas' => $deltas,
            'rationale' => $rationale,
        ];
        if ($source === 'prompt') {
            $historyEntry['prompt'] = $prompt;
            $historyEntry['llm'] = [
                'model' => $this->llmProvider->model(),
                'attempts' => $llmOutcome['attempts'] ?? null,
                'latency_ms' => $llmOutcome['latency_ms'] ?? null,
            ];
        }

        $targetSlug = is_string($forkTo) && $forkTo !== '' ? $forkTo : $slug;
        $history = array_merge($state['history'], [$historyEntry]);

        $manifest = new SkinManifest(
            name: $targetSlug,
            source: $state['source'],
            algorithm: $algorithm->id(),
            seedHex: $state['seed'],
            tokens: $palette->tokens,
            knobs: $newKnobs,
            history: $history,
            prompt: $state['prompt'],
            llm: $state['llm'],
            generatedAt: $state['generated_at'],
            updatedAt: $now,
            mode: $state['mode'],
        );

        $css = (new TokenEmitter())->emit($palette);

        // Refined skins always land in the project src/skins/ dir — never back
        // into the framework default (which stays pristine across refines).
        $targetDir = ProjectRoot::get() . SkinDiscovery::PROJECT_SKINS_DIR . '/' . $targetSlug;

        if ($asJson) {
            $output->writeln((string) json_encode([
                'artifact' => 'semitexa.skins-base.skin-refine/v1',
                'status' => $write ? 'written' : 'dry-run',
                'slug' => $targetSlug,
                'fork' => $targetSlug !== $slug,
                'source_was_framework' => $entry->source === 'framework',
                'deltas' => $deltas,
                'rationale' => $rationale,
                'knobs_after' => $newKnobs,
                'target' => $targetDir,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $verb = $write ? '<info>Refined</info>' : '<comment>Dry-run</comment>';
            $output->writeln("{$verb} '{$slug}'" . ($targetSlug !== $slug ? " → <info>{$targetSlug}</info>" : ''));
            if ($entry->source === 'framework' && $targetSlug === $slug) {
                $output->writeln("  <comment>Source is framework default — writing project-local override to src/skins/{$slug}/.</comment>");
            }
            $output->writeln("  algorithm: {$algorithm->id()}  seed: {$state['seed']}  mode: {$state['mode']->value}");
            $output->writeln('  deltas:    ' . json_encode($deltas, JSON_UNESCAPED_SLASHES));
            $output->writeln("  rationale: {$rationale}");
            $output->writeln('  knobs after: ' . json_encode($newKnobs, JSON_UNESCAPED_SLASHES));
            if (!$write) {
                $output->writeln('');
                $output->writeln("  <comment>Pass --write to persist to {$targetDir}/.</comment>");
                $output->writeln("  <comment>Note: browser caches /assets/skins/{$targetSlug}/tokens.css. Hard-refresh (Ctrl+Shift+R) after --write to see visual changes.</comment>");
            }
        }

        if (!$write) {
            return Command::SUCCESS;
        }

        if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            return $this->fail($output, $asJson, "Failed to create target directory: {$targetDir}");
        }
        file_put_contents($targetDir . '/tokens.css', $css);
        file_put_contents($targetDir . '/skin.json', $manifest->toJson());

        return Command::SUCCESS;
    }

    /**
     * Read skin.json, migrate v1 shape to v2 in-memory if needed.
     *
     * @return array{algorithm: string, seed: string, mode: SkinMode, knobs: array<string,string>, history: list<array<string,mixed>>, source: string, prompt: ?string, llm: ?array<string,mixed>, generated_at: string}
     */
    private function loadAndMigrate(string $manifestPath): array
    {
        $raw = (string) @file_get_contents($manifestPath);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \RuntimeException("Malformed skin.json: {$manifestPath}");
        }

        $algorithm = (string) ($data['algorithm'] ?? 'balanced');
        $seed = (string) ($data['seed'] ?? '#000000');
        $source = (string) ($data['source'] ?? 'seed');
        $prompt = isset($data['prompt']) && is_string($data['prompt']) ? $data['prompt'] : null;
        $llm = isset($data['llm']) && is_array($data['llm']) ? $data['llm'] : null;
        $generatedAt = (string) ($data['generated_at'] ?? gmdate('c'));

        // Missing mode → Light (covers v1 and early-v2 manifests written before
        // dark-mode support landed). Unknown mode values also fall back.
        $mode = SkinMode::tryFrom((string) ($data['mode'] ?? 'light')) ?? SkinMode::Light;

        $knobs = [];
        if (isset($data['knobs']) && is_array($data['knobs'])) {
            /** @var array<string, string> $knobs */
            $knobs = array_filter($data['knobs'], 'is_string');
        }

        $history = [];
        if (isset($data['history']) && is_array($data['history'])) {
            /** @var list<array<string,mixed>> $history */
            $history = array_values(array_filter($data['history'], 'is_array'));
        }

        // v1 detection — no knobs AND no history suggests pre-v2 shape.
        // Inject synthetic migration entry so the audit trail doesn't claim
        // the pre-migration state was "always v2".
        $schemaVersion = (string) ($data['schema_version'] ?? '1.0');
        if ($schemaVersion !== '2.0' && $knobs === [] && $history === []) {
            $history[] = [
                'at' => gmdate('c'),
                'kind' => 'migrated',
                'from_schema' => $schemaVersion,
                'note' => 'Auto-migrated v1 skin.json to v2 on first refine; knobs filled from algorithm defaults.',
            ];
        }

        return [
            'algorithm' => $algorithm,
            'seed' => $seed,
            'mode' => $mode,
            'knobs' => $knobs,
            'history' => $history,
            'source' => $source,
            'prompt' => $prompt,
            'llm' => $llm,
            'generated_at' => $generatedAt,
        ];
    }

    /**
     * @param list<string> $raw
     * @return array<string, string>
     */
    private function parseSets(array $raw): array
    {
        $out = [];
        foreach ($raw as $entry) {
            if (!is_string($entry) || !str_contains($entry, ':')) {
                throw new \InvalidArgumentException("Malformed --set '{$entry}'. Expected 'name:value'.");
            }
            [$name, $value] = explode(':', $entry, 2);
            $name = trim($name);
            $value = trim($value);
            if ($name === '' || $value === '') {
                throw new \InvalidArgumentException("Malformed --set '{$entry}'. Both name and value must be non-empty.");
            }
            $out[$name] = $value;
        }
        return $out;
    }

    private function fail(OutputInterface $output, bool $asJson, string $message): int
    {
        if ($asJson) {
            $output->writeln((string) json_encode([
                'artifact' => 'semitexa.skins-base.skin-refine/v1',
                'status' => 'error',
                'error' => $message,
            ], JSON_PRETTY_PRINT));
        } else {
            $output->writeln("<error>{$message}</error>");
        }
        return Command::FAILURE;
    }
}
