<div class="animate-fade-in-up">
    @if (session('success'))
        <div class="bg-neo-green neo-border-sm shadow-neo p-3 mb-4 font-mono text-sm font-bold" role="status">
            &#10003; {{ session('success') }}
        </div>
    @endif

    <div class="flex flex-wrap items-center justify-between gap-3 mb-6">
        <p class="text-sm text-gray-600 font-mono m-0">Repositório de lições aprendidas.</p>
        <a href="{{ route('memories.create') }}" class="btn-neo bg-neo-teal neo-border-sm shadow-neo px-4 py-2 font-heading text-sm hover:bg-neo-yellow transition-colors flex items-center gap-2">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
            </svg>
            Nova Memória
        </a>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-4 gap-6">
        <aside class="lg:col-span-1">
            <div class="card-neo neo-border shadow-neo overflow-hidden sticky top-4">
                <div class="bg-neo-teal px-4 py-3 border-b-2 border-black">
                    <h3 class="font-heading text-lg m-0">Filtros</h3>
                </div>
                <div class="bg-neo-white p-4">
                
                <div class="mb-4">
                    <label class="block text-xs font-bold font-mono uppercase tracking-wider mb-2">Buscar</label>
                    <div class="relative">
                        <input type="text" 
                               wire:model.live.debounce.300ms="search"
                               placeholder="Buscar memórias..."
                               class="input-neo w-full neo-border-sm shadow-neo-sm px-3 py-2 outline-none font-mono text-sm pr-8">
                        <svg class="absolute right-2 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                        </svg>
                    </div>
                </div>

                <div class="mb-4">
                    <label class="block text-xs font-bold font-mono uppercase tracking-wider mb-2">Tipo</label>
                    <select wire:model.live="typeFilter" class="input-neo w-full neo-border-sm shadow-neo-sm px-3 py-2 outline-none font-mono text-sm cursor-pointer">
                        <option value="">Todos</option>
                        @foreach (\App\Enums\MemoryType::cases() as $tipoOpcao)
                            <option value="{{ $tipoOpcao->value }}">{{ $tipoOpcao->label() }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="mb-4">
                    <label class="block text-xs font-bold font-mono uppercase tracking-wider mb-2">Stack</label>
                    <select wire:model.live="stackFilter" class="input-neo w-full neo-border-sm shadow-neo-sm px-3 py-2 outline-none font-mono text-sm cursor-pointer">
                        <option value="">Todas</option>
                        @foreach ($stacks as $stackOpcao)
                            <option value="{{ $stackOpcao }}">{{ $stackOpcao }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="mb-4">
                    <label class="block text-xs font-bold font-mono uppercase tracking-wider mb-2">Escopo</label>
                    <select wire:model.live="scopeFilter" class="input-neo w-full neo-border-sm shadow-neo-sm px-3 py-2 outline-none font-mono text-sm cursor-pointer">
                        <option value="">Todos</option>
                        <option value="project">Projeto</option>
                        <option value="personal">Pessoal</option>
                        <option value="global">Global</option>
                    </select>
                </div>

                <div class="mb-4">
                    <label class="block text-xs font-bold font-mono uppercase tracking-wider mb-2">Status</label>
                    <select wire:model.live="statusFilter" class="input-neo w-full neo-border-sm shadow-neo-sm px-3 py-2 outline-none font-mono text-sm cursor-pointer">
                        <option value="">Todos</option>
                        @foreach (\App\Enums\ValidationStatus::cases() as $statusOpcao)
                            <option value="{{ $statusOpcao->value }}">{{ $statusOpcao->label() }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="mb-4">
                    <label class="block text-xs font-bold font-mono uppercase tracking-wider mb-2">Context7 (doc oficial)</label>
                    <select wire:model.live="docFilter" class="input-neo w-full neo-border-sm shadow-neo-sm px-3 py-2 outline-none font-mono text-sm cursor-pointer">
                        <option value="">Todas</option>
                        <option value="unchecked">Não verificada</option>
                        @foreach (\App\Enums\DocumentationValidationStatus::cases() as $docOpcao)
                            @if ($docOpcao->value !== 'pending')
                                <option value="{{ $docOpcao->value }}">{{ $docOpcao->label() }}</option>
                            @endif
                        @endforeach
                    </select>
                </div>

                @if($search || $typeFilter || $scopeFilter || $stackFilter || $statusFilter || $docFilter)
                    <button wire:click="clearFilters" class="btn-neo bg-neo-salmon neo-border-sm shadow-neo-sm px-4 py-2 font-heading text-xs w-full hover:bg-neo-magenta transition-colors">
                        Limpar Filtros
                    </button>
                @endif
                </div>{{-- fim bg-neo-white --}}
            </div>

            <div class="card-neo neo-border shadow-neo overflow-hidden mt-4">
                <div class="bg-neo-magenta px-4 py-2 border-b-2 border-black">
                    <h3 class="font-heading text-sm m-0">Estatísticas</h3>
                </div>
                <div class="bg-neo-white p-4">
                <div class="space-y-2 text-xs font-mono">
                    <div class="flex justify-between">
                        <span class="text-gray-600">Total:</span>
                        <span class="font-bold">{{ $memories->total() }}</span>
                    </div>
                    <div class="flex justify-between">
                        <span class="flex items-center gap-1">
                            <span class="w-2 h-2 bg-neo-magenta border border-black"></span>
                            Erros:
                        </span>
                        <span class="font-bold">{{ $memories->where('type', 'error')->count() }}</span>
                    </div>
                    <div class="flex justify-between">
                        <span class="flex items-center gap-1">
                            <span class="w-2 h-2 bg-neo-yellow border border-black"></span>
                            Lições:
                        </span>
                        <span class="font-bold">{{ $memories->where('type', 'lesson')->count() }}</span>
                    </div>
                    <div class="flex justify-between">
                        <span class="flex items-center gap-1">
                            <span class="w-2 h-2 bg-neo-green border border-black"></span>
                            Boas Práticas:
                        </span>
                        <span class="font-bold">{{ $memories->where('type', 'best_practice')->count() }}</span>
                    </div>
                </div>
                </div>{{-- fim bg-neo-white --}}
            </div>
        </aside>

        <main class="lg:col-span-3">
            @if($searchMode !== 'idle')
                @php
                    $modeBadgeClass = match($searchMode) {
                        'hybrid' => 'bg-neo-teal',
                        'semantic' => 'bg-neo-magenta',
                        'lexical' => 'bg-neo-yellow',
                        default => 'bg-neo-white',
                    };
                    $modeLabel = match($searchMode) {
                        'hybrid' => 'Busca híbrida (lexical + semântica + RRF)',
                        'semantic' => 'Busca semântica (pgvector)',
                        'lexical' => 'Busca lexical (LIKE / tsvector)',
                        default => 'Filtro',
                    };
                @endphp
                <div class="mb-4 flex items-center gap-2 text-xs font-mono">
                    <span class="neo-border-sm shadow-neo-sm px-2 py-1 {{ $modeBadgeClass }} font-bold uppercase">
                        {{ $searchMode }}
                    </span>
                    <span class="text-gray-700">{{ $modeLabel }}</span>
                    <span class="text-gray-500">— paridade com MCP `memory_search`</span>
                </div>
            @endif

            @if($memories->isEmpty())
                <x-neo.empty-state titulo="Nenhuma memória encontrada" mensagem="Comece adicionando sua primeira memória técnica!">
                    <x-slot:actions>
                        <a href="{{ route('memories.create') }}" class="btn-neo bg-neo-teal neo-border-sm shadow-neo px-4 py-2 font-heading text-sm hover:bg-neo-yellow">
                            + Nova Memória
                        </a>
                    </x-slot:actions>
                </x-neo.empty-state>
            @else
                <div class="space-y-4">
                    @foreach($memories as $memory)
                        <div class="card-stagger-item" wire:key="memory-{{ $memory->id }}"
                             style="animation-delay: {{ min($loop->index, 6) * 80 }}ms">
                            <x-neo.memory-card :memoria="$memory" />
                        </div>
                    @endforeach
                </div>

                @if($memories->hasPages())
                    {{-- Paginação via Livewire (wire:click) preserva busca e filtros ativos --}}
                    <div class="mt-8 flex justify-center">
                        <nav class="flex gap-2 flex-wrap justify-center" aria-label="Paginação">
                            @if($memories->onFirstPage())
                                <span class="neo-border-sm shadow-neo-sm px-3 py-1 font-heading text-sm bg-gray-200 cursor-not-allowed opacity-50">«</span>
                            @else
                                <button type="button" wire:click="previousPage" class="btn-neo bg-neo-white neo-border-sm shadow-neo-sm px-3 py-1 font-heading text-sm hover:bg-neo-yellow">«</button>
                            @endif

                            @foreach(range(max(1, $memories->currentPage() - 2), min($memories->lastPage(), $memories->currentPage() + 2)) as $page)
                                @if($page == $memories->currentPage())
                                    <span class="neo-border-sm shadow-neo-sm px-3 py-1 font-heading text-sm bg-neo-teal" aria-current="page">{{ $page }}</span>
                                @else
                                    <button type="button" wire:click="gotoPage({{ $page }})" class="btn-neo bg-neo-white neo-border-sm shadow-neo-sm px-3 py-1 font-heading text-sm hover:bg-neo-yellow">{{ $page }}</button>
                                @endif
                            @endforeach

                            @if($memories->hasMorePages())
                                <button type="button" wire:click="nextPage" class="btn-neo bg-neo-white neo-border-sm shadow-neo-sm px-3 py-1 font-heading text-sm hover:bg-neo-yellow">»</button>
                            @else
                                <span class="neo-border-sm shadow-neo-sm px-3 py-1 font-heading text-sm bg-gray-200 cursor-not-allowed opacity-50">»</span>
                            @endif
                        </nav>
                    </div>
                @endif
            @endif
        </main>
    </div>
</div>
