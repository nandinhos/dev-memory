<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\HarnessScope;
use App\Enums\HarnessType;
use App\Enums\MemoryScope;
use App\Enums\MemoryType;
use App\Enums\SkillScope;
use App\Enums\SkillStatus;
use App\Enums\TokenScope;
use App\Enums\ValidationStatus;
use App\Livewire\Admin\HarnessProfiles;
use App\Livewire\Admin\SystemSettings;
use App\Models\ApiToken;
use App\Models\HarnessProfile;
use App\Models\Memory;
use App\Models\Project;
use App\Models\Skill;
use App\Models\User;
use App\Services\ConfirmationGuard;
use App\Services\HarnessHookGenerator;
use App\Services\HarnessProfileService;
use App\Services\HubBriefingService;
use App\Services\Skills\SkillSearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class Phase2SecurityAndHarnessBundleTest extends TestCase
{
    use RefreshDatabase;

    public function test_sec01_harness_profiles_idor_prevents_viewing_or_deleting_another_users_profile(): void
    {
        $owner = User::factory()->create(['is_admin' => true]);
        $other = User::factory()->create(['is_admin' => true]);

        $profile = app(HarnessProfileService::class)->capture(
            harness: HarnessType::CLAUDE_CODE,
            files: [['path' => '~/.claude/CLAUDE.md', 'content' => 'Privado do Owner']],
            name: 'perfil-privado',
            owner: $owner,
        );

        Livewire::actingAs($other)->test(HarnessProfiles::class)
            ->assertDontSee('perfil-privado')
            ->call('delete', $profile->id);

        $this->assertNotNull(HarnessProfile::find($profile->id));
    }

    public function test_sec02_and_bug02_skill_fetch_blocks_path_traversal_and_resolves_tiers(): void
    {
        $tmpRepo = sys_get_temp_dir().'/skills-repo-'.uniqid();
        File::ensureDirectoryExists($tmpRepo.'/projects/meu-app/skill-projeto');
        File::put($tmpRepo.'/projects/meu-app/skill-projeto/SKILL.md', "# Skill Projeto v1.2.0\n");
        File::put(dirname($tmpRepo).'/.env-fake', 'SECRET=vazou');

        config(['services.skills_repo.path' => $tmpRepo]);

        Skill::create([
            'slug' => 'skill-projeto',
            'name' => 'Skill Projeto',
            'version' => '1.2.0',
            'scope' => SkillScope::PROJECT,
            'projects' => ['meu-app'],
            'status' => SkillStatus::PUBLISHED,
            'manifest' => ['title' => 'Skill Projeto', 'description' => 'Desc'],
        ]);

        /** @var SkillSearchService $service */
        $service = app(SkillSearchService::class);

        $this->assertNull($service->fetch('../../.env-fake'));
        $this->assertNull($service->fetch('../etc/passwd'));

        $found = $service->fetch('skill-projeto', '1.2.0');
        $this->assertNotNull($found);
        $this->assertSame('1.2.0', $found['version']);
        $this->assertStringContainsString('Skill Projeto v1.2.0', $found['content']);

        $this->assertNull($service->fetch('skill-projeto', '9.9.9'));

        File::deleteDirectory($tmpRepo);
        @unlink(dirname($tmpRepo).'/.env-fake');
    }

    public function test_sec03_confirmation_guard_is_bound_to_actor(): void
    {
        $guard = app(ConfirmationGuard::class);
        $challenge = $guard->challenge('memory_delete', 'mem-1', ['title' => 'X'], 'token-a');

        $this->assertFalse($guard->consume('memory_delete', 'mem-1', $challenge['confirmation_token'], 'token-b'));
        $this->assertTrue($guard->consume('memory_delete', 'mem-1', $challenge['confirmation_token'], 'token-a'));
    }

    public function test_sec04_system_settings_blocks_ssrf_urls(): void
    {
        Http::fake();
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        Livewire::test(SystemSettings::class)
            ->set('curationBaseUrl', 'http://169.254.169.254/latest/meta-data')
            ->set('curationApiKey', 'sk-test')
            ->call('testCuration')
            ->assertSet('curationTest.type', 'erro');

        Livewire::test(SystemSettings::class)
            ->set('context7BaseUrl', 'http://127.0.0.1:6379')
            ->call('testContext7')
            ->assertSet('context7Test.type', 'erro');

        Http::assertNothingSent();
    }

    public function test_bug01_preflight_hook_prints_real_hub_briefing_output(): void
    {
        foreach (['bash', 'jq'] as $bin) {
            if (trim((string) shell_exec("command -v {$bin} 2>/dev/null")) === '') {
                $this->markTestSkipped("Requer {$bin} disponível.");
            }
        }

        Memory::factory()->create([
            'title' => 'Erro real detectado pelo briefing',
            'type' => MemoryType::ERROR,
            'stack' => 'Laravel',
            'scope' => MemoryScope::GLOBAL,
            'validation_status' => ValidationStatus::VALIDATED,
        ]);

        $briefing = app(HubBriefingService::class)->briefing('Laravel', 'Autenticação');
        $this->assertArrayHasKey('total_memories', $briefing);
        $this->assertGreaterThan(0, $briefing['total_memories']);

        $mcpEnvelope = json_encode([
            'result' => [
                'content' => [
                    ['type' => 'text', 'text' => json_encode($briefing)],
                ],
            ],
        ]);

        $script = app(HarnessHookGenerator::class)->generatePreflightHookScript(
            HarnessType::ANTIGRAVITY,
            'http://127.0.0.1:1/never-called',
            'token-teste',
        );

        $bashFile = tempnam(sys_get_temp_dir(), 'preflight-real-');
        $curlStub = "curl() {\n  printf '%s' ".escapeshellarg((string) $mcpEnvelope)."\n}\nexport -f curl\n";
        file_put_contents($bashFile, $curlStub.$script);

        $process = new Process(['bash', $bashFile, 'Implementar auth']);
        $process->setTimeout(10);
        $process->run();
        @unlink($bashFile);

        $output = $process->getOutput();
        $this->assertStringContainsString('[DEV-MEMORY GUARD]', $output);
        $this->assertStringContainsString('Erro real detectado pelo briefing', $output);
    }

    public function test_bug03_hub_briefing_exposes_global_skills_for_project_and_personal_tokens(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $project = Project::create(['user_id' => $user->id, 'name' => 'App X', 'slug' => 'app-x']);

        Skill::create([
            'slug' => 'laravel-global',
            'name' => 'Laravel Global',
            'version' => '1.0.0',
            'scope' => SkillScope::GLOBAL,
            'status' => SkillStatus::PUBLISHED,
            'manifest' => ['activation' => ['technologies' => ['Laravel']]],
        ]);

        $projectBriefing = app(HubBriefingService::class)->briefing('Laravel', null, $project->id, null);
        $personalBriefing = app(HubBriefingService::class)->briefing('Laravel', null, null, $user->id);

        $this->assertCount(1, $projectBriefing['skills']);
        $this->assertCount(1, $personalBriefing['skills']);
    }

    public function test_per01_authenticate_mcp_token_debounces_last_used_at_updates(): void
    {
        [$token, $plain] = ApiToken::issue(User::factory()->create(), 'debounce-test');
        $this->assertNull($token->last_used_at);

        $this->withHeaders(['Authorization' => "Bearer {$plain}"])
            ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'method' => 'initialize', 'id' => 1])
            ->assertOk();

        $firstUsedAt = $token->fresh()->last_used_at;
        $this->assertNotNull($firstUsedAt);

        $this->travel(20)->seconds();
        $this->withHeaders(['Authorization' => "Bearer {$plain}"])
            ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'method' => 'initialize', 'id' => 2])
            ->assertOk();

        $this->assertSame($firstUsedAt->timestamp, $token->fresh()->last_used_at->timestamp);

        $this->travel(50)->seconds();
        $this->withHeaders(['Authorization' => "Bearer {$plain}"])
            ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'method' => 'initialize', 'id' => 3])
            ->assertOk();

        $this->assertGreaterThan($firstUsedAt->timestamp, $token->fresh()->last_used_at->timestamp);
    }

    public function test_phase3_layered_harness_export_and_import_bundle_over_mcp_and_ui(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        [$token, $plain] = ApiToken::issue($admin, 'meu-repo', scope: TokenScope::PROJECT);

        // Captura híbrida via MCP (camada máquina + camada projeto)
        $captureRes = $this->withHeaders(['Authorization' => "Bearer {$plain}"])
            ->postJson('/api/mcp', [
                'jsonrpc' => '2.0',
                'method' => 'tools/call',
                'params' => [
                    'name' => 'harness_capture',
                    'arguments' => [
                        'harness' => 'antigravity',
                        'name' => 'stack-completa',
                        'files' => [
                            ['path' => '~/.gemini/config/AGENTS.md', 'content' => '# Global'],
                            ['path' => 'AGENTS.md', 'content' => '# Repo'],
                        ],
                    ],
                ],
                'id' => 1,
            ])->assertOk();

        $captured = json_decode($captureRes->json('result.content.0.text'), true);
        $this->assertSame('hybrid', $captured['scope']);

        // Provisionamento filtrado apenas pela camada 'machine'
        $provRes = $this->withHeaders(['Authorization' => "Bearer {$plain}"])
            ->postJson('/api/mcp', [
                'jsonrpc' => '2.0',
                'method' => 'tools/call',
                'params' => [
                    'name' => 'harness_provision',
                    'arguments' => ['harness' => 'antigravity', 'name' => 'stack-completa', 'layer' => 'machine'],
                ],
                'id' => 2,
            ])->assertOk();

        $plan = json_decode($provRes->json('result.content.0.text'), true);
        $this->assertCount(1, $plan['steps']);
        $this->assertSame('~/.gemini/config/AGENTS.md', $plan['steps'][0]['path']);

        // Export bundle via MCP + download HTTP
        $exportRes = $this->withHeaders(['Authorization' => "Bearer {$plain}"])
            ->postJson('/api/mcp', [
                'jsonrpc' => '2.0',
                'method' => 'tools/call',
                'params' => [
                    'name' => 'harness_export_bundle',
                    'arguments' => ['harness' => 'antigravity', 'name' => 'stack-completa'],
                ],
                'id' => 3,
            ])->assertOk();

        $bundle = json_decode($exportRes->json('result.content.0.text'), true);
        $this->assertSame(HarnessProfileService::BUNDLE_SCHEMA, $bundle['schema']);
        $this->assertSame(1, $bundle['layers']['machine_files_count']);
        $this->assertSame(1, $bundle['layers']['project_files_count']);

        $this->actingAs($admin)
            ->get('/install/harness/antigravity/stack-completa/bundle')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json; charset=utf-8');

        // Rejeita bundle com checksum adulterado
        $tampered = $bundle;
        $tampered['files'][0]['content'] = '# Adulterado';
        $tamperRes = $this->withHeaders(['Authorization' => "Bearer {$plain}"])
            ->postJson('/api/mcp', [
                'jsonrpc' => '2.0',
                'method' => 'tools/call',
                'params' => [
                    'name' => 'harness_import_bundle',
                    'arguments' => ['bundle' => $tampered, 'name' => 'adulterado'],
                ],
                'id' => 4,
            ])->assertOk();

        $tamperPayload = json_decode($tamperRes->json('result.content.0.text'), true);
        $this->assertArrayHasKey('error', $tamperPayload);

        // Importa bundle válido via UI Livewire com novo nome
        Livewire::actingAs($admin)->test(HarnessProfiles::class)
            ->set('bundleJson', json_encode($bundle))
            ->set('importName', 'copia-portatil')
            ->call('importBundle')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('harness_profiles', [
            'user_id' => $admin->id,
            'harness' => 'antigravity',
            'name' => 'copia-portatil',
            'scope' => HarnessScope::HYBRID->value,
        ]);
    }
}
