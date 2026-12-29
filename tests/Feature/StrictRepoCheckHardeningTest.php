<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\TokenScope;
use App\Models\ApiToken;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class StrictRepoCheckHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function makeBoundProjectToken(bool $strict = true): array
    {
        $user = User::factory()->create(['is_admin' => false]);
        $project = Project::create([
            'user_id' => $user->id,
            'name' => 'Repo Protegido',
            'slug' => 'repo-protegido',
            'repository_slug' => 'org/repo-protegido',
            'repository_url' => 'https://github.com/org/repo-protegido',
        ]);

        return ApiToken::issue($user, 'token-protegido', project: $project, strictRepoCheck: $strict);
    }

    private function mcpCall(string $plain, array $payload, ?string $repoHeader = null)
    {
        $this->flushHeaders();
        $headers = ['Authorization' => "Bearer {$plain}"];

        if ($repoHeader !== null) {
            $headers['X-MCP-Project-Repo'] = $repoHeader;
        }

        return $this->withHeaders($headers)->postJson('/api/mcp', $payload);
    }

    private function dataCallPayload(int $id = 1): array
    {
        return [
            'jsonrpc' => '2.0',
            'method' => 'tools/call',
            'params' => ['name' => 'memory_stats', 'arguments' => []],
            'id' => $id,
        ];
    }

    public function test_valid_project_repo_headers_pass_and_verify_handshake(): void
    {
        [$token, $plain] = $this->makeBoundProjectToken(strict: true);

        $formats = [
            'org/repo-protegido',
            'https://github.com/Org/Repo-Protegido.git',
            'git@github.com:org/repo-protegido.git',
        ];

        foreach ($formats as $index => $header) {
            $this->mcpCall($plain, $this->dataCallPayload($index + 1), $header)
                ->assertOk()
                ->assertJsonMissingPath('error');

            $fresh = $token->fresh();
            $this->assertSame('verified', $fresh->handshake_status);
            $this->assertSame('org/repo-protegido', $fresh->last_handshake_repo);
            $this->assertNotNull($fresh->coupled_at);
        }
    }

    public function test_global_and_personal_tokens_never_activate_strict_check_or_autobind(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $unlinkedProject = Project::create([
            'user_id' => $admin->id,
            'name' => 'Sem Repo',
            'slug' => 'sem-repo',
            'repository_slug' => null,
            'repository_url' => null,
        ]);

        [$globalToken, $globalPlain] = ApiToken::issue($admin, 'global-op', scope: TokenScope::GLOBAL, strictRepoCheck: true);
        [$personalToken, $personalPlain] = ApiToken::issue($admin, 'pessoal-op', scope: TokenScope::PERSONAL, strictRepoCheck: true);

        // Força estado anômalo diretamente no banco para provar defesa em profundidade
        $globalToken->forceFill(['strict_repo_check' => true, 'project_id' => $unlinkedProject->id])->save();
        $personalToken->forceFill(['strict_repo_check' => true, 'project_id' => $unlinkedProject->id])->save();

        foreach ([$globalPlain, $personalPlain] as $plain) {
            $this->mcpCall($plain, $this->dataCallPayload(1), null)->assertOk();
            $this->mcpCall($plain, $this->dataCallPayload(2), '   ')->assertOk();
            $this->mcpCall($plain, $this->dataCallPayload(3), 'not-a-repo')->assertOk();
            $this->mcpCall($plain, $this->dataCallPayload(4), 'org/invasor')->assertOk();
        }

        // autoBindIfEmpty deve ser completamente ignorado em global/personal
        foreach ([$globalToken, $personalToken] as $token) {
            $result = $token->fresh()->verifyRepositoryHandshake('org/tentativa-bind', autoBindIfEmpty: true);

            $this->assertSame('unlinked', $result['status']);
            $this->assertFalse($result['blocked']);
            $this->assertNull($result['bound_repository']);
            $this->assertNull($token->fresh()->handshake_status);
            $this->assertNull($token->fresh()->coupled_at);
        }

        $this->assertNull($unlinkedProject->fresh()->repository_slug);
    }

    public function test_malformed_and_whitespace_headers_block_data_calls_with_distinct_messages(): void
    {
        [$token, $plain] = $this->makeBoundProjectToken(strict: true);

        $missingRes = $this->mcpCall($plain, $this->dataCallPayload(1), null)
            ->assertStatus(403)
            ->assertJsonPath('error.code', -32003);
        $missingMsg = (string) $missingRes->json('error.message');
        $this->assertStringContainsString('inclua o header', $missingMsg);

        $whitespaceRes = $this->mcpCall($plain, $this->dataCallPayload(2), '   ')
            ->assertStatus(403)
            ->assertJsonPath('error.code', -32003);
        $this->assertSame($missingMsg, (string) $whitespaceRes->json('error.message'));
        $this->assertNull($token->fresh()->coupled_at);

        $malformedValues = [
            'not-a-repo',
            '../../evil',
            '../evil',
            './repo',
            'org/..',
            'https://github.com/org/repo/../../other/repo',
            'https://github.com/org/repo/.',
            'https://github.com/org/repo/..',
        ];

        foreach ($malformedValues as $idx => $badHeader) {
            $badRes = $this->mcpCall($plain, $this->dataCallPayload(10 + $idx), $badHeader)
                ->assertStatus(403)
                ->assertJsonPath('error.code', -32003);

            $badMsg = (string) $badRes->json('error.message');
            $this->assertStringContainsString('formato inválido', $badMsg);
            $this->assertNotSame($missingMsg, $badMsg);

            $fresh = $token->fresh();
            $this->assertSame('invalid_header', $fresh->handshake_status);
            $this->assertNull($fresh->last_handshake_repo);
            $this->assertNull($fresh->coupled_at);
        }

        $mismatchRes = $this->mcpCall($plain, $this->dataCallPayload(99), 'org/invasor')
            ->assertStatus(403)
            ->assertJsonPath('error.code', -32003);
        $mismatchMsg = (string) $mismatchRes->json('error.message');
        $this->assertStringContainsString('org/invasor', $mismatchMsg);
        $this->assertNotSame($missingMsg, $mismatchMsg);
        $this->assertStringNotContainsString('formato inválido', $mismatchMsg);
        $this->assertSame('mismatch', $token->fresh()->handshake_status);
        $this->assertSame('org/invasor', $token->fresh()->last_handshake_repo);
        $this->assertNull($token->fresh()->coupled_at);
    }

    public function test_unlinked_project_never_becomes_verified_via_forged_header(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $project = Project::create([
            'user_id' => $user->id,
            'name' => 'Projeto Sem Repo',
            'slug' => 'projeto-sem-repo',
            'repository_slug' => null,
            'repository_url' => null,
        ]);

        [$token, $plain] = ApiToken::issue($user, 'token-sem-repo', project: $project, strictRepoCheck: true);

        $this->mcpCall($plain, $this->dataCallPayload(1), 'org/forjado')->assertOk();

        $fresh = $token->fresh();
        $this->assertNull($fresh->handshake_status);
        $this->assertNull($fresh->last_handshake_repo);
        $this->assertNull($fresh->coupled_at);
        $this->assertNull($project->fresh()->repository_slug);

        $check = $fresh->verifyRepositoryHandshake('org/forjado', autoBindIfEmpty: false);
        $this->assertSame('unlinked', $check['status']);
        $this->assertNull($check['bound_repository']);
        $this->assertFalse($check['blocked']);
        $this->assertNull($token->fresh()->handshake_status);
        $this->assertNull($token->fresh()->coupled_at);
    }

    public function test_discovery_and_handshake_allow_missing_or_malformed_header_but_block_mismatch(): void
    {
        [$token, $plain] = $this->makeBoundProjectToken(strict: true);

        // Estabelece acoplamento válido inicial para verificar preservação de status/coupled_at
        $this->mcpCall($plain, $this->dataCallPayload(1), 'org/repo-protegido')->assertOk();
        $initialCoupledAt = $token->fresh()->coupled_at;
        $this->assertNotNull($initialCoupledAt);

        $discoveryPayloads = [
            ['jsonrpc' => '2.0', 'method' => 'initialize', 'params' => ['protocolVersion' => '2024-11-05', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1.0']], 'id' => 10],
            ['jsonrpc' => '2.0', 'method' => 'tools/list', 'params' => [], 'id' => 11],
            ['jsonrpc' => '2.0', 'method' => 'resources/list', 'params' => [], 'id' => 12],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized', 'params' => []],
            ['jsonrpc' => '2.0', 'method' => 'tools/call', 'params' => ['name' => 'project_couple_check', 'arguments' => ['repository_url' => 'org/repo-protegido']], 'id' => 13],
        ];

        foreach ($discoveryPayloads as $payload) {
            foreach ([null, '   ', 'not-a-repo', '../evil'] as $header) {
                $response = $this->mcpCall($plain, $payload, $header);
                $this->assertContains(
                    $response->getStatusCode(),
                    [200, 204],
                    'Discovery/handshake deve responder 200/204 para header ausente ou malformado.',
                );
            }
        }

        // Status verified e coupled_at permanecem preservados após discovery com header malformado
        $fresh = $token->fresh();
        $this->assertSame('verified', $fresh->handshake_status);
        $this->assertTrue($fresh->coupled_at->equalTo($initialCoupledAt));

        // Mismatch válido em todos os métodos discovery/handshake deve gravar mismatch e bloquear em strict_repo_check
        foreach ($discoveryPayloads as $payload) {
            $this->mcpCall($plain, $payload, 'org/invasor')
                ->assertStatus(403)
                ->assertJsonPath('error.code', -32003);
        }

        $afterMismatch = $token->fresh();
        $this->assertSame('mismatch', $afterMismatch->handshake_status);
        $this->assertSame('org/invasor', $afterMismatch->last_handshake_repo);
        $this->assertTrue($afterMismatch->coupled_at->equalTo($initialCoupledAt));
    }

    public function test_malformed_header_in_non_strict_mode_updates_status_without_blocking_or_losing_coupled_at(): void
    {
        Carbon::setTestNow('2026-12-28 12:00:00');

        try {
            [$token, $plain] = $this->makeBoundProjectToken(strict: false);

            $this->mcpCall($plain, $this->dataCallPayload(1), 'org/repo-protegido')->assertOk();
            $coupledAt = $token->fresh()->coupled_at;
            $this->assertSame('verified', $token->fresh()->handshake_status);
            $this->assertNotNull($coupledAt);

            Carbon::setTestNow('2026-12-28 12:15:00');

            // Não bloqueia HTTP em modo aviso, mas não mantém 'verified' silencioso
            $this->mcpCall($plain, $this->dataCallPayload(2), 'not-a-repo')->assertOk();

            $fresh = $token->fresh();
            $this->assertSame('invalid_header', $fresh->handshake_status);
            $this->assertSame('org/repo-protegido', $fresh->last_handshake_repo);
            $this->assertTrue($fresh->coupled_at->equalTo($coupledAt));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_blocks_query_string_bypass_non_string_jsonrpc_fields_and_duplicate_headers(): void
    {
        Carbon::setTestNow('2026-12-28 12:00:00');

        try {
            [$token, $plain] = $this->makeBoundProjectToken(strict: true);

            // Estabelece acoplamento válido inicial para verificar preservação de coupled_at em strict=true
            $this->mcpCall($plain, $this->dataCallPayload(1), 'org/repo-protegido')->assertOk();
            $coupledAt = $token->fresh()->coupled_at;

            Carbon::setTestNow('2026-12-28 12:20:00');

            // Content-Type não-JSON com ?method=initialize não pode burlar trava em corpo JSON de tools/call
            $this->flushHeaders();
            $body = json_encode($this->dataCallPayload(2), JSON_THROW_ON_ERROR);
            $this->call(
                'POST',
                '/api/mcp?method=initialize',
                [],
                [],
                [],
                [
                    'HTTP_AUTHORIZATION' => "Bearer {$plain}",
                    'CONTENT_TYPE' => 'text/plain',
                ],
                $body,
            )->assertStatus(403)->assertJsonPath('error.code', -32003);

            // method e params.name como array devem resultar em 403 fail-closed (nunca HTTP 500)
            $this->mcpCall($plain, ['jsonrpc' => '2.0', 'method' => ['initialize'], 'id' => 3], null)
                ->assertStatus(403)
                ->assertJsonPath('error.code', -32003);

            $this->mcpCall($plain, ['jsonrpc' => '2.0', 'method' => 'tools/call', 'params' => ['name' => ['memory_stats']], 'id' => 4], null)
                ->assertStatus(403)
                ->assertJsonPath('error.code', -32003);

            // Header X-MCP-Project-Repo duplicado não pode mascarar valor divergente/inválido
            $this->flushHeaders();
            $this->call(
                'POST',
                '/api/mcp',
                [],
                [],
                [],
                [
                    'HTTP_AUTHORIZATION' => "Bearer {$plain}",
                    'HTTP_X_MCP_PROJECT_REPO' => ['org/repo-protegido', 'org/invasor'],
                    'CONTENT_TYPE' => 'application/json',
                ],
                json_encode($this->dataCallPayload(5), JSON_THROW_ON_ERROR),
            )->assertStatus(403)->assertJsonPath('error.code', -32003);

            $fresh = $token->fresh();
            $this->assertSame('invalid_header', $fresh->handshake_status);
            $this->assertSame('org/repo-protegido', $fresh->last_handshake_repo);
            $this->assertTrue($fresh->coupled_at->equalTo($coupledAt));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_normalizes_uppercase_or_empty_bound_repository_slug(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $uppercaseProject = Project::create([
            'user_id' => $user->id,
            'name' => 'Repo Maiusculo',
            'slug' => 'repo-maiusculo',
            'repository_slug' => 'Org/Repo-Maiusculo',
            'repository_url' => 'https://github.com/org/repo-maiusculo',
        ]);

        [$upperToken, $upperPlain] = ApiToken::issue($user, 'token-upper', project: $uppercaseProject, strictRepoCheck: true);

        $this->mcpCall($upperPlain, $this->dataCallPayload(1), 'org/repo-maiusculo')->assertOk();
        $this->assertSame('verified', $upperToken->fresh()->handshake_status);

        $emptyProject = Project::create([
            'user_id' => $user->id,
            'name' => 'Repo Vazio',
            'slug' => 'repo-vazio',
            'repository_slug' => '',
            'repository_url' => null,
        ]);

        [$emptyToken, $emptyPlain] = ApiToken::issue($user, 'token-empty', project: $emptyProject, strictRepoCheck: true);

        $this->mcpCall($emptyPlain, $this->dataCallPayload(2), null)->assertOk();
        $check = $emptyToken->fresh()->verifyRepositoryHandshake('org/qualquer', autoBindIfEmpty: false);
        $this->assertSame('unlinked', $check['status']);
        $this->assertFalse($check['blocked']);
        $this->assertNull($emptyToken->fresh()->coupled_at);
    }
}
