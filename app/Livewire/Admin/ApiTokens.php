<?php

namespace App\Livewire\Admin;

use App\Enums\TokenScope;
use App\Mcp\MemoryMcpServer;
use App\Models\ApiToken;
use App\Models\Project;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Validate;
use Livewire\Component;

#[Title('Tokens MCP')]
class ApiTokens extends Component
{
    #[Validate('required|string|max:255')]
    public string $name = '';

    /** '0' = sem expiração; caso contrário, dias de validade. */
    #[Validate('in:0,30,90,365')]
    public string $expiresInDays = '0';

    #[Validate('required|in:project,personal,global')]
    public string $scope = 'project';

    public ?string $selectedProjectId = null;

    #[Validate('nullable|string|max:500')]
    public string $repositoryUrl = '';

    public bool $strictRepoCheck = false;

    #[Validate('required|string|max:64')]
    public string $envVarName = 'DEV_MEMORY_MCP_TOKEN';

    public ?string $plaintext = null;

    /** @var array<string, string> tokenId => plaintext revelado sob demanda */
    public array $revealedTokens = [];

    public ?string $couplingTokenId = null;

    /** @var array<string, string> tokenId => input de edição de repositório GitHub */
    public array $repoInputs = [];

    /** @var array<string, string> tokenId => nome da variável de ambiente (.env) */
    public array $envVarInputs = [];

    public string $toolSearch = '';

    public string $toolCategory = 'all';

    public function updatedSelectedProjectId(?string $value): void
    {
        if (! $value) {
            $this->repositoryUrl = '';

            return;
        }

        $project = Project::where('id', $value)
            ->where('user_id', auth()->id())
            ->first();

        $this->repositoryUrl = (string) ($project?->repository_url ?? '');
    }

    public function create(): void
    {
        $this->validate();

        $tokenScope = TokenScope::from($this->scope);
        $user = auth()->user();

        if ($tokenScope === TokenScope::GLOBAL && ! $user?->is_admin) {
            $this->addError('scope', 'Somente administradores podem emitir tokens globais.');

            return;
        }

        $repoInput = trim($this->repositoryUrl);
        $repoSlug = null;
        $canonicalRepoUrl = null;

        if ($tokenScope === TokenScope::PROJECT && $repoInput !== '') {
            $repoSlug = Project::parseRepositorySlug($repoInput);
            if ($repoSlug === null) {
                $this->addError('repositoryUrl', 'Formato inválido. Use https://github.com/org/repo, git@github.com:org/repo.git ou org/repo.');

                return;
            }
            $canonicalRepoUrl = Project::canonicalGithubUrl($repoSlug);
        }

        $project = null;
        if ($tokenScope === TokenScope::PROJECT) {
            if ($this->selectedProjectId) {
                $project = Project::where('id', $this->selectedProjectId)
                    ->where('user_id', $user->id)
                    ->first();
            }

            if ($project === null) {
                $slug = Str::slug($this->name) ?: 'default';
                $project = Project::firstOrCreate(
                    ['user_id' => $user->id, 'slug' => $slug],
                    ['name' => $this->name],
                );
            }

            if ($repoSlug !== null) {
                $project->update([
                    'repository_slug' => $repoSlug,
                    'repository_url' => $canonicalRepoUrl,
                ]);
            }
        }

        $expiresAt = $this->expiresInDays === '0' ? null : now()->addDays((int) $this->expiresInDays);

        $envVar = ApiToken::sanitizeEnvVarName($this->envVarName);

        [$token, $plain] = ApiToken::issue(
            user: $user,
            name: $this->name,
            expiresAt: $expiresAt,
            project: $project,
            global: $tokenScope === TokenScope::GLOBAL,
            scope: $tokenScope,
            strictRepoCheck: $tokenScope === TokenScope::PROJECT && $this->strictRepoCheck,
            envVarName: $envVar,
        );

        $this->plaintext = $plain;
        $this->revealedTokens[$token->id] = $plain;
        if ($tokenScope === TokenScope::PROJECT) {
            $this->couplingTokenId = $token->id;
            $this->repoInputs[$token->id] = (string) ($project?->repository_url ?? '');
            $this->envVarInputs[$token->id] = $token->effectiveEnvVarName();
        }

        $this->name = '';
        $this->expiresInDays = '0';
        $this->selectedProjectId = null;
        $this->repositoryUrl = '';
        $this->strictRepoCheck = false;
        $this->envVarName = 'DEV_MEMORY_MCP_TOKEN';

        $this->dispatch('show-toast', message: 'Token criado — pronto para copiar e acoplar no projeto!', type: 'sucesso');
    }

    public function toggleCouplingKit(string $id): void
    {
        if ($this->couplingTokenId === $id) {
            $this->couplingTokenId = null;

            return;
        }

        $token = ApiToken::with('project')
            ->where('id', $id)
            ->where('user_id', auth()->id())
            ->first();

        if (! $token) {
            return;
        }

        $this->couplingTokenId = $id;
        $this->repoInputs[$id] = (string) ($token->project?->repository_url ?? '');
        $this->envVarInputs[$id] = $token->effectiveEnvVarName();
    }

    public function saveTokenRepository(string $id): void
    {
        $token = ApiToken::with('project')
            ->where('id', $id)
            ->where('user_id', auth()->id())
            ->first();

        if (! $token || ! $token->project) {
            return;
        }

        $envVarRaw = trim((string) ($this->envVarInputs[$id] ?? ''));
        $envVar = ApiToken::sanitizeEnvVarName($envVarRaw);
        $this->envVarInputs[$id] = $envVar;

        $raw = trim((string) ($this->repoInputs[$id] ?? ''));

        if ($raw === '') {
            $token->project->update(['repository_slug' => null, 'repository_url' => null]);
            $token->update([
                'handshake_status' => null,
                'strict_repo_check' => false,
                'env_var_name' => $envVar,
            ]);
            $this->dispatch('show-toast', message: "Configuração salva (variável: {$envVar})", type: 'aviso');

            return;
        }

        $slug = Project::parseRepositorySlug($raw);
        if ($slug === null) {
            $this->dispatch('show-toast', message: 'Repositório inválido. Use https://github.com/org/repo ou org/repo.', type: 'erro');

            return;
        }

        $canonical = Project::canonicalGithubUrl($slug);
        $token->project->update([
            'repository_slug' => $slug,
            'repository_url' => $canonical,
        ]);

        $newStatus = $token->last_handshake_repo !== null
            ? ($token->last_handshake_repo === $slug ? 'verified' : 'mismatch')
            : 'pending';

        $token->update([
            'handshake_status' => $newStatus,
            'env_var_name' => $envVar,
        ]);
        $this->repoInputs[$id] = (string) $canonical;

        $this->dispatch('show-toast', message: "Salvo: {$slug} · Variável {$envVar}", type: 'sucesso');
    }

    public function toggleStrictRepoCheck(string $id): void
    {
        $token = ApiToken::with('project')
            ->where('id', $id)
            ->where('user_id', auth()->id())
            ->first();

        if (! $token || $token->effectiveScope() !== TokenScope::PROJECT) {
            return;
        }

        if (! $token->strict_repo_check && $token->project?->repository_slug === null) {
            $this->couplingTokenId = $token->id;
            $this->repoInputs[$id] = '';
            $this->dispatch('show-toast', message: 'Vincule um repositório GitHub primeiro para ativar a trava estrita.', type: 'aviso');

            return;
        }

        $token->update(['strict_repo_check' => ! $token->strict_repo_check]);

        $msg = $token->strict_repo_check
            ? 'Trava estrita ATIVADA — requisições fora deste repositório serão bloqueadas'
            : 'Trava estrita DESATIVADA — divergências apenas geram alerta';

        $this->dispatch('show-toast', message: $msg, type: 'info');
    }

    public function getCouplingMcpJson(string $id): ?string
    {
        $token = ApiToken::with('project')
            ->where('id', $id)
            ->where('user_id', auth()->id())
            ->first();

        if (! $token) {
            return null;
        }

        $envVar = $token->effectiveEnvVarName();

        $headers = [
            'Authorization' => 'Bearer ${'.$envVar.':-}',
        ];

        if ($token->project?->repository_slug) {
            $headers['X-MCP-Project-Repo'] = $token->project->repository_slug;
        }

        return json_encode([
            'mcpServers' => [
                'dev-memory' => [
                    'type' => 'http',
                    'url' => url('/api/mcp'),
                    'headers' => $headers,
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function getCouplingEnvLine(string $id): ?string
    {
        $token = ApiToken::where('id', $id)
            ->where('user_id', auth()->id())
            ->first();

        if (! $token || ! $token->canReveal()) {
            $this->dispatch('show-toast', message: 'Token legado (somente hash). Clique em ROTACIONAR para obter a linha .env.', type: 'aviso');

            return null;
        }

        return $token->effectiveEnvVarName().'='.$token->encrypted_token;
    }

    public function getCouplingBashCommand(string $id): ?string
    {
        $token = ApiToken::with('project')
            ->where('id', $id)
            ->where('user_id', auth()->id())
            ->first();

        if (! $token || ! $token->canReveal()) {
            $this->dispatch('show-toast', message: 'Rotacione este token legado primeiro para gerar o comando de acoplamento.', type: 'aviso');

            return null;
        }

        $mcpUrl = url('/api/mcp');
        $plain = $token->encrypted_token;
        $envVar = $token->effectiveEnvVarName();
        $expectedRepo = $token->project?->repository_slug ?? '';

        return <<<BASH
bash -c 'set -e; ENV_KEY="{$envVar}"; TOKEN_VAL="{$plain}"; REPO=\$(git config --get remote.origin.url 2>/dev/null || basename "\$PWD"); BRANCH=\$(git rev-parse --abbrev-ref HEAD 2>/dev/null || echo "main"); HDR_REPO=\$(printf "%s" "\$REPO" | sed -E "s#.*github\\.com[:/]([^/]+/[^/.]+)(\\.git)?.*#\\1#" | tr "[:upper:]" "[:lower:]"); [ -z "\$HDR_REPO" ] && HDR_REPO="{$expectedRepo}"; touch .env; if grep -qE "^\${ENV_KEY}=" .env; then grep -vE "^\${ENV_KEY}=" .env > .env.tmp && mv .env.tmp .env; fi; printf "%s=%s\\n" "\$ENV_KEY" "\$TOKEN_VAL" >> .env; if [ -f .env.example ] && ! grep -qE "^\${ENV_KEY}=" .env.example; then printf "\\n# Dev Memory Hub MCP\\n%s=\\n" "\$ENV_KEY" >> .env.example; fi; AUTH_REF="Bearer \\\${\${ENV_KEY}:-}"; if command -v jq >/dev/null 2>&1 && [ -f .mcp.json ]; then tmp=\$(mktemp); DM_URL="{$mcpUrl}" DM_AUTH="\$AUTH_REF" DM_REPO="\$HDR_REPO" jq ".mcpServers[\\"dev-memory\\"] = {type:\\"http\\",url:env.DM_URL,headers:{Authorization:env.DM_AUTH,\\"X-MCP-Project-Repo\\":env.DM_REPO}}" .mcp.json > "\$tmp" && mv "\$tmp" .mcp.json; else printf "{\\n  \\"mcpServers\\": {\\n    \\"dev-memory\\": {\\n      \\"type\\": \\"http\\",\\n      \\"url\\": \\"{$mcpUrl}\\",\\n      \\"headers\\": {\\n        \\"Authorization\\": \\"%s\\",\\n        \\"X-MCP-Project-Repo\\": \\"%s\\"\\n      }\\n    }\\n  }\\n}\\n" "\$AUTH_REF" "\$HDR_REPO" > .mcp.json; fi; echo "==> .env atualizado e .mcp.json limpo (sem segredo). Rodando crosscheck..."; curl -sS -X POST "{$mcpUrl}" -H "Content-Type: application/json" -H "Authorization: Bearer \${TOKEN_VAL}" -H "X-MCP-Project-Repo: \$REPO" -d "{\\"jsonrpc\\":\\"2.0\\",\\"id\\":1,\\"method\\":\\"tools/call\\",\\"params\\":{\\"name\\":\\"project_couple_check\\",\\"arguments\\":{\\"repository_url\\":\\"\$REPO\\",\\"branch\\":\\"\$BRANCH\\",\\"client\\":\\"bash-coupler\\"}}}";'
BASH;
    }

    public function toggleReveal(string $id): void
    {
        if (isset($this->revealedTokens[$id])) {
            unset($this->revealedTokens[$id]);

            return;
        }

        $token = ApiToken::where('id', $id)->where('user_id', auth()->id())->first();

        if (! $token) {
            return;
        }

        if (! $token->canReveal()) {
            $this->dispatch('show-toast', message: 'Token legado (somente hash SHA-256). Use ROTACIONAR para gerar um novo token revelável.', type: 'aviso');

            return;
        }

        $this->revealedTokens[$id] = (string) $token->encrypted_token;
    }

    public function getPlaintext(string $id): ?string
    {
        $token = ApiToken::where('id', $id)->where('user_id', auth()->id())->first();

        if (! $token || ! $token->canReveal()) {
            $this->dispatch('show-toast', message: 'Este token legado não pode ser recuperado. Clique em ROTACIONAR.', type: 'aviso');

            return null;
        }

        return (string) $token->encrypted_token;
    }

    public function rotate(string $id): void
    {
        $token = ApiToken::where('id', $id)->where('user_id', auth()->id())->first();

        if (! $token) {
            return;
        }

        $plain = $token->rotate();
        $this->revealedTokens[$token->id] = $plain;

        $this->dispatch('show-toast', message: 'Token rotacionado — novo segredo pronto para cópia', type: 'sucesso');
    }

    public function revoke(string $id): void
    {
        unset($this->revealedTokens[$id]);
        if ($this->couplingTokenId === $id) {
            $this->couplingTokenId = null;
        }
        ApiToken::where('id', $id)->where('user_id', auth()->id())->delete();

        $this->dispatch('show-toast', message: 'Token revogado', type: 'aviso');
    }

    #[Computed]
    public function catalog(): array
    {
        return app(MemoryMcpServer::class)->toolCatalog();
    }

    #[Computed]
    public function catalogCategories(): array
    {
        return collect($this->catalog)
            ->pluck('category')
            ->unique()
            ->values()
            ->all();
    }

    #[Computed]
    public function filteredTools(): array
    {
        $search = mb_strtolower(trim($this->toolSearch));

        return collect($this->catalog)
            ->filter(function (array $tool) use ($search) {
                if ($this->toolCategory !== 'all' && $tool['category'] !== $this->toolCategory) {
                    return false;
                }

                if ($search === '') {
                    return true;
                }

                return str_contains(mb_strtolower($tool['name']), $search)
                    || str_contains(mb_strtolower($tool['description']), $search)
                    || str_contains(mb_strtolower($tool['when']), $search);
            })
            ->values()
            ->all();
    }

    public function render()
    {
        $userId = auth()->id();

        return view('livewire.admin.api-tokens', [
            'tokens' => ApiToken::with('project:id,name,slug,repository_url,repository_slug')
                ->where('user_id', $userId)
                ->latest()
                ->get(),
            'projects' => Project::where('user_id', $userId)->orderBy('name')->get(['id', 'name', 'slug', 'repository_url', 'repository_slug']),
        ]);
    }
}
