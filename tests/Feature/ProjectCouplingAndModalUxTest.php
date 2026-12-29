<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\TokenScope;
use App\Livewire\Admin\ApiTokens;
use App\Models\ApiToken;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ProjectCouplingAndModalUxTest extends TestCase
{
    use RefreshDatabase;

    public function test_normalizes_github_repository_formats_canonically(): void
    {
        $this->assertSame('nandodev/eventos-control', Project::parseRepositorySlug('https://github.com/NandoDev/Eventos-Control.git'));
        $this->assertSame('nandodev/eventos-control', Project::parseRepositorySlug('git@github.com:NandoDev/Eventos-Control.git'));
        $this->assertSame('nandodev/eventos-control', Project::parseRepositorySlug('ssh://git@github.com/NandoDev/Eventos-Control'));
        $this->assertSame('nandodev/eventos-control', Project::parseRepositorySlug('NandoDev/Eventos-Control/'));
        $this->assertSame('https://github.com/nandodev/eventos-control', Project::canonicalGithubUrl('git@github.com:NandoDev/Eventos-Control.git'));

        $this->assertNull(Project::parseRepositorySlug(''));
        $this->assertNull(Project::parseRepositorySlug('apenas-um-nome-sem-barra'));
    }

    public function test_issues_token_bound_to_github_repo_and_generates_zero_secret_coupling_kit(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $component = Livewire::actingAs($admin)->test(ApiTokens::class)
            ->set('name', 'Eventos Control')
            ->set('scope', 'project')
            ->set('repositoryUrl', 'git@github.com:NandoDev/Eventos-Control.git')
            ->set('envVarName', 'events_dev_memory_token')
            ->set('strictRepoCheck', true)
            ->call('create')
            ->assertHasNoErrors();

        $token = ApiToken::with('project')->where('user_id', $admin->id)->firstOrFail();

        $this->assertSame('nandodev/eventos-control', $token->project->repository_slug);
        $this->assertSame('https://github.com/nandodev/eventos-control', $token->project->repository_url);
        $this->assertSame('EVENTS_DEV_MEMORY_TOKEN', $token->effectiveEnvVarName());
        $this->assertTrue($token->strict_repo_check);
        $this->assertSame('pending', $token->handshake_status);

        // .mcp.json nunca deve conter o segredo em texto plano!
        $mcpJson = $component->instance()->getCouplingMcpJson($token->id);
        $this->assertNotNull($mcpJson);
        $this->assertStringNotContainsString($token->encrypted_token, $mcpJson);
        $decoded = json_decode($mcpJson, true);
        $this->assertSame('Bearer ${EVENTS_DEV_MEMORY_TOKEN:-}', $decoded['mcpServers']['dev-memory']['headers']['Authorization']);
        $this->assertSame('nandodev/eventos-control', $decoded['mcpServers']['dev-memory']['headers']['X-MCP-Project-Repo']);

        $envLine = $component->instance()->getCouplingEnvLine($token->id);
        $this->assertSame('EVENTS_DEV_MEMORY_TOKEN='.$token->encrypted_token, $envLine);

        $bashCmd = $component->instance()->getCouplingBashCommand($token->id);
        $this->assertNotNull($bashCmd);
        $this->assertStringContainsString('project_couple_check', $bashCmd);

        // Valida execução real em diretório estilo `events` (preserva laravel-boost, grava segredo só no .env)
        if (trim((string) shell_exec('command -v jq 2>/dev/null')) !== '') {
            $tmpDir = sys_get_temp_dir().'/events-couple-'.uniqid();
            File::ensureDirectoryExists($tmpDir);
            File::put($tmpDir.'/.mcp.json', json_encode([
                'mcpServers' => [
                    'laravel-boost' => ['command' => 'docker', 'args' => ['compose', 'exec', '-T', 'laravel.test', 'php', 'artisan', 'boost:mcp']],
                ],
            ], JSON_PRETTY_PRINT));
            File::put($tmpDir.'/.env.example', "APP_NAME=Events\n");

            $wrapped = "curl() { echo '{\"result\":true}'; }\nexport -f curl\n".$bashCmd;
            $process = new Process(['bash', '-c', $wrapped], $tmpDir);
            $process->setTimeout(10);
            $process->run();

            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

            $writtenMcp = File::get($tmpDir.'/.mcp.json');
            $this->assertStringNotContainsString($token->encrypted_token, $writtenMcp);
            $mcpData = json_decode($writtenMcp, true);
            $this->assertArrayHasKey('laravel-boost', $mcpData['mcpServers']);
            $this->assertSame('Bearer ${EVENTS_DEV_MEMORY_TOKEN:-}', $mcpData['mcpServers']['dev-memory']['headers']['Authorization']);

            $writtenEnv = File::get($tmpDir.'/.env');
            $this->assertStringContainsString('EVENTS_DEV_MEMORY_TOKEN='.$token->encrypted_token, $writtenEnv);

            $writtenExample = File::get($tmpDir.'/.env.example');
            $this->assertStringContainsString("EVENTS_DEV_MEMORY_TOKEN=\n", $writtenExample);
            $this->assertStringNotContainsString($token->encrypted_token, $writtenExample);

            File::deleteDirectory($tmpDir);
        }
    }

    public function test_project_couple_check_verifies_matching_repo_and_flags_mismatch(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $project = Project::create([
            'user_id' => $user->id,
            'name' => 'App Oficial',
            'slug' => 'app-oficial',
            'repository_slug' => 'org/app-oficial',
            'repository_url' => 'https://github.com/org/app-oficial',
        ]);

        [$token, $plain] = ApiToken::issue($user, 'token-app', project: $project, strictRepoCheck: false);

        // Handshake com repositório divergente (modo aviso: retorna mismatch sem 403 HTTP)
        $mismatchRes = $this->withHeaders(['Authorization' => "Bearer {$plain}"])
            ->postJson('/api/mcp', [
                'jsonrpc' => '2.0',
                'method' => 'tools/call',
                'params' => [
                    'name' => 'project_couple_check',
                    'arguments' => ['repository_url' => 'https://github.com/org/outro-repo.git'],
                ],
                'id' => 1,
            ])->assertOk();

        $mismatchPayload = json_decode($mismatchRes->json('result.content.0.text'), true);
        $this->assertFalse($mismatchPayload['verified']);
        $this->assertSame('mismatch', $mismatchPayload['status']);
        $this->assertSame('mismatch', $token->fresh()->handshake_status);
        $this->assertSame('org/outro-repo', $token->fresh()->last_handshake_repo);

        // Handshake com repositório correto via SSH -> verified!
        $okRes = $this->withHeaders(['Authorization' => "Bearer {$plain}"])
            ->postJson('/api/mcp', [
                'jsonrpc' => '2.0',
                'method' => 'tools/call',
                'params' => [
                    'name' => 'project_couple_check',
                    'arguments' => ['repository_url' => 'git@github.com:Org/App-Oficial.git', 'branch' => 'main'],
                ],
                'id' => 2,
            ])->assertOk();

        $okPayload = json_decode($okRes->json('result.content.0.text'), true);
        $this->assertTrue($okPayload['verified']);
        $this->assertSame('verified', $okPayload['status']);
        $this->assertSame('verified', $token->fresh()->handshake_status);
        $this->assertNotNull($token->fresh()->coupled_at);
    }

    public function test_project_couple_check_fails_closed_for_unlinked_invalid_header_mismatch_and_only_verifies_match(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $user = User::factory()->create(['is_admin' => false]);

        $boundProject = Project::create([
            'user_id' => $user->id,
            'name' => 'App Estrito',
            'slug' => 'app-estrito',
            'repository_slug' => 'org/app-estrito',
            'repository_url' => 'https://github.com/org/app-estrito',
        ]);
        $unlinkedProject = Project::create([
            'user_id' => $user->id,
            'name' => 'App Sem Repo',
            'slug' => 'app-sem-repo',
            'repository_slug' => null,
            'repository_url' => null,
        ]);

        [$strictToken, $strictPlain] = ApiToken::issue($user, 'token-estrito-cc', project: $boundProject, strictRepoCheck: true);
        [$unlinkedToken, $unlinkedPlain] = ApiToken::issue($user, 'token-sem-repo-cc', project: $unlinkedProject, strictRepoCheck: true);
        [$globalToken, $globalPlain] = ApiToken::issue($admin, 'token-global-cc', scope: TokenScope::GLOBAL);
        [$personalToken, $personalPlain] = ApiToken::issue($user, 'token-pessoal-cc', scope: TokenScope::PERSONAL);

        $callCoupleCheck = function (string $plain, string $repositoryUrl, int $id): array {
            $this->flushHeaders();
            $response = $this->withHeaders(['Authorization' => "Bearer {$plain}"])
                ->postJson('/api/mcp', [
                    'jsonrpc' => '2.0',
                    'method' => 'tools/call',
                    'params' => [
                        'name' => 'project_couple_check',
                        'arguments' => ['repository_url' => $repositoryUrl],
                    ],
                    'id' => $id,
                ])
                ->assertOk();

            $rawText = (string) $response->json('result.content.0.text');
            $this->assertStringNotContainsString($plain, $rawText);

            return json_decode($rawText, true, flags: JSON_THROW_ON_ERROR);
        };

        // unlinked: projeto sem repositório vinculado + entrada inválida (auto-bind não ocorre)
        $unlinkedProjectPayload = $callCoupleCheck($unlinkedPlain, 'not-a-repo', 1);
        $this->assertFalse($unlinkedProjectPayload['verified']);
        $this->assertSame('unlinked', $unlinkedProjectPayload['status']);
        $this->assertFalse($unlinkedProjectPayload['strict_blocked']);
        $this->assertNull($unlinkedProjectPayload['expected_repository']);
        $this->assertNull($unlinkedProjectPayload['detected_repository']);
        $this->assertNull($unlinkedToken->fresh()->handshake_status);
        $this->assertNull($unlinkedToken->fresh()->coupled_at);
        $this->assertNull($unlinkedProject->fresh()->repository_slug);

        // unlinked: tokens global e personal nunca podem retornar verified: true
        foreach ([[$globalToken, $globalPlain, 'global', 2], [$personalToken, $personalPlain, 'personal', 3]] as [$token, $plain, $expectedScope, $id]) {
            $payload = $callCoupleCheck($plain, 'org/app-estrito', $id);
            $this->assertFalse($payload['verified']);
            $this->assertSame('unlinked', $payload['status']);
            $this->assertSame($expectedScope, $payload['scope']);
            $this->assertFalse($payload['strict_blocked']);
            $this->assertNull($payload['expected_repository']);
            $this->assertSame('org/app-estrito', $payload['detected_repository']);
            $this->assertNull($token->fresh()->handshake_status);
            $this->assertNull($token->fresh()->coupled_at);
        }

        // invalid_header: nunca retorna verified: true e nunca ecoa segredo/entrada bruta
        $fakeSecret = 'FAKE_SECRET_VALUE_987654';
        $invalidPayload = $callCoupleCheck($strictPlain, "Bearer {$fakeSecret}", 4);
        $this->assertFalse($invalidPayload['verified']);
        $this->assertSame('invalid_header', $invalidPayload['status']);
        $this->assertTrue($invalidPayload['strict_blocked']);
        $this->assertSame('org/app-estrito', $invalidPayload['expected_repository']);
        $this->assertNull($invalidPayload['detected_repository']);
        $this->assertStringNotContainsString($fakeSecret, (string) json_encode($invalidPayload));
        $this->assertSame('invalid_header', $strictToken->fresh()->handshake_status);
        $this->assertNull($strictToken->fresh()->coupled_at);

        // mismatch: retorna verified: false com strict_blocked true quando strict_repo_check está ativo
        $mismatchPayload = $callCoupleCheck($strictPlain, 'https://github.com/org/outro-repo.git', 5);
        $this->assertFalse($mismatchPayload['verified']);
        $this->assertSame('mismatch', $mismatchPayload['status']);
        $this->assertTrue($mismatchPayload['strict_blocked']);
        $this->assertSame('org/app-estrito', $mismatchPayload['expected_repository']);
        $this->assertSame('org/outro-repo', $mismatchPayload['detected_repository']);
        $this->assertSame('mismatch', $strictToken->fresh()->handshake_status);
        $this->assertNull($strictToken->fresh()->coupled_at);

        // verified: somente repositório correspondente devolve verified: true
        $verifiedPayload = $callCoupleCheck($strictPlain, 'https://github.com/Org/App-Estrito.git', 6);
        $this->assertTrue($verifiedPayload['verified']);
        $this->assertSame('verified', $verifiedPayload['status']);
        $this->assertSame('org/app-estrito', $verifiedPayload['repository']);
        $this->assertSame('verified', $strictToken->fresh()->handshake_status);
        $this->assertNotNull($strictToken->fresh()->coupled_at);
    }

    public function test_strict_repo_check_blocks_requests_from_wrong_or_missing_repo_header(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $project = Project::create([
            'user_id' => $user->id,
            'name' => 'App Blindado',
            'slug' => 'app-blindado',
            'repository_slug' => 'org/app-blindado',
            'repository_url' => 'https://github.com/org/app-blindado',
        ]);

        [$token, $plain] = ApiToken::issue($user, 'token-estrito', project: $project, strictRepoCheck: true);

        // Sem header X-MCP-Project-Repo em chamada de dados -> 403 (-32003)
        $this->withHeaders(['Authorization' => "Bearer {$plain}"])
            ->postJson('/api/mcp', [
                'jsonrpc' => '2.0',
                'method' => 'tools/call',
                'params' => ['name' => 'memory_stats', 'arguments' => []],
                'id' => 1,
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', -32003);

        // Com header X-MCP-Project-Repo de outro repositório -> 403 (-32003) e grava mismatch
        $this->withHeaders([
            'Authorization' => "Bearer {$plain}",
            'X-MCP-Project-Repo' => 'org/repo-invasor',
        ])
            ->postJson('/api/mcp', [
                'jsonrpc' => '2.0',
                'method' => 'tools/call',
                'params' => ['name' => 'memory_stats', 'arguments' => []],
                'id' => 2,
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', -32003);

        $this->assertSame('mismatch', $token->fresh()->handshake_status);

        // Com header X-MCP-Project-Repo correto -> 200 OK e grava verified!
        $this->withHeaders([
            'Authorization' => "Bearer {$plain}",
            'X-MCP-Project-Repo' => 'https://github.com/org/app-blindado.git',
        ])
            ->postJson('/api/mcp', [
                'jsonrpc' => '2.0',
                'method' => 'tools/call',
                'params' => ['name' => 'memory_stats', 'arguments' => []],
                'id' => 3,
            ])
            ->assertOk();

        $this->assertSame('verified', $token->fresh()->handshake_status);
    }

    public function test_harness_admin_page_defines_alpine_entangle_for_show_import_modal(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $response = $this->actingAs($admin)->get('/admin/harness');

        $response->assertOk();
        $response->assertSee("\$wire.entangle('showImportModal')", false);
        $response->assertSee('confirmingDelete', false);
    }
}
