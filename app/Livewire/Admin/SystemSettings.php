<?php

namespace App\Livewire\Admin;

use App\Enums\CurationProtocol;
use App\Models\Setting;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Tela CONFIGURAÇÕES: providers do motor de curadoria e Context7.
 * Segurança: chaves de API são WRITE-ONLY — nunca são carregadas de volta
 * para o formulário nem exibidas; ficam criptografadas em DB (cast encrypted).
 * Painel sobrepõe env; limpar volta ao env. Salvar reinicia os workers
 * (queue:restart) para não rodarem com config velha.
 */
#[Title('Configurações')]
class SystemSettings extends Component
{
    public string $curationProtocol = 'anthropic';

    public string $curationBaseUrl = '';

    public string $curationModel = '';

    public string $curationApiKey = '';

    public string $context7BaseUrl = '';

    public string $context7ApiKey = '';

    /** @var array<string, string> chave do painel => 'painel'|'env'|'nenhuma' */
    public array $sources = [];

    /** Resultado persistente do último teste de conexão, por seção. @var array{type:string,message:string} */
    public array $curationTest = [];

    /** @var array{type:string,message:string} */
    public array $context7Test = [];

    /** Valores efetivos no carregamento — base para detectar alteração (dirty). */
    public string $curationProtocolOriginal = 'anthropic';

    public string $curationBaseUrlOriginal = '';

    public string $curationModelOriginal = '';

    public string $context7BaseUrlOriginal = '';

    public function mount(SettingsService $settings): void
    {
        // Campos NÃO-secretos são pré-preenchidos com o valor efetivo.
        $this->curationProtocol = CurationProtocol::fromSafe((string) config('services.minimax.protocol', 'anthropic'))->value;
        $this->curationBaseUrl = (string) config('services.minimax.base_url');
        $this->curationModel = (string) config('services.minimax.model');
        $this->context7BaseUrl = (string) config('services.context7.base_url');

        // Snapshot para detectar alteração — o botão SALVAR só aparece se algo mudar.
        $this->curationProtocolOriginal = $this->curationProtocol;
        $this->curationBaseUrlOriginal = $this->curationBaseUrl;
        $this->curationModelOriginal = $this->curationModel;
        $this->context7BaseUrlOriginal = $this->context7BaseUrl;

        $this->refreshSources($settings);
    }

    /** Há alteração no motor a salvar? (chave nova digitada ou campo editado) */
    #[Computed]
    public function curationDirty(): bool
    {
        return $this->curationApiKey !== ''
            || $this->curationProtocol !== $this->curationProtocolOriginal
            || $this->curationBaseUrl !== $this->curationBaseUrlOriginal
            || $this->curationModel !== $this->curationModelOriginal;
    }

    public function applyCurationPreset(string $presetId): void
    {
        foreach (CurationProtocol::presets() as $preset) {
            if ($preset['id'] === $presetId) {
                $this->curationProtocol = $preset['protocol'];
                $this->curationBaseUrl = $preset['base_url'];
                $this->curationModel = $preset['model'];
                $this->curationTest = [];
                unset($this->curationDirty);

                return;
            }
        }
    }

    /** Há alteração no Context7 a salvar? */
    #[Computed]
    public function context7Dirty(): bool
    {
        return $this->context7ApiKey !== ''
            || $this->context7BaseUrl !== $this->context7BaseUrlOriginal;
    }

    public function dismissCurationTest(): void
    {
        $this->curationTest = [];
    }

    public function dismissContext7Test(): void
    {
        $this->context7Test = [];
    }

    public function saveCuration(SettingsService $settings): void
    {
        $validProtocols = array_map(static fn (CurationProtocol $p): string => $p->value, CurationProtocol::cases());

        $this->validate([
            'curationProtocol' => ['required', 'string', Rule::in($validProtocols)],
            'curationBaseUrl' => ['required', 'url', 'max:500'],
            'curationModel' => ['required', 'string', 'max:120'],
            'curationApiKey' => ['nullable', 'string', 'max:2000'],
        ]);

        Setting::put('curation.protocol', $this->curationProtocol);
        Setting::put('curation.base_url', $this->curationBaseUrl);
        Setting::put('curation.model', $this->curationModel);

        // Chave: campo vazio = manter como está (write-only).
        if ($this->curationApiKey !== '') {
            Setting::put('curation.api_key', $this->curationApiKey);
        }

        $settings->applyOverrides();
        $this->curationApiKey = '';
        $this->curationProtocolOriginal = $this->curationProtocol;
        $this->curationBaseUrlOriginal = $this->curationBaseUrl;
        $this->curationModelOriginal = $this->curationModel;
        unset($this->curationDirty); // recomputa: volta a "limpo" e esconde o SALVAR
        $this->refreshSources($settings);

        Artisan::call('queue:restart');

        $this->dispatch('show-toast', message: 'Motor de curadoria salvo — workers de fila reiniciados', type: 'sucesso');
    }

    public function saveContext7(SettingsService $settings): void
    {
        $this->validate([
            'context7BaseUrl' => ['required', 'url', 'max:500'],
            'context7ApiKey' => ['nullable', 'string', 'max:2000'],
        ]);

        Setting::put('context7.base_url', $this->context7BaseUrl);

        if ($this->context7ApiKey !== '') {
            Setting::put('context7.api_key', $this->context7ApiKey);
        }

        $settings->applyOverrides();
        $this->context7ApiKey = '';
        $this->context7BaseUrlOriginal = $this->context7BaseUrl;
        unset($this->context7Dirty);
        $this->refreshSources($settings);

        Artisan::call('queue:restart');

        $this->dispatch('show-toast', message: 'Context7 salvo — workers de fila reiniciados', type: 'sucesso');
    }

    public function removeKey(string $panelKey, SettingsService $settings): void
    {
        if (! in_array($panelKey, ['curation.api_key', 'context7.api_key'], true)) {
            return;
        }

        Setting::put($panelKey, null);
        Artisan::call('queue:restart');

        $this->dispatch('show-toast', message: 'Chave removida do painel — o env volta a valer', type: 'aviso');

        // Redireciona para re-bootar a config a partir do env (o override desta
        // request já foi aplicado e não pode ser desfeito em memória).
        $this->redirect(route('admin.settings'), navigate: true);
    }

    public function restoreEnv(SettingsService $settings): void
    {
        foreach (array_keys(SettingsService::OVERRIDES) as $key) {
            Setting::put($key, null);
        }

        Artisan::call('queue:restart');

        $this->dispatch('show-toast', message: 'Painel limpo — todas as configurações voltam ao env', type: 'aviso');

        $this->redirect(route('admin.settings'), navigate: true);
    }

    public function testCuration(): void
    {
        if ($error = $this->unsafeExternalUrlReason($this->curationBaseUrl)) {
            $this->curationTest = ['type' => 'erro', 'message' => $error];

            return;
        }

        $protocol = CurationProtocol::fromSafe($this->curationProtocol);

        // Testa o que está digitado AGORA (antes de salvar); chave vazia usa a efetiva.
        $apiKey = $this->curationApiKey !== '' ? $this->curationApiKey : (string) config('services.minimax.api_key');

        if ($protocol->requiresApiKey() && $apiKey === '') {
            $this->curationTest = ['type' => 'erro', 'message' => 'Nenhuma chave de API para testar — digite acima ou configure no .env.'];

            return;
        }

        try {
            $req = $protocol->buildRequest(
                baseUrl: $this->curationBaseUrl,
                apiKey: $apiKey,
                model: $this->curationModel,
                systemPrompt: null,
                messages: [['role' => 'user', 'content' => 'ping']],
                maxTokens: 16,
                temperature: 0.0,
                jsonMode: false,
            );

            $response = Http::timeout(20)
                ->withHeaders($req['headers'])
                ->post($req['url'], $req['payload']);

            if ($response->successful()) {
                $this->curationTest = ['type' => 'sucesso', 'message' => "Motor OK ({$protocol->shortLabel()}) — {$this->curationModel} respondeu (HTTP {$response->status()})."];
            } elseif ($response->status() === 401 || $response->status() === 403) {
                $this->curationTest = ['type' => 'erro', 'message' => 'Chave inválida ou sem permissão (HTTP '.$response->status().').'];
            } elseif ($response->status() === 429) {
                $this->curationTest = ['type' => 'aviso', 'message' => 'Cota/limite de taxa atingido (HTTP 429) — a chave é válida, mas a janela de uso está cheia. Aguarde o reset.'];
            } else {
                $detail = $response->json('error.message') ?? $response->json('message') ?? '';
                $suffix = is_string($detail) && trim($detail) !== ''
                    ? ' — '.mb_substr(trim($detail), 0, 140)
                    : '';
                $this->curationTest = ['type' => 'erro', 'message' => 'Motor respondeu HTTP '.$response->status().$suffix.'.'];
            }
        } catch (\Throwable $e) {
            $this->curationTest = ['type' => 'erro', 'message' => 'Falha de conexão: '.mb_substr($e->getMessage(), 0, 160)];
        }
    }

    public function testContext7(): void
    {
        if ($error = $this->unsafeExternalUrlReason($this->context7BaseUrl)) {
            $this->context7Test = ['type' => 'erro', 'message' => $error];

            return;
        }

        $apiKey = $this->context7ApiKey !== '' ? $this->context7ApiKey : (string) config('services.context7.api_key');

        try {
            $request = Http::baseUrl($this->context7BaseUrl)->timeout(20);

            if ($apiKey !== '') {
                $request = $request->withToken($apiKey);
            }

            $response = $request->get('/search', ['query' => 'laravel']);

            if ($response->successful()) {
                $modo = $apiKey !== '' ? 'com chave' : 'keyless';
                $this->context7Test = ['type' => 'sucesso', 'message' => "Context7 OK ({$modo}) — HTTP {$response->status()}."];
            } elseif ($response->status() === 429) {
                $this->context7Test = ['type' => 'aviso', 'message' => 'Limite de taxa atingido (HTTP 429) — considere adicionar uma chave para elevar a cota.'];
            } else {
                $this->context7Test = ['type' => 'erro', 'message' => 'Context7 respondeu HTTP '.$response->status().'.'];
            }
        } catch (\Throwable $e) {
            $this->context7Test = ['type' => 'erro', 'message' => 'Falha de conexão: '.mb_substr($e->getMessage(), 0, 160)];
        }
    }

    public function render()
    {
        return view('livewire.admin.system-settings');
    }

    private function refreshSources(SettingsService $settings): void
    {
        foreach (array_keys(SettingsService::OVERRIDES) as $key) {
            $this->sources[$key] = $settings->sourceOf($key);
        }
    }

    private function unsafeExternalUrlReason(string $url): ?string
    {
        $parts = parse_url(trim($url));

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return 'URL inválida para teste de conexão.';
        }

        $scheme = strtolower($parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            return 'Esquema de URL não permitido (use http ou https).';
        }

        $host = strtolower(trim($parts['host'], '[]'));
        $blockedHosts = ['localhost', 'postgres', 'redis', 'host.docker.internal', 'metadata.google.internal'];
        if (in_array($host, $blockedHosts, true) || str_ends_with($host, '.internal') || str_ends_with($host, '.local')) {
            return 'Host interno não permitido para teste externo.';
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return 'Endereços IP privados ou reservados não são permitidos.';
            }

            return null;
        }

        if (! app()->environment('testing')) {
            $resolved = gethostbyname($host);
            if ($resolved !== $host && filter_var($resolved, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return 'O host informado resolve para um IP interno não permitido.';
            }
        }

        return null;
    }
}
