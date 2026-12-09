<?php

namespace Tests\Feature;

use App\Livewire\Admin\SystemSettings;
use App\Models\Setting;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class SystemSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
    }

    public function test_settings_page_requires_auth(): void
    {
        auth()->logout();

        $this->get('/admin/settings')->assertRedirect('/login');
    }

    public function test_settings_page_renders(): void
    {
        $this->get('/admin/settings')
            ->assertOk()
            ->assertSee('Motor de curadoria')
            ->assertSee('Context7');
    }

    public function test_value_is_encrypted_at_rest(): void
    {
        Setting::put('curation.api_key', 'chave-super-secreta');

        $raw = DB::table('settings')->where('key', 'curation.api_key')->value('value');

        $this->assertNotSame('chave-super-secreta', $raw);
        $this->assertStringNotContainsString('chave-super-secreta', $raw);
        $this->assertSame('chave-super-secreta', Setting::get('curation.api_key'));
    }

    public function test_panel_overrides_env_and_clears_back(): void
    {
        $service = new SettingsService;

        $envModel = config('services.minimax.model');

        Setting::put('curation.model', 'Modelo-Painel');
        $service->applyOverrides();

        $this->assertSame('Modelo-Painel', config('services.minimax.model'));
        $this->assertSame('painel', $service->sourceOf('curation.model'));

        Setting::put('curation.model', null);
        $this->assertNull(Setting::find('curation.model'));
        $this->assertSame($envModel !== null && $envModel !== '' ? 'env' : 'nenhuma', $service->sourceOf('curation.model'));
    }

    public function test_save_curation_persists_and_keeps_secret_write_only(): void
    {
        Livewire::test(SystemSettings::class)
            ->set('curationBaseUrl', 'https://api.exemplo.dev/anthropic')
            ->set('curationModel', 'Modelo-X')
            ->set('curationApiKey', 'nova-chave-secreta')
            ->call('saveCuration')
            ->assertSet('curationApiKey', '') // write-only: campo é limpo após salvar
            ->assertDispatched('show-toast');

        $this->assertSame('nova-chave-secreta', Setting::get('curation.api_key'));
        $this->assertSame('Modelo-X', Setting::get('curation.model'));
    }

    public function test_save_context7_persists_independently(): void
    {
        Livewire::test(SystemSettings::class)
            ->set('context7BaseUrl', 'https://context7.com/api/v1')
            ->set('context7ApiKey', 'chave-c7')
            ->call('saveContext7')
            ->assertSet('context7ApiKey', '')
            ->assertDispatched('show-toast');

        $this->assertSame('chave-c7', Setting::get('context7.api_key'));
        $this->assertNull(Setting::find('curation.api_key')); // salvar Context7 não toca no motor
    }

    public function test_empty_secret_field_keeps_existing_key(): void
    {
        Setting::put('curation.api_key', 'chave-existente');

        Livewire::test(SystemSettings::class)
            ->set('curationBaseUrl', 'https://api.exemplo.dev/anthropic')
            ->set('curationModel', 'Modelo-X')
            ->call('saveCuration');

        $this->assertSame('chave-existente', Setting::get('curation.api_key'));
    }

    public function test_secret_is_never_rendered_in_page(): void
    {
        Setting::put('curation.api_key', 'chave-que-nao-pode-vazar');

        $this->get('/admin/settings')
            ->assertOk()
            ->assertDontSee('chave-que-nao-pode-vazar');
    }

    public function test_invalid_url_is_rejected(): void
    {
        Livewire::test(SystemSettings::class)
            ->set('curationBaseUrl', 'nao-e-url')
            ->call('saveCuration')
            ->assertHasErrors(['curationBaseUrl' => 'url']);
    }

    public function test_connection_test_reports_success_and_failure(): void
    {
        Http::fake([
            'api.ok.dev/*' => Http::response(['id' => 'msg'], 200),
            'api.ruim.dev/*' => Http::response(['error' => 'unauthorized'], 401),
            'api.cheia.dev/*' => Http::response(['error' => 'rate limited'], 429),
        ]);

        // Resultado inline persistente (não mais toast efêmero).
        Livewire::test(SystemSettings::class)
            ->set('curationBaseUrl', 'https://api.ok.dev/anthropic')
            ->set('curationApiKey', 'chave-teste')
            ->call('testCuration')
            ->assertSet('curationTest.type', 'sucesso');

        Livewire::test(SystemSettings::class)
            ->set('curationBaseUrl', 'https://api.ruim.dev/anthropic')
            ->set('curationApiKey', 'chave-invalida')
            ->call('testCuration')
            ->assertSet('curationTest.type', 'erro');

        // 429 = chave válida, cota cheia → aviso (não erro).
        Livewire::test(SystemSettings::class)
            ->set('curationBaseUrl', 'https://api.cheia.dev/anthropic')
            ->set('curationApiKey', 'chave-ok')
            ->call('testCuration')
            ->assertSet('curationTest.type', 'aviso');
    }

    public function test_context7_test_works_keyless(): void
    {
        Http::fake([
            'context7.com/*' => Http::response(['results' => []], 200),
        ]);

        Livewire::test(SystemSettings::class)
            ->set('context7BaseUrl', 'https://context7.com/api/v1')
            ->call('testContext7')
            ->assertSet('context7Test.type', 'sucesso');
    }

    public function test_save_button_hidden_until_a_change_is_made(): void
    {
        // Sem alteração, o SALVAR não aparece (evita impressão de "pendência").
        Livewire::test(SystemSettings::class)
            ->assertDontSee('SALVAR MOTOR')
            ->set('curationApiKey', 'nova-chave') // digitar uma chave = alteração
            ->assertSee('SALVAR MOTOR');
    }

    public function test_save_button_disappears_again_after_saving(): void
    {
        Livewire::test(SystemSettings::class)
            ->set('curationBaseUrl', 'https://api.exemplo.dev/anthropic')
            ->set('curationModel', 'Modelo-X')
            ->assertSee('SALVAR MOTOR')
            ->call('saveCuration')
            ->assertDontSee('SALVAR MOTOR'); // limpo de novo após salvar
    }

    public function test_test_result_can_be_dismissed(): void
    {
        Http::fake(['context7.com/*' => Http::response(['results' => []], 200)]);

        Livewire::test(SystemSettings::class)
            ->set('context7BaseUrl', 'https://context7.com/api/v1')
            ->call('testContext7')
            ->assertSet('context7Test.type', 'sucesso')
            ->call('dismissContext7Test')
            ->assertSet('context7Test', []);
    }

    public function test_preset_applies_protocol_base_url_model_and_persists(): void
    {
        Livewire::test(SystemSettings::class)
            ->call('applyCurationPreset', 'openai')
            ->assertSet('curationProtocol', 'openai')
            ->assertSet('curationBaseUrl', 'https://api.openai.com/v1')
            ->assertSet('curationModel', 'gpt-4o-mini')
            ->assertSee('SALVAR MOTOR')
            ->call('saveCuration')
            ->assertHasNoErrors();

        $this->assertSame('openai', Setting::get('curation.protocol'));
        $this->assertSame('openai', config('services.minimax.protocol'));
    }

    public function test_curation_connection_supports_openai_gemini_and_keyless_ollama(): void
    {
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response(['choices' => [['message' => ['content' => 'pong']]]], 200),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent' => Http::response(['candidates' => []], 200),
            'https://ollama.example.dev/api/chat' => Http::response(['message' => ['content' => 'pong']], 200),
        ]);

        Livewire::test(SystemSettings::class)
            ->call('applyCurationPreset', 'openai')
            ->set('curationApiKey', 'sk-openai')
            ->call('testCuration')
            ->assertSet('curationTest.type', 'sucesso');

        Livewire::test(SystemSettings::class)
            ->call('applyCurationPreset', 'gemini')
            ->set('curationApiKey', 'AIza-gemini')
            ->call('testCuration')
            ->assertSet('curationTest.type', 'sucesso');

        config(['services.minimax.api_key' => '']);

        Livewire::test(SystemSettings::class)
            ->set('curationProtocol', 'ollama')
            ->set('curationBaseUrl', 'https://ollama.example.dev')
            ->set('curationModel', 'qwen2.5:14b')
            ->set('curationApiKey', '')
            ->call('testCuration')
            ->assertSet('curationTest.type', 'sucesso');
    }
}
