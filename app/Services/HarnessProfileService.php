<?php

namespace App\Services;

use App\Enums\HarnessScope;
use App\Enums\HarnessType;
use App\Models\HarnessProfile;
use App\Models\User;
use App\Services\Curation\CaptureSanitizer;
use InvalidArgumentException;

/**
 * Stores harness configuration profiles in layered scopes (machine/global,
 * project, or hybrid) and produces provisioning plans & portable JSON bundles
 * to replicate them on a clean machine or repository. Secrets are scrubbed on
 * capture — the hub never stores API keys.
 */
class HarnessProfileService
{
    public const BUNDLE_SCHEMA = 'dev-memory.harness-bundle.v1';

    private const CONFIG_MAX_LENGTH = 200_000;

    public function __construct(
        private CaptureSanitizer $sanitizer,
    ) {}

    /**
     * Um path é seguro para provisionamento se: não faz traversal, não é
     * absoluto de sistema, não é um arquivo de login-shell (executa código),
     * e casa com um prefixo/nome de config conhecido.
     */
    public function isSafePath(string $path): bool
    {
        $path = trim($path);

        if ($path === '' || str_contains($path, '..') || str_contains($path, "\0")) {
            return false;
        }

        // Configs vivem em ~/ (home) ou relativas ao projeto — nunca em /etc, /usr…
        if (str_starts_with($path, '/')) {
            return false;
        }

        $basename = basename($path);

        // Arquivos que executam código no login/shell não são "config" segura.
        $dangerous = ['.bashrc', '.zshrc', '.bash_profile', '.zprofile', '.zshenv', '.profile', '.bash_login'];
        if (in_array($basename, $dangerous, true)) {
            return false;
        }

        $allowedPrefixes = [
            '~/.claude/', '.claude/',
            '~/.codex/', '.codex/',
            '~/.gemini/', '.gemini/', '.agents/',
            '~/.hermes/', '.hermes/',
            '~/.config/', '~/.serena/', '.serena/', '.agent/', '.devorq/',
        ];
        foreach ($allowedPrefixes as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        $allowedNames = [
            '.mcp.json', 'mcp_config.json', 'CLAUDE.md', 'AGENTS.md', '.skills.json',
            'settings.json', 'settings.local.json', 'keybindings.json',
            'config.toml', 'config.json',
        ];

        return in_array($basename, $allowedNames, true);
    }

    /**
     * @param  list<array{path: string, content: string}>  $files
     */
    public function capture(
        HarnessType $harness,
        array $files,
        string $name = 'default',
        ?string $description = null,
        ?User $owner = null,
        ?HarnessScope $scope = null,
        ?string $projectId = null,
    ): HarnessProfile {
        $stored = [];

        foreach ($files as $file) {
            $path = (string) ($file['path'] ?? '');

            if (! $this->isSafePath($path)) {
                throw new InvalidArgumentException("Caminho não permitido para captura de harness: {$path}");
            }

            $result = $this->sanitizer->sanitize($file['content'] ?? '', self::CONFIG_MAX_LENGTH);

            $stored[] = [
                'path' => $path,
                'content' => $result->text,
                'redactions' => $result->redactions,
            ];
        }

        $effectiveScope = $scope ?? $this->inferScope($stored);
        $bundleHash = $this->computeFilesHash($stored);

        $identity = ['user_id' => $owner?->id, 'harness' => $harness->value, 'name' => $name];
        $existing = HarnessProfile::where($identity)->first();

        return HarnessProfile::updateOrCreate(
            $identity,
            [
                'scope' => $effectiveScope->value,
                'project_id' => $effectiveScope === HarnessScope::MACHINE ? null : ($projectId ?? $existing?->project_id),
                'files' => $stored,
                'bundle_hash' => $bundleHash,
                'description' => $description ?? $existing?->description,
                'version' => $existing ? $this->bumpPatch($existing->version) : '1.0.0',
            ],
        );
    }

    /**
     * Build an actionable provisioning plan for the agent (or installer)
     * to apply on a clean machine or repository, optionally filtered by layer.
     *
     * @param  'machine'|'project'|null  $layer
     */
    public function provisionPlan(HarnessProfile $profile, ?string $layer = null): array
    {
        $steps = [];
        $order = 1;
        $needsSecrets = false;

        foreach ($profile->files as $file) {
            $fileLayer = $this->classifyFileLayer((string) ($file['path'] ?? ''));

            if ($layer !== null && $layer !== 'all' && $fileLayer !== $layer) {
                continue;
            }

            $hadSecrets = ! empty($file['redactions']) && array_diff_key($file['redactions'], ['truncated' => true]) !== [];
            $needsSecrets = $needsSecrets || $hadSecrets;

            $steps[] = [
                'order' => $order++,
                'action' => 'write_file',
                'layer' => $fileLayer,
                'path' => $file['path'],
                'content' => $file['content'],
                'had_secrets' => $hadSecrets,
            ];
        }

        $notes = [
            'Aplique cada passo escrevendo o conteúdo no caminho indicado (expanda ~ para o home).',
            'Confirme antes de sobrescrever arquivos existentes.',
            'A configuração inclui a conexão MCP do dev-memory — a partir daqui esta máquina tem o hub (bootstrap).',
        ];

        if ($needsSecrets) {
            $notes[] = 'Arquivos com had_secrets=true tiveram segredos redigidos ([REDACTED]) — insira as credenciais reais na máquina de destino.';
        }

        return [
            'harness' => $profile->harness->value,
            'name' => $profile->name,
            'version' => $profile->version,
            'scope' => ($profile->scope ?? HarnessScope::HYBRID)->value,
            'project_slug' => $profile->project?->slug,
            'bundle_hash' => $profile->bundle_hash ?? $this->computeFilesHash($profile->files),
            'steps' => $steps,
            'notes' => $notes,
        ];
    }

    /**
     * Exporta o perfil em um Bundle Portátil JSON verificável por SHA-256.
     *
     * @return array<string, mixed>
     */
    public function exportBundle(HarnessProfile $profile): array
    {
        $files = $profile->files ?? [];
        $machineCount = count(array_filter($files, fn (array $f) => $this->classifyFileLayer((string) ($f['path'] ?? '')) === 'machine'));
        $projectCount = count($files) - $machineCount;

        return [
            'schema' => self::BUNDLE_SCHEMA,
            'exported_at' => now()->toIso8601String(),
            'harness' => $profile->harness->value,
            'name' => $profile->name,
            'version' => $profile->version,
            'scope' => ($profile->scope ?? HarnessScope::HYBRID)->value,
            'project_slug' => $profile->project?->slug,
            'description' => $profile->description,
            'checksum_sha256' => $this->computeFilesHash($files),
            'layers' => [
                'machine_files_count' => $machineCount,
                'project_files_count' => $projectCount,
            ],
            'files' => $files,
        ];
    }

    /**
     * Importa um Bundle JSON validando schema, checksum SHA-256, paths seguros
     * e re-sanitizando o conteúdo antes de persistir no hub.
     *
     * @param  array<string, mixed>  $bundle
     */
    public function importBundle(
        array $bundle,
        ?User $owner = null,
        ?string $overrideName = null,
        ?string $projectId = null,
    ): HarnessProfile {
        if (($bundle['schema'] ?? null) !== self::BUNDLE_SCHEMA) {
            throw new InvalidArgumentException('Schema de bundle inválido. Esperado: '.self::BUNDLE_SCHEMA);
        }

        $harness = HarnessType::tryFrom((string) ($bundle['harness'] ?? ''));
        if ($harness === null) {
            throw new InvalidArgumentException('Harness inválido no bundle.');
        }

        $files = $bundle['files'] ?? null;
        if (! is_array($files) || $files === []) {
            throw new InvalidArgumentException('O bundle não contém arquivos válidos.');
        }

        $expectedHash = $bundle['checksum_sha256'] ?? null;
        if (is_string($expectedHash) && $expectedHash !== '') {
            $actualHash = $this->computeFilesHash($files);
            if (! hash_equals($expectedHash, $actualHash)) {
                throw new InvalidArgumentException('Checksum SHA-256 do bundle inválido ou arquivo adulterado.');
            }
        }

        $scope = isset($bundle['scope']) ? HarnessScope::tryFrom((string) $bundle['scope']) : null;
        $name = trim((string) ($overrideName ?: ($bundle['name'] ?? 'default'))) ?: 'default';
        $description = isset($bundle['description']) ? (string) $bundle['description'] : null;

        return $this->capture(
            harness: $harness,
            files: $files,
            name: $name,
            description: $description,
            owner: $owner,
            scope: $scope,
            projectId: $projectId,
        );
    }

    public function classifyFileLayer(string $path): string
    {
        return str_starts_with(trim($path), '~/') ? 'machine' : 'project';
    }

    /**
     * @param  list<array<string, mixed>>  $files
     */
    private function inferScope(array $files): HarnessScope
    {
        $hasMachine = false;
        $hasProject = false;

        foreach ($files as $file) {
            if ($this->classifyFileLayer((string) ($file['path'] ?? '')) === 'machine') {
                $hasMachine = true;
            } else {
                $hasProject = true;
            }
        }

        return match (true) {
            $hasMachine && ! $hasProject => HarnessScope::MACHINE,
            $hasProject && ! $hasMachine => HarnessScope::PROJECT,
            default => HarnessScope::HYBRID,
        };
    }

    /**
     * @param  list<array<string, mixed>>  $files
     */
    private function computeFilesHash(array $files): string
    {
        return hash('sha256', (string) json_encode($files, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function bumpPatch(string $version): string
    {
        $parts = array_pad(explode('.', $version), 3, '0');
        $parts[2] = (string) (((int) $parts[2]) + 1);

        return implode('.', $parts);
    }
}
