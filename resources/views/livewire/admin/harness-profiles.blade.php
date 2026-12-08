<div class="animate-fade-in-up" x-data="{
    showImportModal: $wire.entangle('showImportModal').live,
    confirmingDelete: false,
    profileToDeleteId: null,
    profileToDeleteName: ''
}">
    <div class="flex flex-wrap items-center justify-between gap-3 mb-6">
        <p class="text-sm text-gray-600 font-mono m-0">
            Configurações em camadas (Global da Máquina + Override de Projeto), exportáveis em Bundle JSON ou Script Bash.
        </p>
        <x-neo.button type="button" variante="sucesso" tamanho="sm" @click="showImportModal = true">
            + IMPORTAR BUNDLE (.JSON)
        </x-neo.button>
    </div>

    <div class="bg-neo-white neo-border shadow-neo p-6 mb-6">
        <h2 class="font-heading text-lg m-0 mb-2">Como portar entre máquinas e projetos</h2>
        <p class="text-sm text-gray-700 mb-3">Capture por camada (global <code>~/</code> ou local do repositório) com segredos redigidos, baixe o script <code>.sh</code> / bundle <code>.json</code> ou replique via MCP:</p>
        <pre class="text-xs font-mono bg-neo-bg neo-border-sm p-3 overflow-x-auto m-0"># Capturar tudo ou por camada (machine | project | all):
php artisan harness:capture-local antigravity --layer=machine --name=global-base
php artisan harness:capture-local antigravity --layer=project --include-skills --name=meu-repo

# Via MCP: harness_export_bundle / harness_import_bundle / harness_provision(layer="machine"|"project")</pre>
    </div>

    {{-- Filtro por Camada --}}
    <div class="flex flex-wrap gap-2 mb-5">
        <button type="button" wire:click="$set('scopeFilter', 'all')"
                class="px-3 py-1.5 text-xs font-mono font-bold border-2 border-black cursor-pointer transition-colors {{ $scopeFilter === 'all' ? 'bg-black text-white' : 'bg-neo-white hover:bg-neo-yellow' }}">
            TODAS AS CAMADAS
        </button>
        @foreach (\App\Enums\HarnessScope::cases() as $scopeCase)
            <button type="button" wire:click="$set('scopeFilter', '{{ $scopeCase->value }}')"
                    class="px-3 py-1.5 text-xs font-mono font-bold border-2 border-black cursor-pointer transition-colors {{ $scopeFilter === $scopeCase->value ? 'bg-black text-white' : 'bg-neo-white hover:bg-neo-yellow' }}">
                {{ strtoupper($scopeCase->label()) }}
            </button>
        @endforeach
    </div>

    @forelse($profiles as $profile)
        @php
            $profileScope = $profile->scope ?? \App\Enums\HarnessScope::HYBRID;
            $machineFiles = collect($profile->files)->filter(fn ($f) => str_starts_with(trim((string) ($f['path'] ?? '')), '~/'));
            $projectFiles = collect($profile->files)->reject(fn ($f) => str_starts_with(trim((string) ($f['path'] ?? '')), '~/'));
        @endphp
        <div class="bg-neo-white neo-border shadow-neo p-5 mb-4" wire:key="hp-{{ $profile->id }}">
            <div class="flex flex-wrap justify-between items-start gap-4">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="font-heading text-xl m-0">{{ $profile->harness->label() }}</h2>
                        <x-neo.badge :variante="$profileScope->badgeVariant()">{{ strtoupper($profileScope->label()) }}</x-neo.badge>
                        @if ($profile->project)
                            <span class="text-[11px] font-mono bg-neo-bg border border-black px-2 py-0.5">
                                projeto: {{ $profile->project->slug }}
                            </span>
                        @endif
                    </div>
                    <p class="text-xs font-mono text-gray-500 mt-1 mb-0">
                        {{ $profile->name }} · v{{ $profile->version }}
                        · {{ $machineFiles->count() }} arq. máquina · {{ $projectFiles->count() }} arq. projeto
                        · atualizado {{ $profile->updated_at->diffForHumans() }}
                    </p>
                </div>
                <div class="flex flex-wrap gap-2 items-center">
                    <a href="{{ route('harness.installer', ['harness' => $profile->harness->value, 'name' => $profile->name]) }}"
                       class="btn-neo bg-neo-teal neo-border-sm shadow-neo font-heading px-3 py-1.5 text-xs no-underline text-black hover:bg-neo-yellow">
                        BAIXAR .SH
                    </a>
                    <a href="{{ route('harness.bundle', ['harness' => $profile->harness->value, 'name' => $profile->name]) }}"
                       class="btn-neo bg-neo-white neo-border-sm shadow-neo font-heading px-3 py-1.5 text-xs no-underline text-black hover:bg-neo-yellow">
                        EXPORTAR .JSON
                    </a>
                    <x-neo.button type="button" variante="texto" tamanho="sm" wire:click="toggle('{{ $profile->id }}')">
                        {{ $expandedId === $profile->id ? 'ocultar' : 'ver arquivos' }}
                    </x-neo.button>
                    <x-neo.button type="button" variante="destrutivo" tamanho="sm"
                                  @click="profileToDeleteId = '{{ $profile->id }}'; profileToDeleteName = '{{ addslashes($profile->harness->label().' / '.$profile->name) }}'; confirmingDelete = true">
                        REMOVER
                    </x-neo.button>
                </div>
            </div>

            @if ($expandedId === $profile->id)
                <div class="mt-4 border-t-2 border-black/10 pt-3 space-y-4">
                    @foreach (['Camada Global / Máquina (~/)' => $machineFiles, 'Camada de Projeto (./)' => $projectFiles] as $layerTitle => $layerFiles)
                        @if ($layerFiles->isNotEmpty())
                            <div class="space-y-2">
                                <span class="text-[10px] font-mono font-bold uppercase tracking-widest bg-black text-white px-2 py-0.5 inline-block">{{ $layerTitle }}</span>
                                @foreach ($layerFiles as $file)
                                    <div>
                                        <div class="flex items-center gap-2">
                                            <code class="text-xs font-mono font-bold">{{ $file['path'] }}</code>
                                            @if (! empty($file['redactions']))
                                                <x-neo.badge variante="magenta">SEGREDOS REDIGIDOS</x-neo.badge>
                                            @endif
                                        </div>
                                        <pre class="text-xs font-mono bg-neo-bg neo-border-sm p-2 overflow-x-auto mt-1 max-h-48">{{ \Illuminate\Support\Str::limit($file['content'], 1200) }}</pre>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    @endforeach
                </div>
            @endif
        </div>
    @empty
        <x-neo.empty-state titulo="Nenhum perfil" mensagem="Rode php artisan harness:capture-local ou importe um bundle .harness.json." />
    @endforelse

    @if ($profiles->hasPages())
        <div class="mt-6">{{ $profiles->links() }}</div>
    @endif

    {{-- Modal de Importação de Bundle JSON --}}
    <x-neo.modal model="showImportModal" titulo="IMPORTAR BUNDLE PORTÁTIL (.JSON)" variante="sucesso" largura="max-w-lg">
        <form wire:submit="importBundle" class="space-y-4 font-mono text-xs">
            <div class="bg-neo-bg neo-border-sm p-3">
                <label class="block font-bold uppercase mb-2 text-[11px] tracking-wider">1. Selecionar arquivo .harness.json (opcional se colar abaixo)</label>
                <input type="file" wire:model="bundleFile" accept=".json,application/json"
                       class="block w-full text-xs text-gray-700 bg-white neo-border-sm p-1.5 cursor-pointer
                              file:mr-3 file:py-1.5 file:px-3 file:border-2 file:border-black
                              file:bg-neo-yellow file:font-heading file:font-bold file:text-xs
                              file:uppercase file:text-black file:cursor-pointer hover:file:bg-neo-teal">
                <div wire:loading wire:target="bundleFile" class="text-[11px] text-gray-600 mt-1.5 font-bold">
                    Carregando arquivo...
                </div>
            </div>

            <div>
                <label class="block font-bold uppercase mb-1.5 text-[11px] tracking-wider">2. Ou cole o conteúdo JSON do bundle</label>
                <textarea wire:model="bundleJson" rows="5" placeholder='{"schema":"dev-memory.harness-bundle.v1",...}'
                          class="input-neo w-full neo-border-sm shadow-neo-sm p-2.5 font-mono text-xs bg-white outline-none"></textarea>
                @error('bundleJson') <p class="text-neo-magenta font-bold mt-1.5">{{ $message }}</p> @enderror
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold uppercase mb-1 text-[11px] tracking-wider">Nome do perfil (opcional)</label>
                    <input type="text" wire:model="importName" placeholder="mantém o do bundle"
                           class="input-neo w-full neo-border-sm shadow-neo-sm px-3 py-2 font-mono text-xs bg-white outline-none">
                </div>
                <div>
                    <label class="block font-bold uppercase mb-1 text-[11px] tracking-wider">Vincular Projeto (opcional)</label>
                    <select wire:model="importProjectId" class="input-neo w-full neo-border-sm shadow-neo-sm px-3 py-2 font-mono text-xs bg-white outline-none cursor-pointer">
                        <option value="">Nenhum / Global</option>
                        @foreach ($projects as $proj)
                            <option value="{{ $proj->id }}">{{ $proj->name }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="flex flex-col-reverse sm:flex-row justify-end gap-3 pt-4 border-t-2 border-black/10">
                <x-neo.button type="button" variante="contorno" tamanho="md" @click="showImportModal = false">
                    CANCELAR
                </x-neo.button>
                <x-neo.button tipo="submit" variante="sucesso" tamanho="md">
                    VALIDAR & IMPORTAR
                </x-neo.button>
            </div>
        </form>
    </x-neo.modal>

    {{-- Modal Neo de Exclusão de Perfil --}}
    <x-neo.modal model="confirmingDelete" titulo="REMOVER PERFIL DE HARNESS" variante="destrutivo">
        <div class="space-y-4">
            <div class="bg-neo-salmon/20 neo-border-sm p-4 font-mono text-sm">
                <span class="text-[10px] font-bold text-gray-500 uppercase tracking-widest block mb-1.5">// CONFIRMAÇÃO DE REMOÇÃO</span>
                <p class="text-black text-sm leading-relaxed mb-2">
                    Deseja realmente remover o perfil de harness:
                </p>
                <div class="bg-neo-yellow neo-border-sm px-3 py-1.5 font-mono font-bold text-black break-all shadow-neo-sm text-sm inline-block">
                    <span x-text="profileToDeleteName"></span>
                </div>
                <p class="text-xs text-gray-700 mt-3 font-mono leading-normal mb-0">
                    ⚠️ <strong>Atenção:</strong> Esta ação remove o perfil salvo no hub (as configurações já instaladas nas suas máquinas não são afetadas).
                </p>
            </div>
        </div>

        <x-slot:actions>
            <x-neo.button type="button" variante="contorno" tamanho="md" @click="confirmingDelete = false">
                CANCELAR
            </x-neo.button>
            <x-neo.button type="button" variante="destrutivo" tamanho="md"
                          @click="$wire.delete(profileToDeleteId); confirmingDelete = false">
                CONFIRMAR REMOÇÃO
            </x-neo.button>
        </x-slot:actions>
    </x-neo.modal>
</div>
