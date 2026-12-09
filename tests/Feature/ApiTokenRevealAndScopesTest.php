<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\KnowledgeEdgeOrigin;
use App\Enums\KnowledgeEdgeStatus;
use App\Enums\KnowledgeRelationType;
use App\Enums\MemoryScope;
use App\Enums\MemoryType;
use App\Enums\TokenScope;
use App\Enums\ValidationStatus;
use App\Livewire\Admin\ApiTokens;
use App\Mcp\MemoryMcpServer;
use App\Models\ApiToken;
use App\Models\Memory;
use App\Models\User;
use App\Services\KnowledgeGraph\KnowledgeGraphProjector;
use App\Services\KnowledgeGraph\KnowledgeGraphQueryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class ApiTokenRevealAndScopesTest extends TestCase
{
    use RefreshDatabase;

    private function rpc(string $token, string $tool, array $arguments = []): array
    {
        $response = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson('/api/mcp', [
                'jsonrpc' => '2.0',
                'method' => 'tools/call',
                'params' => ['name' => $tool, 'arguments' => $arguments],
                'id' => 1,
            ]);

        return json_decode($response->json('result.content.0.text'), true);
    }

    public function test_issued_token_persists_encrypted_token_and_can_be_revealed_and_hidden(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $component = Livewire::actingAs($admin)->test(ApiTokens::class)
            ->set('name', 'token-revelavel')
            ->set('scope', 'project')
            ->call('create');

        $plain = $component->get('plaintext');
        $this->assertNotNull($plain);

        $token = ApiToken::where('user_id', $admin->id)->firstOrFail();

        $rawEncrypted = DB::table('api_tokens')->where('id', $token->id)->value('encrypted_token');
        $this->assertNotSame($plain, $rawEncrypted);
        $this->assertSame($plain, $token->encrypted_token);
        $this->assertSame(hash('sha256', $plain), $token->token_hash);

        // Oculta e revela sob demanda
        $component->call('toggleReveal', $token->id)
            ->assertSet("revealedTokens.{$token->id}", null);

        $component->call('toggleReveal', $token->id)
            ->assertSet("revealedTokens.{$token->id}", $plain);

        $this->assertSame($plain, $component->instance()->getPlaintext($token->id));
    }

    public function test_user_cannot_reveal_or_rotate_another_users_token(): void
    {
        $owner = User::factory()->create(['is_admin' => true]);
        $other = User::factory()->create(['is_admin' => true]);

        [$token, $plain] = ApiToken::issue($owner, 'segredo-do-dono');

        $component = Livewire::actingAs($other)->test(ApiTokens::class)
            ->call('toggleReveal', $token->id)
            ->call('rotate', $token->id);

        $this->assertArrayNotHasKey($token->id, $component->get('revealedTokens'));
        $this->assertNull($component->instance()->getPlaintext($token->id));
        $this->assertSame($plain, $token->fresh()->encrypted_token);
    }

    public function test_legacy_token_without_encrypted_token_can_be_rotated(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        [$token, $oldPlain] = ApiToken::issue($admin, 'legado');

        DB::table('api_tokens')->where('id', $token->id)->update(['encrypted_token' => null]);
        $token->refresh();

        $this->assertFalse($token->canReveal());
        $this->assertStringContainsString('token legado', $token->maskedPreview());

        $component = Livewire::actingAs($admin)->test(ApiTokens::class)
            ->call('toggleReveal', $token->id);

        $this->assertArrayNotHasKey($token->id, $component->get('revealedTokens'));

        $component->call('rotate', $token->id);

        $token->refresh();
        $this->assertTrue($token->canReveal());
        $this->assertNotSame($oldPlain, $token->encrypted_token);
        $this->assertSame($token->encrypted_token, $component->get('revealedTokens')[$token->id]);
    }

    public function test_non_admin_cannot_issue_global_token(): void
    {
        $user = User::factory()->create(['is_admin' => false]);

        Livewire::actingAs($user)->test(ApiTokens::class)
            ->set('name', 'tentativa-global')
            ->set('scope', 'global')
            ->call('create')
            ->assertHasErrors(['scope']);

        $this->assertSame(0, ApiToken::where('user_id', $user->id)->count());
    }

    public function test_personal_token_isolates_memories_and_preserves_global_graph_links(): void
    {
        Queue::fake();

        $alice = User::factory()->create(['is_admin' => false]);
        $bob = User::factory()->create(['is_admin' => false]);

        [$alicePersonal, $alicePlain] = ApiToken::issue($alice, 'alice-pessoal', scope: TokenScope::PERSONAL);
        [$bobProject] = ApiToken::issue($bob, 'bob-projeto', scope: TokenScope::PROJECT);

        $this->assertNull($alicePersonal->project_id);
        $this->assertSame(TokenScope::PERSONAL, $alicePersonal->effectiveScope());

        $aliceMem = Memory::factory()->create([
            'title' => 'Nota Pessoal Alice',
            'scope' => MemoryScope::PERSONAL,
            'user_id' => $alice->id,
            'project_id' => null,
            'validation_status' => ValidationStatus::VALIDATED,
        ]);

        $bobPersonalMem = Memory::factory()->create([
            'title' => 'Nota Pessoal Bob',
            'scope' => MemoryScope::PERSONAL,
            'user_id' => $bob->id,
            'project_id' => null,
            'validation_status' => ValidationStatus::VALIDATED,
        ]);

        $bobProjMem = Memory::factory()->create([
            'title' => 'Segredo Projeto Bob',
            'scope' => MemoryScope::PROJECT,
            'project_id' => $bobProject->project_id,
            'validation_status' => ValidationStatus::VALIDATED,
        ]);

        $globalMem = Memory::factory()->create([
            'title' => 'Padrão Global Compartilhado',
            'scope' => MemoryScope::GLOBAL,
            'project_id' => null,
            'validation_status' => ValidationStatus::VALIDATED,
        ]);

        // Listagem MCP via token pessoal enxerga apenas pessoal(Alice) + global
        $list = $this->rpc($alicePlain, 'memory_list');
        $ids = collect($list['memories'])->pluck('id')->all();

        $this->assertContains($aliceMem->id, $ids);
        $this->assertContains($globalMem->id, $ids);
        $this->assertNotContains($bobPersonalMem->id, $ids);
        $this->assertNotContains($bobProjMem->id, $ids);

        // Criação via token pessoal assume escopo personal automaticamente
        $created = $this->rpc($alicePlain, 'memory_create', [
            'title' => 'Minha Dica WSL',
            'description' => 'Configurar Docker socket',
            'type' => MemoryType::LESSON->value,
        ]);

        $this->assertTrue($created['success']);
        $createdModel = Memory::findOrFail($created['id']);
        $this->assertSame(MemoryScope::PERSONAL, $createdModel->scope);
        $this->assertSame($alice->id, $createdModel->user_id);
        $this->assertNull($createdModel->project_id);

        // Token pessoal não pode criar memória com escopo project nem global
        $denied = $this->rpc($alicePlain, 'memory_create', [
            'title' => 'Tentativa Projeto',
            'description' => 'Bloqueado',
            'type' => MemoryType::LESSON->value,
            'scope' => MemoryScope::PROJECT->value,
        ]);
        $this->assertArrayHasKey('error', $denied);

        // Grafo causal: memória pessoal navega para memória global, mas global não vaza pessoal
        $projector = app(KnowledgeGraphProjector::class);
        $aliceNode = $projector->projectMemory($aliceMem);
        $globalNode = $projector->projectMemory($globalMem);
        $bobNode = $projector->projectMemory($bobPersonalMem);

        $projector->connect($aliceNode, $globalNode, KnowledgeRelationType::SUPPORTS, KnowledgeEdgeStatus::VALIDATED, KnowledgeEdgeOrigin::HUMAN, 1.0);
        $projector->connect($globalNode, $bobNode, KnowledgeRelationType::SUPPORTS, KnowledgeEdgeStatus::VALIDATED, KnowledgeEdgeOrigin::HUMAN, 1.0);

        $graphService = app(KnowledgeGraphQueryService::class);
        $fromAlice = collect($graphService->relatedTo($aliceMem, depth: 2))->pluck('memory.id')->all();
        $fromGlobal = collect($graphService->relatedTo($globalMem, depth: 2))->pluck('memory.id')->all();

        $this->assertContains($globalMem->id, $fromAlice);
        $this->assertNotContains($bobPersonalMem->id, $fromAlice);
        $this->assertEmpty($fromGlobal);
    }

    public function test_admin_tokens_page_renders_all_mcp_tools_catalog_and_filters(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $catalog = app(MemoryMcpServer::class)->toolCatalog();

        $this->assertGreaterThanOrEqual(22, count($catalog));

        $component = Livewire::actingAs($admin)->test(ApiTokens::class);

        foreach ($catalog as $tool) {
            $component->assertSee($tool['name']);
        }

        $component->set('toolSearch', 'hub_briefing')
            ->assertSee('hub_briefing')
            ->assertDontSee('skill_scopes');
    }

    public function test_rotating_expired_token_clears_expiration_and_preserves_future_expiration(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        [$expiredToken, $expiredPlain] = ApiToken::issue(
            user: $admin,
            name: 'token-expirado',
            expiresAt: now()->subDays(5),
        );

        $this->assertTrue($expiredToken->isExpired());

        $this->withHeaders(['Authorization' => "Bearer {$expiredPlain}"])
            ->postJson('/api/mcp', [
                'jsonrpc' => '2.0',
                'method' => 'tools/call',
                'params' => ['name' => 'memory_stats', 'arguments' => []],
                'id' => 1,
            ])
            ->assertStatus(401)
            ->assertJsonPath('error.message', 'Token de API expirado');

        $newPlain = $expiredToken->rotate();
        $expiredToken->refresh();

        $this->assertNull($expiredToken->expires_at);
        $this->assertFalse($expiredToken->isExpired());
        $this->assertTrue($expiredToken->canReveal());

        $this->withHeaders(['Authorization' => "Bearer {$newPlain}"])
            ->postJson('/api/mcp', [
                'jsonrpc' => '2.0',
                'method' => 'tools/call',
                'params' => ['name' => 'memory_stats', 'arguments' => []],
                'id' => 2,
            ])
            ->assertStatus(200)
            ->assertJsonMissingPath('error');

        $future = now()->addDays(30)->startOfSecond();
        [$futureToken] = ApiToken::issue(
            user: $admin,
            name: 'token-futuro',
            expiresAt: $future,
        );

        $futureToken->rotate();
        $futureToken->refresh();

        $this->assertNotNull($futureToken->expires_at);
        $this->assertTrue($futureToken->expires_at->equalTo($future));
    }
}
