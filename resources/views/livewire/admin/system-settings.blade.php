<div class="animate-fade-in-up">
    <p class="text-sm text-gray-600 font-mono mb-6">Providers, chaves de API e conexões do hub. Painel sobrepõe o <code class="bg-black/5 px-1">.env</code>; limpar volta ao env.</p>

    @php
        $badge = function (string $source) {
            return match ($source) {
                'painel' => ['bg-neo-teal', 'PAINEL'],
                'env' => ['bg-neo-yellow', 'ENV'],
                default => ['bg-neo-magenta text-white', 'NÃO CONFIGURADA'],
            };
        };
        // Cor + ícone do box de resultado do teste de conexão.
        $testBox = function (array $t) {
            return match ($t['type'] ?? '') {
                'sucesso' => ['bg-neo-teal', '&#10003;'],
                'aviso' => ['bg-neo-yellow', '&#9888;'],
                default => ['bg-neo-magenta text-white', '&#10007;'],
            };
        };
    @endphp

    {{-- ===================== MOTOR DE CURADORIA ===================== --}}
    @php
        $activeProtocol = \App\Enums\CurationProtocol::fromSafe($curationProtocol);
        $resolvedEndpointPreview = $curationBaseUrl !== ''
            ? $activeProtocol->resolveEndpoint($curationBaseUrl, $curationModel !== '' ? $curationModel : '{modelo}')
            : '';
    @endphp
    <form wire:submit="saveCuration" class="bg-neo-white neo-border shadow-neo p-6 mb-6">
        <div class="flex flex-wrap items-center justify-between gap-2 mb-1">
            <h2 class="font-heading text-lg m-0">Motor de curadoria</h2>
            <div class="flex flex-wrap gap-2">
                <span class="{{ $activeProtocol->badgeClass() }} border-2 border-black px-2 py-0.5 text-[10px] font-black uppercase">PROTOCOLO: {{ strtoupper($activeProtocol->shortLabel()) }}</span>
                @php [$cor, $txt] = $badge($sources['curation.api_key'] ?? 'nenhuma'); @endphp
                <span class="{{ $cor }} border-2 border-black px-2 py-0.5 text-[10px] font-black uppercase">CHAVE: {{ $txt }}</span>
            </div>
        </div>
        <p class="text-xs font-mono text-gray-500 mb-4">Conecte provedores via Anthropic Messages, OpenAI Compatible (OpenAI, OpenRouter, Groq, DeepSeek, vLLM), Google Gemini Native ou Ollama. É quem transforma capturas em memórias curadas.</p>

        {{-- Presets rápidos de provedores (1 clique) --}}
        <div class="mb-4">
            <span class="block text-[10px] font-mono font-bold uppercase tracking-wider text-gray-500 mb-2">PRESETS RÁPIDOS (PREENCHE PROTOCOLO, BASE URL E MODELO)</span>
            <div class="flex flex-wrap gap-1.5">
                @foreach (\App\Enums\CurationProtocol::presets() as $preset)
                    @php
                        $isCurrentPreset = $curationProtocol === $preset['protocol']
                            && rtrim(trim($curationBaseUrl), '/') === rtrim($preset['base_url'], '/');
                    @endphp
                    <button type="button"
                            wire:click="applyCurationPreset('{{ $preset['id'] }}')"
                            class="px-2.5 py-1 text-[11px] font-mono font-bold border-2 border-black cursor-pointer transition-colors {{ $isCurrentPreset ? 'bg-black text-neo-green shadow-neo-sm' : 'bg-neo-bg text-black hover:bg-neo-yellow' }}">
                        {{ $preset['label'] }}
                    </button>
                @endforeach
            </div>
        </div>

        <div class="grid md:grid-cols-3 gap-4">
            <div>
                <label class="block text-xs font-mono font-bold uppercase tracking-wider mb-1.5" for="curation-protocol">PROTOCOLO DA API</label>
                <select id="curation-protocol"
                        wire:model.live="curationProtocol"
                        class="w-full bg-neo-white neo-border-sm px-3 py-2 font-mono text-sm focus:outline-none focus:bg-neo-yellow/20">
                    @foreach (\App\Enums\CurationProtocol::cases() as $proto)
                        <option value="{{ $proto->value }}">{{ $proto->label() }}</option>
                    @endforeach
                </select>
                @error('curationProtocol')
                    <p class="text-xs font-mono text-neo-magenta font-bold mt-1">{{ $message }}</p>
                @enderror
            </div>
            <x-neo.input rotulo="BASE URL" wire:model.live.debounce.400ms="curationBaseUrl" placeholder="https://api.openai.com/v1" :erro="$errors->first('curationBaseUrl')" />
            <x-neo.input rotulo="MODELO" wire:model.live.debounce.400ms="curationModel" placeholder="gpt-4o-mini" :erro="$errors->first('curationModel')" />
        </div>

        @if ($resolvedEndpointPreview !== '')
            <div class="mt-3 bg-neo-bg neo-border-sm px-3 py-2 text-[11px] font-mono text-gray-700 flex flex-wrap items-center justify-between gap-2">
                <span class="break-all"><strong class="text-black">POST</strong> {{ $resolvedEndpointPreview }}</span>
                <span class="text-gray-500">{{ $activeProtocol->authHint() }}</span>
            </div>
        @endif

        <div class="mt-4">
            <x-neo.input tipo="password"
                rotulo="{{ $activeProtocol->requiresApiKey() ? 'CHAVE DE API (write-only — nunca é re-exibida)' : 'CHAVE DE API (opcional para Ollama — write-only)' }}"
                wire:model.live.debounce.400ms="curationApiKey"
                placeholder="{{ ($sources['curation.api_key'] ?? '') === 'nenhuma' ? ($activeProtocol->requiresApiKey() ? 'cole a chave do provider' : 'opcional — deixe vazio para Ollama sem autenticação') : '•••••••• configurada — preencha só para substituir' }}"
                :erro="$errors->first('curationApiKey')" autocomplete="off" />
        </div>

        <div class="flex flex-wrap gap-2 mt-4">
            @if ($this->curationDirty)
                <x-neo.button tipo="submit" variante="sucesso" tamanho="sm" wire:loading.attr="disabled" wire:target="saveCuration">
                    <span wire:loading.remove wire:target="saveCuration">SALVAR MOTOR</span>
                    <span wire:loading wire:target="saveCuration">SALVANDO…</span>
                </x-neo.button>
            @endif
            <x-neo.button variante="contorno" tamanho="sm" tipo="button" wire:click="testCuration" wire:loading.attr="disabled" wire:target="testCuration">
                <span wire:loading.remove wire:target="testCuration">TESTAR CONEXÃO</span>
                <span wire:loading wire:target="testCuration">TESTANDO…</span>
            </x-neo.button>
            @if (($sources['curation.api_key'] ?? '') === 'painel')
                <x-neo.button variante="destrutivo" tamanho="sm" tipo="button" wire:click="removeKey('curation.api_key')"
                    wire:confirm="Remover a chave do painel? O env volta a valer.">REMOVER CHAVE DO PAINEL</x-neo.button>
            @endif
        </div>

        @if ($curationTest !== [])
            @php [$boxCor, $boxIco] = $testBox($curationTest); @endphp
            <div class="mt-3 {{ $boxCor }} neo-border-sm px-3 py-2 text-xs font-mono font-bold flex items-start gap-2"
                wire:key="curation-test-{{ crc32($curationTest['message']) }}"
                x-data x-init="setTimeout(() => $wire.dismissCurationTest(), 7000)">
                <span class="shrink-0">{!! $boxIco !!}</span>
                <span class="flex-1">{{ $curationTest['message'] }}</span>
                <button type="button" wire:click="dismissCurationTest" class="shrink-0 font-black text-base leading-none hover:opacity-60" aria-label="Fechar">&times;</button>
            </div>
        @endif
    </form>

    {{-- ===================== CONTEXT7 ===================== --}}
    <form wire:submit="saveContext7" class="bg-neo-white neo-border shadow-neo p-6 mb-6">
        <div class="flex flex-wrap items-center justify-between gap-2 mb-1">
            <h2 class="font-heading text-lg m-0">Context7 — validação documental</h2>
            <div class="flex gap-2">
                @php [$cor7, $txt7] = $badge($sources['context7.api_key'] ?? 'nenhuma'); @endphp
                <span class="{{ $cor7 }} border-2 border-black px-2 py-0.5 text-[10px] font-black uppercase">CHAVE: {{ $txt7 }}</span>
            </div>
        </div>
        <p class="text-xs font-mono text-gray-500 mb-4">Valida memórias contra a documentação oficial. <strong>Funciona sem chave</strong> (keyless) — a chave só aumenta os limites de uso. Gere a sua em <a href="https://context7.com/dashboard" target="_blank" rel="noopener noreferrer" class="text-neo-magenta underline">context7.com/dashboard</a>.</p>

        <div class="grid md:grid-cols-2 gap-4">
            <x-neo.input rotulo="BASE URL" wire:model.live.debounce.400ms="context7BaseUrl" placeholder="https://context7.com/api/v1" :erro="$errors->first('context7BaseUrl')" />
            <x-neo.input tipo="password" rotulo="CHAVE DE API (opcional, write-only)" wire:model.live.debounce.400ms="context7ApiKey"
                placeholder="{{ ($sources['context7.api_key'] ?? '') === 'nenhuma' ? 'vazio = modo keyless' : '•••••••• configurada — preencha só para substituir' }}"
                :erro="$errors->first('context7ApiKey')" autocomplete="off" />
        </div>

        <div class="flex flex-wrap gap-2 mt-4">
            @if ($this->context7Dirty)
                <x-neo.button tipo="submit" variante="sucesso" tamanho="sm" wire:loading.attr="disabled" wire:target="saveContext7">
                    <span wire:loading.remove wire:target="saveContext7">SALVAR CONTEXT7</span>
                    <span wire:loading wire:target="saveContext7">SALVANDO…</span>
                </x-neo.button>
            @endif
            <x-neo.button variante="contorno" tamanho="sm" tipo="button" wire:click="testContext7" wire:loading.attr="disabled" wire:target="testContext7">
                <span wire:loading.remove wire:target="testContext7">TESTAR CONEXÃO</span>
                <span wire:loading wire:target="testContext7">TESTANDO…</span>
            </x-neo.button>
            @if (($sources['context7.api_key'] ?? '') === 'painel')
                <x-neo.button variante="destrutivo" tamanho="sm" tipo="button" wire:click="removeKey('context7.api_key')"
                    wire:confirm="Remover a chave do painel? O env volta a valer.">REMOVER CHAVE DO PAINEL</x-neo.button>
            @endif
        </div>

        @if ($context7Test !== [])
            @php [$boxCor7, $boxIco7] = $testBox($context7Test); @endphp
            <div class="mt-3 {{ $boxCor7 }} neo-border-sm px-3 py-2 text-xs font-mono font-bold flex items-start gap-2"
                wire:key="context7-test-{{ crc32($context7Test['message']) }}"
                x-data x-init="setTimeout(() => $wire.dismissContext7Test(), 7000)">
                <span class="shrink-0">{!! $boxIco7 !!}</span>
                <span class="flex-1">{{ $context7Test['message'] }}</span>
                <button type="button" wire:click="dismissContext7Test" class="shrink-0 font-black text-base leading-none hover:opacity-60" aria-label="Fechar">&times;</button>
            </div>
        @endif
    </form>

    {{-- ===================== RODAPÉ: RESET GLOBAL ===================== --}}
    <div class="flex flex-wrap gap-3 mb-6">
        <x-neo.button variante="contorno" tamanho="md" tipo="button" wire:click="restoreEnv"
            wire:confirm="Limpar TODAS as configurações do painel? Tudo volta a valer pelo .env.">RESTAURAR ENV (TUDO)</x-neo.button>
    </div>

    {{-- ===================== COMO A SEGURANÇA FUNCIONA ===================== --}}
    <div class="bg-neo-white neo-border shadow-neo p-6 mb-6">
        <h2 class="font-heading text-lg m-0 mb-3">Como as chaves são protegidas</h2>
        <ul class="space-y-2 text-sm font-mono">
            <li class="flex gap-2"><span class="text-neo-green font-black">&#10003;</span><span><strong>Criptografia at-rest</strong> — toda chave salva aqui é criptografada com a <code class="bg-black/5 px-1">APP_KEY</code> antes de tocar o banco (cast <code class="bg-black/5 px-1">encrypted</code>).</span></li>
            <li class="flex gap-2"><span class="text-neo-green font-black">&#10003;</span><span><strong>Write-only</strong> — a chave nunca é re-exibida nem devolvida ao navegador; só o status (painel/env) aparece.</span></li>
            <li class="flex gap-2"><span class="text-neo-green font-black">&#10003;</span><span><strong>Painel sobrepõe env</strong> — sem valor no painel, o <code class="bg-black/5 px-1">.env</code> da VPS continua valendo; remover a chave volta ao env na hora.</span></li>
            <li class="flex gap-2"><span class="text-neo-green font-black">&#10003;</span><span><strong>Workers sincronizados</strong> — salvar dispara <code class="bg-black/5 px-1">queue:restart</code> automaticamente; a fila nunca roda com chave antiga.</span></li>
        </ul>
    </div>

    {{-- ===================== ONBOARDING MCP ===================== --}}
    <div class="bg-neo-white neo-border shadow-neo p-6">
        <h2 class="font-heading text-lg m-0 mb-3">Conectar um projeto ao hub (MCP)</h2>
        <ol class="space-y-2 text-sm font-mono list-none">
            <li class="flex gap-2"><span class="bg-black text-white px-1.5 font-black">1</span><span>Gere um token em <a href="{{ route('admin.tokens') }}" wire:navigate class="text-neo-magenta underline font-bold">TOKENS MCP</a> — ele é exibido <strong>uma única vez</strong> (só o hash fica no banco).</span></li>
            <li class="flex gap-2"><span class="bg-black text-white px-1.5 font-black">2</span><span>Na máquina cliente, guarde-o fora do repositório: <code class="bg-black/5 px-1">read -rsp "token: " T && printf '%s' "$T" > ~/.dev-memory-token && chmod 600 ~/.dev-memory-token</code></span></li>
            <li class="flex gap-2"><span class="bg-black text-white px-1.5 font-black">3</span><span>Exporte no shell: <code class="bg-black/5 px-1">export DEV_MEMORY_TOKEN="$(cat ~/.dev-memory-token)"</code> e referencie <code class="bg-black/5 px-1">${{ '{' }}DEV_MEMORY_TOKEN{{ '}' }}</code> no <code class="bg-black/5 px-1">.mcp.json</code> — o arquivo fica versionável sem segredo.</span></li>
            <li class="flex gap-2"><span class="bg-black text-white px-1.5 font-black">4</span><span>Reinicie o cliente (Claude Code carrega MCP no start) e valide com <code class="bg-black/5 px-1">tools/list</code>.</span></li>
        </ol>
        <p class="text-xs font-mono text-gray-500 mt-3">O JSON completo de conexão está na página <a href="{{ route('admin.tokens') }}" wire:navigate class="text-neo-magenta underline">TOKENS MCP</a> · catálogo de tools em <code class="bg-black/5 px-1">docs/mcp-tools.md</code>.</p>
    </div>
</div>
