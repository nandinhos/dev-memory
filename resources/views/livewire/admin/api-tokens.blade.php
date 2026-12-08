<div class="animate-fade-in-up" x-data="{
    confirmingRevoke: false,
    tokenToRevokeId: null,
    tokenToRevokeName: '',
    confirmingRotate: false,
    tokenToRotateId: null,
    tokenToRotateName: '',
    copiedId: null,
    copyingId: null,
    async copyText(text, key, toastMsg = 'Copiado para a área de transferência!') {
        if (!text) return;
        let ok = false;
        if (typeof window.neoCopyText === 'function') {
            ok = await window.neoCopyText(text);
        } else if (navigator.clipboard) {
            try { await navigator.clipboard.writeText(text); ok = true; } catch (_) {}
        }
        if (ok) {
            this.copiedId = key;
            setTimeout(() => { if (this.copiedId === key) this.copiedId = null; }, 2200);
            $dispatch('show-toast', { message: toastMsg, type: 'sucesso' });
        } else {
            $dispatch('show-toast', { message: 'Não foi possível copiar automaticamente. Selecione e copie manualmente.', type: 'erro' });
        }
    },
    async copyTokenById(id, revealedValue) {
        this.copyingId = id;
        try {
            const value = revealedValue || await $wire.getPlaintext(id);
            if (value) {
                await this.copyText(value, id, 'Token copiado com sucesso!');
            }
        } finally {
            this.copyingId = null;
        }
    },
    async copyCouplingBash(id) {
        const key = 'couple-bash-' + id;
        this.copyingId = key;
        try {
            const cmd = await $wire.getCouplingBashCommand(id);
            if (cmd) {
                await this.copyText(cmd, key, 'Comando de acoplamento e crosscheck copiado!');
            }
        } finally {
            this.copyingId = null;
        }
    },
    async copyCouplingJson(id) {
        const key = 'couple-json-' + id;
        this.copyingId = key;
        try {
            const json = await $wire.getCouplingMcpJson(id);
            if (json) {
                await this.copyText(json, key, '.mcp.json versionável (sem segredo) copiado!');
            }
        } finally {
            this.copyingId = null;
        }
    },
    async copyCouplingEnv(id) {
        const key = 'couple-env-' + id;
        this.copyingId = key;
        try {
            const line = await $wire.getCouplingEnvLine(id);
            if (line) {
                await this.copyText(line, key, 'Linha para o .env copiada!');
            }
        } finally {
            this.copyingId = null;
        }
    }
}">
    <p class="text-sm text-gray-600 font-mono mb-6">
        Gerencie credenciais MCP com escopo granular (Projeto + GitHub Crosscheck, Pessoal ou Global) e consulte o catálogo completo das {{ count($this->catalog) }} tools disponíveis.
    </p>

    {{-- SEÇÃO 1: Emissão de Novo Token (Layout em 2 Linhas Respiráveis) --}}
    <div class="bg-neo-white neo-border shadow-neo p-6 mb-6">
        <div class="flex flex-wrap items-center justify-between gap-2 mb-5 pb-2 border-b-2 border-black">
            <h2 class="font-heading text-lg m-0 flex items-center gap-2">
                <span class="bg-black text-white px-1.5 py-0.5 text-[10px] font-mono font-bold">01</span>
                NOVO TOKEN MCP
            </h2>
            <span class="text-[10px] font-mono uppercase tracking-widest text-gray-500">CRIPTOGRAFIA REVERSÍVEL AT-REST (APP_KEY)</span>
        </div>

        <form wire:submit="create" class="space-y-4">
            {{-- Linha 1: Identidade, Escopo e Validade --}}
            <div class="grid grid-cols-1 md:grid-cols-12 gap-4 items-start">
                <div class="md:col-span-5">
                    <x-neo.input rotulo="NOME DO TOKEN / MÁQUINA" wire:model="name" placeholder="ex.: projeto-eventos-control" :erro="$errors->first('name')" />
                </div>

                <div class="md:col-span-4">
                    <label class="block text-xs font-bold font-mono uppercase tracking-wider mb-1">Âmbito / Escopo</label>
                    <select wire:model.live="scope" class="input-neo w-full neo-border-sm shadow-neo-sm px-3 py-2 outline-none font-mono text-sm cursor-pointer bg-white">
                        <option value="project">Projeto (Global + Projeto)</option>
                        <option value="personal">Pessoal (Global + Pessoal)</option>
                        @if (auth()->user()?->is_admin)
                            <option value="global">Global (Operador Admin)</option>
                        @endif
                    </select>
                    @error('scope') <p class="text-xs font-mono text-neo-magenta mt-1">{{ $message }}</p> @enderror
                </div>

                <div class="md:col-span-3">
                    <label class="block text-xs font-bold font-mono uppercase tracking-wider mb-1">Validade</label>
                    <select wire:model="expiresInDays" class="input-neo w-full neo-border-sm shadow-neo-sm px-3 py-2 outline-none font-mono text-sm cursor-pointer bg-white">
                        <option value="0">Sem expiração</option>
                        <option value="30">30 dias</option>
                        <option value="90">90 dias</option>
                        <option value="365">1 ano</option>
                    </select>
                </div>
            </div>

            {{-- Linha 2 (Apenas Escopo Projeto): Vínculo de Projeto + Repositório GitHub + Variável .env + Trava Estrita --}}
            @if ($scope === 'project')
                <div class="grid grid-cols-1 md:grid-cols-12 gap-4 items-start bg-neo-bg/60 neo-border-sm p-4">
                    <div class="md:col-span-3">
                        <label class="block text-xs font-bold font-mono uppercase tracking-wider mb-1">Vincular Projeto</label>
                        <select wire:model.live="selectedProjectId" class="input-neo w-full neo-border-sm shadow-neo-sm px-3 py-2 outline-none font-mono text-sm cursor-pointer bg-white">
                            <option value="">+ Criar novo pelo nome</option>
                            @foreach ($projects as $proj)
                                <option value="{{ $proj->id }}">{{ $proj->name }}{{ $proj->repository_slug ? ' ('.$proj->repository_slug.')' : '' }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="md:col-span-4">
                        <label class="block text-xs font-bold font-mono uppercase tracking-wider mb-1">Repositório GitHub</label>
                        <input type="text"
                               wire:model="repositoryUrl"
                               placeholder="https://github.com/usuario/repositorio"
                               class="input-neo w-full neo-border-sm shadow-neo-sm px-3 py-2 outline-none font-mono text-sm bg-white">
                        @error('repositoryUrl')
                            <p class="text-xs font-mono text-neo-magenta font-bold mt-1">{{ $message }}</p>
                        @else
                            <p class="text-[11px] font-mono text-gray-500 mt-1 mb-0">HTTPS, SSH ou <code>org/repo</code>.</p>
                        @enderror
                    </div>

                    <div class="md:col-span-3">
                        <label class="block text-xs font-bold font-mono uppercase tracking-wider mb-1">Variável no .env</label>
                        <input type="text"
                               wire:model="envVarName"
                               placeholder="DEV_MEMORY_MCP_TOKEN"
                               class="input-neo w-full neo-border-sm shadow-neo-sm px-3 py-2 outline-none font-mono text-sm bg-white uppercase">
                        <p class="text-[11px] font-mono text-gray-500 mt-1 mb-0">Usada como <code>${VAR:-}</code> no <code>.mcp.json</code>.</p>
                    </div>

                    <div class="md:col-span-2 md:pt-5">
                        <label class="flex items-start gap-2 cursor-pointer bg-white neo-border-sm shadow-neo-sm px-2.5 py-2 select-none hover:bg-neo-yellow/30 transition-colors">
                            <input type="checkbox" wire:model="strictRepoCheck" class="mt-0.5 w-4 h-4 accent-black cursor-pointer shrink-0">
                            <span class="text-xs font-mono leading-tight">
                                <strong class="block uppercase text-[11px]">Trava Estrita</strong>
                                <span class="text-[10px] text-gray-600">Só este repo</span>
                            </span>
                        </label>
                    </div>
                </div>
            @endif

            {{-- Barra Inferior: Resumo do Escopo + Botão Gerar --}}
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pt-1">
                <div class="bg-neo-bg neo-border-sm px-3 py-2 text-xs font-mono text-gray-700 flex flex-wrap items-center gap-2 flex-1">
                    @if ($scope === 'project')
                        <x-neo.badge variante="teal">PROJETO</x-neo.badge>
                        <span>Lê memórias <strong>globais</strong> + do <strong>projeto</strong>. Faz crosscheck com o GitHub ao acoplar o MCP no repositório.</span>
                    @elseif ($scope === 'personal')
                        <x-neo.badge variante="yellow">PESSOAL</x-neo.badge>
                        <span>Lê memórias <strong>globais</strong> + suas memórias <strong>pessoais</strong> (sem misturar com projetos privados).</span>
                    @else
                        <x-neo.badge variante="purple">GLOBAL (ADMIN)</x-neo.badge>
                        <span>Acesso total de operador: lê e grava em qualquer projeto e publica memórias globais.</span>
                    @endif
                </div>

                <x-neo.button tipo="submit" variante="sucesso" tamanho="md" class="shrink-0">
                    GERAR TOKEN MCP
                </x-neo.button>
            </div>
        </form>

        @if ($plaintext)
            <div class="mt-5 bg-neo-yellow neo-border-sm shadow-neo p-4">
                <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                    <p class="text-xs font-mono font-bold uppercase m-0">Token recém-gerado — pronto para copiar e acoplar</p>
                    <div class="flex flex-wrap gap-2">
                        <button type="button"
                                @click="copyText(@js($plaintext), 'fresh', 'Token recém-gerado copiado!')"
                                :class="copiedId === 'fresh' ? 'btn-copy-success' : 'bg-neo-teal hover:bg-neo-white'"
                                class="btn-neo neo-border-sm shadow-neo font-heading px-4 py-1.5 text-xs flex items-center gap-1.5">
                            <span x-show="copiedId !== 'fresh'">📋 COPIAR TOKEN</span>
                            <span x-show="copiedId === 'fresh'" x-cloak class="font-black">✓ COPIADO!</span>
                        </button>
                        <x-neo.button type="button" variante="contorno" tamanho="sm" wire:click="$set('plaintext', null)">
                            OCULTAR AVISO
                        </x-neo.button>
                    </div>
                </div>
                <code class="block bg-black text-neo-green font-mono text-sm p-3 break-all select-all">{{ $plaintext }}</code>
            </div>
        @endif
    </div>

    {{-- SEÇÃO 2: Lista de Tokens Emitidos --}}
    <div class="mb-8">
        <div class="flex items-center justify-between mb-3">
            <h2 class="font-heading text-lg m-0 flex items-center gap-2">
                <span class="bg-black text-white px-1.5 py-0.5 text-[10px] font-mono font-bold">02</span>
                TOKENS ATIVOS ({{ $tokens->count() }})
            </h2>
        </div>

        @forelse($tokens as $token)
            @php
                $tokenScope = $token->effectiveScope();
                $isRevealed = isset($revealedTokens[$token->id]);
                $revealedValue = $revealedTokens[$token->id] ?? null;
                $canReveal = $token->canReveal();
                $isCouplingOpen = $couplingTokenId === $token->id;
                $repoSlug = $token->project?->repository_slug;
                $repoUrl = $token->project?->repository_url;
                $hs = $token->handshake_status;
            @endphp
            <div class="bg-neo-white neo-border shadow-neo p-4 mb-4 space-y-3" wire:key="token-{{ $token->id }}">
                <div class="flex flex-wrap justify-between items-start gap-3">
                    <div class="min-w-0 space-y-1.5">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-heading font-bold text-base">{{ $token->name }}</span>
                            <x-neo.badge :variante="$tokenScope->badgeVariant()">{{ strtoupper($tokenScope->label()) }}</x-neo.badge>
                            @if ($token->project)
                                <span class="text-[11px] font-mono bg-neo-bg border border-black px-2 py-0.5">
                                    projeto: {{ $token->project->slug }}
                                </span>
                            @endif

                            {{-- Link do Repositório GitHub Vinculado --}}
                            @if ($repoSlug && $repoUrl)
                                <a href="{{ $repoUrl }}" target="_blank" rel="noopener noreferrer"
                                   class="text-[11px] font-mono font-bold bg-black text-white border border-black px-2 py-0.5 no-underline hover:bg-neo-yellow hover:text-black transition-colors inline-flex items-center gap-1">
                                    <span>GitHub: {{ $repoSlug }}</span>
                                    <span>↗</span>
                                </a>
                            @endif

                            {{-- Badge de Status do Crosscheck MCP --}}
                            @if ($tokenScope === \App\Enums\TokenScope::PROJECT)
                                @if ($hs === 'verified')
                                    <span class="inline-block bg-[#39FF14] border-2 border-black px-2 py-0.5 text-[11px] font-mono font-bold text-black"
                                          title="Último handshake: {{ $token->last_handshake_repo }}">
                                        ✓ ACOPLADO{{ $token->last_handshake_repo ? ' · '.$token->last_handshake_repo : '' }}
                                    </span>
                                @elseif ($hs === 'mismatch')
                                    <span class="inline-block bg-neo-magenta border-2 border-black px-2 py-0.5 text-[11px] font-mono font-bold text-black animate-pulse">
                                        ! REPO DIVERGENTE: {{ $token->last_handshake_repo ?? 'desconhecido' }}
                                    </span>
                                @elseif ($repoSlug)
                                    <span class="inline-block bg-neo-yellow border-2 border-black px-2 py-0.5 text-[11px] font-mono font-bold text-black">
                                        ⏳ AGUARDANDO CROSSCHECK
                                    </span>
                                @endif

                                @if ($repoSlug)
                                    <button type="button"
                                            wire:click="toggleStrictRepoCheck('{{ $token->id }}')"
                                            title="Alternar bloqueio estrito de repositório"
                                            class="text-[10px] font-mono font-bold px-2 py-0.5 border border-black cursor-pointer transition-colors {{ $token->strict_repo_check ? 'bg-black text-[#39FF14]' : 'bg-white text-gray-600 hover:bg-neo-yellow hover:text-black' }}">
                                        {{ $token->strict_repo_check ? '🔒 TRAVA ESTRITA ON' : '🔓 MODO AVISO' }}
                                    </button>
                                @endif
                            @endif
                        </div>

                        <div class="text-xs font-mono text-gray-500">
                            criado {{ $token->created_at->format('d/m/Y') }}
                            · {{ $token->last_used_at ? 'usado '.$token->last_used_at->diffForHumans() : 'nunca usado' }}
                            @if ($token->coupled_at)
                                · acoplado {{ $token->coupled_at->diffForHumans() }}
                            @endif
                            @if ($token->expires_at)
                                · <span class="{{ $token->isExpired() ? 'text-neo-magenta font-bold' : '' }}">{{ $token->isExpired() ? 'EXPIRADO' : 'expira '.$token->expires_at->format('d/m/Y') }}</span>
                            @else
                                · sem expiração
                            @endif
                        </div>
                    </div>

                    <div class="flex flex-wrap gap-2 items-center">
                        @if ($canReveal)
                            <x-neo.button type="button" variante="contorno" tamanho="sm"
                                          wire:click="toggleReveal('{{ $token->id }}')">
                                {{ $isRevealed ? 'OCULTAR' : 'REVELAR' }}
                            </x-neo.button>

                            <button type="button"
                                    @click="copyTokenById('{{ $token->id }}', @js($revealedValue))"
                                    :class="copiedId === '{{ $token->id }}' ? 'btn-copy-success' : 'bg-neo-teal hover:bg-neo-yellow'"
                                    class="btn-neo neo-border-sm shadow-neo font-heading px-4 py-1.5 text-xs flex items-center gap-1.5">
                                <span x-show="copyingId === '{{ $token->id }}'" x-cloak>COPIANDO...</span>
                                <span x-show="copyingId !== '{{ $token->id }}' && copiedId !== '{{ $token->id }}'">COPIAR</span>
                                <span x-show="copyingId !== '{{ $token->id }}' && copiedId === '{{ $token->id }}'" x-cloak class="font-black">✓ COPIADO!</span>
                            </button>
                        @endif

                        @if ($tokenScope === \App\Enums\TokenScope::PROJECT)
                            <x-neo.button type="button" :variante="$isCouplingOpen ? 'sucesso' : 'contorno'" tamanho="sm"
                                          wire:click="toggleCouplingKit('{{ $token->id }}')">
                                {{ $isCouplingOpen ? 'FECHAR ACOPLAMENTO' : 'ACOPLAR MCP' }}
                            </x-neo.button>
                        @endif

                        <x-neo.button type="button" variante="contorno" tamanho="sm"
                                      @click="tokenToRotateId = '{{ $token->id }}'; tokenToRotateName = '{{ addslashes($token->name) }}'; confirmingRotate = true">
                            ROTACIONAR
                        </x-neo.button>
                        <x-neo.button type="button" variante="destrutivo" tamanho="sm"
                                      @click="tokenToRevokeId = '{{ $token->id }}'; tokenToRevokeName = '{{ addslashes($token->name) }}'; confirmingRevoke = true">
                            REVOGAR
                        </x-neo.button>
                    </div>
                </div>

                {{-- Bloco de visualização do token (mascarado ou revelado sob demanda) --}}
                <div class="bg-neo-bg neo-border-sm px-3 py-2 flex items-center justify-between gap-3">
                    @if ($isRevealed && $revealedValue)
                        <code class="font-mono text-xs bg-black text-neo-green px-2.5 py-1.5 break-all select-all w-full">{{ $revealedValue }}</code>
                    @else
                        <code class="font-mono text-xs text-gray-600 break-all">{{ $token->maskedPreview() }}</code>
                    @endif
                </div>

                {{-- Gaveta: Kit de Acoplamento & Crosscheck GitHub ↔ MCP --}}
                @if ($isCouplingOpen && $tokenScope === \App\Enums\TokenScope::PROJECT)
                    <div class="border-t-2 border-black pt-4 mt-2 space-y-4 bg-neo-bg/70 p-4 neo-border-sm">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="font-heading text-sm uppercase font-bold flex items-center gap-2">
                                <span class="bg-black text-[#39FF14] px-2 py-0.5 text-[10px] font-mono">KIT MCP</span>
                                Acoplamento & Crosscheck no Repositório do Projeto
                            </span>
                            @if ($hs === 'mismatch')
                                <span class="text-xs font-mono font-bold text-neo-magenta">
                                    ⚠️ Detectado uso em "{{ $token->last_handshake_repo }}" (esperado: "{{ $repoSlug }}")
                                </span>
                            @endif
                        </div>

                        {{-- Vínculo / Edição rápida do Repositório GitHub + Variável .env --}}
                        <div class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
                            <div class="md:col-span-6">
                                <label class="block text-[11px] font-bold font-mono uppercase mb-1">Repositório GitHub ({{ $token->project?->name }})</label>
                                <input type="text"
                                       wire:model="repoInputs.{{ $token->id }}"
                                       placeholder="https://github.com/usuario/repositorio"
                                       class="input-neo w-full neo-border-sm shadow-neo-sm px-3 py-1.5 font-mono text-xs bg-white outline-none">
                            </div>
                            <div class="md:col-span-4">
                                <label class="block text-[11px] font-bold font-mono uppercase mb-1">Variável de Ambiente (.env)</label>
                                <input type="text"
                                       wire:model="envVarInputs.{{ $token->id }}"
                                       placeholder="DEV_MEMORY_MCP_TOKEN"
                                       class="input-neo w-full neo-border-sm shadow-neo-sm px-3 py-1.5 font-mono text-xs bg-white outline-none uppercase">
                            </div>
                            <div class="md:col-span-2">
                                <x-neo.button type="button" variante="contorno" tamanho="sm" class="w-full"
                                              wire:click="saveTokenRepository('{{ $token->id }}')">
                                    SALVAR
                                </x-neo.button>
                            </div>
                        </div>

                        @if ($canReveal)
                            @php($envVar = $token->effectiveEnvVarName())
                            <div class="grid grid-cols-1 lg:grid-cols-3 gap-3 text-xs font-mono">
                                <div class="bg-white neo-border-sm p-3 flex flex-col justify-between gap-3">
                                    <div>
                                        <div class="font-bold uppercase mb-1">1. Setup Automático (.env + .mcp.json)</div>
                                        <p class="text-gray-600 m-0 leading-relaxed">
                                            Grava <code>{{ $envVar }}</code> apenas no <code>.env</code> local, registra a chave vazia no <code>.env.example</code>, grava <code>${{ '{' }}{{ $envVar }}:-}</code> no <code>.mcp.json</code> (sem segredo!) e roda o crosscheck.
                                        </p>
                                    </div>
                                    <button type="button"
                                            @click="copyCouplingBash('{{ $token->id }}')"
                                            :class="copiedId === 'couple-bash-{{ $token->id }}' ? 'btn-copy-success' : 'bg-neo-teal hover:bg-neo-yellow'"
                                            class="btn-neo neo-border-sm shadow-neo font-heading px-3 py-2 text-xs w-full flex items-center justify-center gap-1.5">
                                        <span x-show="copyingId === 'couple-bash-{{ $token->id }}'" x-cloak>GERANDO...</span>
                                        <span x-show="copyingId !== 'couple-bash-{{ $token->id }}' && copiedId !== 'couple-bash-{{ $token->id }}'">⚡ COPIAR COMANDO BASH</span>
                                        <span x-show="copyingId !== 'couple-bash-{{ $token->id }}' && copiedId === 'couple-bash-{{ $token->id }}'" x-cloak class="font-black">✓ COPIADO!</span>
                                    </button>
                                </div>

                                <div class="bg-white neo-border-sm p-3 flex flex-col justify-between gap-3">
                                    <div>
                                        <div class="font-bold uppercase mb-1">2. Linha para o .env local</div>
                                        <p class="text-gray-600 m-0 leading-relaxed">
                                            Copia <code>{{ $envVar }}=&lt;token&gt;</code> para você colar manualmente no <code>.env</code> do projeto (nunca comitar o <code>.env</code>).
                                        </p>
                                    </div>
                                    <button type="button"
                                            @click="copyCouplingEnv('{{ $token->id }}')"
                                            :class="copiedId === 'couple-env-{{ $token->id }}' ? 'btn-copy-success' : 'bg-neo-yellow hover:bg-neo-white'"
                                            class="btn-neo neo-border-sm shadow-neo font-heading px-3 py-2 text-xs w-full flex items-center justify-center gap-1.5">
                                        <span x-show="copyingId === 'couple-env-{{ $token->id }}'" x-cloak>PREPARANDO...</span>
                                        <span x-show="copyingId !== 'couple-env-{{ $token->id }}' && copiedId !== 'couple-env-{{ $token->id }}'">🔑 COPIAR LINHA .ENV</span>
                                        <span x-show="copyingId !== 'couple-env-{{ $token->id }}' && copiedId === 'couple-env-{{ $token->id }}'" x-cloak class="font-black">✓ .ENV COPIADO!</span>
                                    </button>
                                </div>

                                <div class="bg-white neo-border-sm p-3 flex flex-col justify-between gap-3">
                                    <div>
                                        <div class="font-bold uppercase mb-1">3. .mcp.json Versionável (Sem Segredo)</div>
                                        <p class="text-gray-600 m-0 leading-relaxed">
                                            Usa <code>Bearer ${{ '{' }}{{ $envVar }}:-}</code>{{ $repoSlug ? ' e X-MCP-Project-Repo ("'.$repoSlug.'")' : '' }}. Seguro para comitar no Git!
                                        </p>
                                    </div>
                                    <button type="button"
                                            @click="copyCouplingJson('{{ $token->id }}')"
                                            :class="copiedId === 'couple-json-{{ $token->id }}' ? 'btn-copy-success' : 'bg-neo-white hover:bg-neo-yellow'"
                                            class="btn-neo neo-border-sm shadow-neo font-heading px-3 py-2 text-xs w-full flex items-center justify-center gap-1.5">
                                        <span x-show="copyingId === 'couple-json-{{ $token->id }}'" x-cloak>PREPARANDO...</span>
                                        <span x-show="copyingId !== 'couple-json-{{ $token->id }}' && copiedId !== 'couple-json-{{ $token->id }}'">📄 COPIAR .MCP.JSON LIMPO</span>
                                        <span x-show="copyingId !== 'couple-json-{{ $token->id }}' && copiedId === 'couple-json-{{ $token->id }}'" x-cloak class="font-black">✓ .MCP.JSON COPIADO!</span>
                                    </button>
                                </div>
                            </div>
                        @else
                            <div class="bg-neo-yellow/40 neo-border-sm p-3 text-xs font-mono">
                                Este é um token legado (somente hash SHA-256). Clique em <strong>ROTACIONAR</strong> para habilitar o comando automático de acoplamento.
                            </div>
                        @endif
                    </div>
                @endif
            </div>
        @empty
            <x-neo.empty-state titulo="Nenhum token" mensagem="Gere um token para conectar outros projetos ou seu ambiente pessoal a este hub via MCP." />
        @endforelse
    </div>

    {{-- SEÇÃO 3: Guia de Conexão & Escopos no Grafo Causal --}}
    <div class="bg-neo-white neo-border shadow-neo p-6 mb-6">
        <div class="flex flex-wrap items-center justify-between gap-2 mb-4 pb-2 border-b-2 border-black">
            <h2 class="font-heading text-lg m-0 flex items-center gap-2">
                <span class="bg-black text-white px-1.5 py-0.5 text-[10px] font-mono font-bold">03</span>
                COMO CONECTAR & ARQUITETURA DE ESCOPOS
            </h2>
            <span class="text-[10px] font-mono uppercase tracking-widest text-gray-500">PROTOCOLO MCP 2024-11-05</span>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-5">
            <div>
                <p class="text-xs font-mono font-bold uppercase mb-1.5">1. Cliente HTTP Remoto com Crosscheck (`.mcp.json`)</p>
                <pre class="text-xs font-mono bg-black text-neo-green neo-border-sm p-3 overflow-x-auto m-0">{
  "mcpServers": {
    "dev-memory": {
      "type": "http",
      "url": "{{ url('/api/mcp') }}",
      "headers": {
        "Authorization": "Bearer ${DEV_MEMORY_MCP_TOKEN:-}",
        "X-MCP-Project-Repo": "org/repositorio"
      }
    }
  }
}</pre>
            </div>
            <div>
                <p class="text-xs font-mono font-bold uppercase mb-1.5">2. Transporte Local (Stdio — Operador do Hub)</p>
                <pre class="text-xs font-mono bg-neo-bg neo-border-sm p-3 overflow-x-auto mb-3">{
  "mcpServers": {
    "dev-memory": {
      "command": "php",
      "args": ["artisan", "mcp:serve"]
    }
  }
}</pre>
                <div class="bg-neo-yellow/40 neo-border-sm p-3 text-xs font-mono leading-relaxed">
                    <strong>Grafo Unificado + Crosscheck de Repositório:</strong><br>
                    • <strong>Projeto:</strong> enxerga <code>global + project(token)</code> e valida o <code>git remote</code> via <code>X-MCP-Project-Repo</code> ou <code>project_couple_check</code>.<br>
                    • <strong>Pessoal:</strong> enxerga <code>global + personal(user)</code>.<br>
                    • <strong>Global:</strong> enxerga tudo e pode promover memórias a <code>global</code>.
                </div>
            </div>
        </div>

        {{-- Playbook Operacional --}}
        <div class="border-t-2 border-black/10 pt-4">
            <p class="text-xs font-mono font-bold uppercase mb-2">Playbook Recomendado para Agentes de IA</p>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 text-xs font-mono">
                <div class="bg-neo-bg neo-border-sm p-3">
                    <div class="font-bold mb-1">1. Acoplamento & Pré-Flight</div>
                    <p class="m-0 text-gray-700">Valide o repo com <code>project_couple_check</code> e chame <code>hub_briefing</code> antes de codar.</p>
                </div>
                <div class="bg-neo-bg neo-border-sm p-3">
                    <div class="font-bold mb-1">2. Investigação</div>
                    <p class="m-0 text-gray-700">Use <code>memory_search</code> (híbrida) e <code>memory_related</code> para navegar causas no grafo.</p>
                </div>
                <div class="bg-neo-bg neo-border-sm p-3">
                    <div class="font-bold mb-1">3. Captura & Curadoria</div>
                    <p class="m-0 text-gray-700">Envie eventos via <code>memory_ingest</code> ou crie direto via <code>memory_create</code> (fast-track c/ probe).</p>
                </div>
                <div class="bg-neo-bg neo-border-sm p-3">
                    <div class="font-bold mb-1">4. Portabilidade</div>
                    <p class="m-0 text-gray-700">Exporte/importe bundles com <code>harness_export_bundle</code> e replique com <code>harness_provision</code>.</p>
                </div>
            </div>
        </div>
    </div>

    {{-- SEÇÃO 4: Catálogo Robusto & Interativo das Tools MCP --}}
    <div class="bg-neo-white neo-border shadow-neo p-6">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-4 pb-3 border-b-2 border-black">
            <div>
                <h2 class="font-heading text-lg m-0 flex items-center gap-2">
                    <span class="bg-black text-white px-1.5 py-0.5 text-[10px] font-mono font-bold">04</span>
                    DOCUMENTAÇÃO DAS TOOLS MCP ({{ count($this->filteredTools) }} / {{ count($this->catalog) }})
                </h2>
                <p class="text-xs font-mono text-gray-500 mt-1 mb-0">
                    Catálogo sincronizado diretamente do <code>MemoryMcpServer</code> — esquemas, parâmetros, permissões e exemplos JSON-RPC prontos.
                </p>
            </div>
            <div class="w-full sm:w-72">
                <input type="text"
                       wire:model.live.debounce.200ms="toolSearch"
                       placeholder="Filtrar tool (ex: couple, briefing, harness...)"
                       class="input-neo w-full neo-border-sm shadow-neo-sm px-3 py-2 outline-none font-mono text-xs bg-white">
            </div>
        </div>

        {{-- Abas de Categoria --}}
        <div class="flex flex-wrap gap-2 mb-5">
            <button type="button"
                    wire:click="$set('toolCategory', 'all')"
                    class="px-3 py-1.5 text-xs font-mono font-bold border-2 border-black cursor-pointer transition-colors {{ $toolCategory === 'all' ? 'bg-black text-white' : 'bg-neo-bg hover:bg-neo-yellow' }}">
                TODAS ({{ count($this->catalog) }})
            </button>
            @foreach ($this->catalogCategories as $cat)
                <button type="button"
                        wire:click="$set('toolCategory', '{{ $cat }}')"
                        class="px-3 py-1.5 text-xs font-mono font-bold border-2 border-black cursor-pointer transition-colors {{ $toolCategory === $cat ? 'bg-black text-white' : 'bg-neo-bg hover:bg-neo-yellow' }}">
                    {{ strtoupper($cat) }}
                </button>
            @endforeach
        </div>

        {{-- Lista de Tools --}}
        <div class="space-y-4">
            @forelse ($this->filteredTools as $tool)
                <div class="neo-border-sm bg-neo-bg p-4" x-data="{ openPayload: false }" wire:key="tool-doc-{{ $tool['name'] }}">
                    <div class="flex flex-wrap items-start justify-between gap-2 mb-2">
                        <div class="flex flex-wrap items-center gap-2">
                            <code class="bg-black text-neo-green font-mono text-sm font-bold px-2.5 py-1">{{ $tool['name'] }}</code>
                            <x-neo.badge variante="teal">{{ $tool['category'] }}</x-neo.badge>
                            <x-neo.badge variante="contorno">{{ $tool['permission'] }}</x-neo.badge>
                        </div>
                        <button type="button"
                                @click="openPayload = !openPayload"
                                class="text-xs font-mono font-bold underline underline-offset-2 cursor-pointer hover:text-neo-magenta">
                            <span x-text="openPayload ? 'Ocultar exemplo JSON-RPC' : 'Ver exemplo JSON-RPC'"></span>
                        </button>
                    </div>

                    <p class="text-sm text-gray-800 mb-1.5">{{ $tool['description'] }}</p>
                    <p class="text-xs font-mono text-gray-600 mb-3">
                        <strong>Quando usar:</strong> {{ $tool['when'] }}
                    </p>

                    @if (! empty($tool['params']))
                        <div class="overflow-x-auto bg-white neo-border-sm">
                            <table class="w-full text-left border-collapse text-xs font-mono">
                                <thead>
                                    <tr class="border-b-2 border-black bg-neo-yellow/40">
                                        <th class="p-2">Parâmetro</th>
                                        <th class="p-2">Tipo</th>
                                        <th class="p-2">Obrig.</th>
                                        <th class="p-2">Descrição / Valores</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($tool['params'] as $param)
                                        <tr class="border-b border-black/10 last:border-b-0">
                                            <td class="p-2 font-bold whitespace-nowrap"><code>{{ $param['name'] }}</code></td>
                                            <td class="p-2 text-gray-600 whitespace-nowrap">{{ $param['type'] }}</td>
                                            <td class="p-2 whitespace-nowrap">
                                                @if ($param['required'])
                                                    <span class="bg-neo-magenta text-white px-1.5 py-0.5 text-[10px] font-bold">SIM</span>
                                                @else
                                                    <span class="text-gray-500">não</span>
                                                @endif
                                            </td>
                                            <td class="p-2 text-gray-700">
                                                {{ $param['description'] ?: '—' }}
                                                @if ($param['default'] !== null)
                                                    <span class="text-gray-500"> (default: <code>{{ is_bool($param['default']) ? ($param['default'] ? 'true' : 'false') : $param['default'] }}</code>)</span>
                                                @endif
                                                @if (! empty($param['enum']))
                                                    <div class="mt-1 flex flex-wrap gap-1">
                                                        @foreach ($param['enum'] as $enumVal)
                                                            <code class="bg-neo-bg border border-black/20 px-1 text-[10px]">{{ $enumVal }}</code>
                                                        @endforeach
                                                    </div>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <div class="text-xs font-mono text-gray-500 italic">Sem parâmetros obrigatórios (objeto vazio <code>{}</code>).</div>
                    @endif

                    <div x-show="openPayload" x-cloak class="mt-3">
                        <div class="flex items-center justify-between bg-zinc-800 text-white px-3 py-1.5 border-2 border-black border-b-0">
                            <span class="text-[10px] font-mono uppercase">POST {{ url('/api/mcp') }} · JSON-RPC 2.0</span>
                            <button type="button"
                                    @click="copyText(@js($tool['example_payload']), 'tool-{{ $tool['name'] }}', 'Payload JSON-RPC copiado!')"
                                    :class="copiedId === 'tool-{{ $tool['name'] }}' ? 'btn-copy-success' : 'bg-neo-teal text-black hover:bg-neo-yellow'"
                                    class="text-[10px] font-mono font-bold px-2.5 py-0.5 border border-black cursor-pointer transition-colors">
                                <span x-text="copiedId === 'tool-{{ $tool['name'] }}' ? '✓ COPIADO!' : 'COPIAR JSON'"></span>
                            </button>
                        </div>
                        <pre class="text-xs font-mono bg-black text-neo-green p-3 overflow-x-auto border-2 border-black m-0">{{ $tool['example_payload'] }}</pre>
                    </div>
                </div>
            @empty
                <x-neo.empty-state titulo="Nenhuma tool encontrada" mensagem="Limpe o filtro de busca ou selecione outra categoria." />
            @endforelse
        </div>
    </div>

    {{-- Modal de Confirmação de Rotação --}}
    <x-neo.modal model="confirmingRotate" titulo="ROTACIONAR TOKEN MCP" variante="primario">
        <div class="space-y-4">
            <div class="bg-neo-teal/15 neo-border-sm p-4 font-mono text-sm">
                <span class="text-[10px] font-bold text-gray-500 uppercase tracking-widest block mb-1.5">// CONFIRMAÇÃO DE ROTAÇÃO</span>
                <p class="text-black text-sm leading-relaxed mb-2">
                    Deseja gerar um novo segredo para o token:
                </p>
                <div class="bg-neo-yellow neo-border-sm px-3 py-1.5 font-mono font-bold text-black break-all shadow-neo-sm text-sm inline-block">
                    <span x-text="tokenToRotateName"></span>
                </div>
                <p class="text-xs text-gray-700 mt-3 font-mono leading-normal mb-0">
                    ⚠️ <strong>Atenção:</strong> O segredo anterior deixará de funcionar imediatamente, mas o nome, projeto vinculado, repositório GitHub e escopo serão preservados. O novo segredo ficará disponível para revelar e copiar.
                </p>
            </div>
        </div>

        <x-slot:actions>
            <x-neo.button type="button" variante="contorno" tamanho="md" @click="confirmingRotate = false">
                CANCELAR
            </x-neo.button>
            <x-neo.button type="button" variante="sucesso" tamanho="md"
                          @click="$wire.rotate(tokenToRotateId); confirmingRotate = false">
                CONFIRMAR ROTAÇÃO
            </x-neo.button>
        </x-slot:actions>
    </x-neo.modal>

    {{-- Modal de Confirmação de Revogação --}}
    <x-neo.modal model="confirmingRevoke" titulo="REVOGAR TOKEN MCP" variante="destrutivo">
        <div class="space-y-4">
            <div class="bg-neo-salmon/20 neo-border-sm p-4 font-mono text-sm">
                <span class="text-[10px] font-bold text-gray-500 uppercase tracking-widest block mb-1.5">// CONFIRMAÇÃO DE REVOGAÇÃO</span>
                <p class="text-black text-sm leading-relaxed mb-2">
                    Deseja realmente revogar o token:
                </p>
                <div class="bg-neo-yellow neo-border-sm px-3 py-1.5 font-mono font-bold text-black break-all shadow-neo-sm text-sm inline-block">
                    <span x-text="tokenToRevokeName"></span>
                </div>
                <p class="text-xs text-gray-700 mt-3 font-mono leading-normal">
                    ⚠️ <strong>Atenção:</strong> Todas as conexões, terminais ou agentes de IA utilizando este token perderão imediatamente o acesso às tools MCP deste hub.
                </p>
            </div>
        </div>

        <x-slot:actions>
            <x-neo.button type="button" variante="contorno" tamanho="md" @click="confirmingRevoke = false">
                CANCELAR
            </x-neo.button>
            <x-neo.button type="button" variante="destrutivo" tamanho="md"
                          @click="$wire.revoke(tokenToRevokeId); confirmingRevoke = false">
                CONFIRMAR REVOGAÇÃO
            </x-neo.button>
        </x-slot:actions>
    </x-neo.modal>
</div>
