<?php

namespace App\Mcp;

use App\Enums\HarnessScope;
use App\Enums\HarnessType;
use App\Enums\MemoryScope;
use App\Enums\MemoryType;
use App\Enums\SkillScope;
use App\Enums\SkillStatus;
use App\Enums\TokenScope;
use App\Jobs\CurateCaptureJob;
use App\Models\ApiToken;
use App\Models\Memory;
use App\Models\Skill;
use App\Services\ConfirmationGuard;
use App\Services\Curation\CaptureSanitizer;
use App\Services\Curation\CaptureService;
use App\Services\Curation\CurationFailedException;
use App\Services\HarnessHookGenerator;
use App\Services\HarnessInstallerGenerator;
use App\Services\HarnessProfileService;
use App\Services\HubBriefingService;
use App\Services\KnowledgeGraph\KnowledgeGraphQueryService;
use App\Services\KnowledgeGraph\RelationProposer;
use App\Services\McpAccessPolicy;
use App\Services\MemoryService;
use App\Services\Search\MemorySearchService;
use App\Services\Skills\SkillSearchService;
use Illuminate\Auth\Access\AuthorizationException;

class MemoryMcpServer
{
    private array $tools = [];

    private array $resources = [];

    private ?ApiToken $token = null;

    public function __construct()
    {
        $this->registerTools();
        $this->registerResources();
    }

    private function registerTools(): void
    {
        $this->tools = [
            'memory_list' => [
                'name' => 'memory_list',
                'description' => 'Lista memórias técnicas com filtros opcionais',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'type' => ['type' => 'string', 'enum' => array_column(MemoryType::cases(), 'value'), 'description' => 'Filtrar por tipo'],
                        'scope' => ['type' => 'string', 'enum' => array_column(MemoryScope::cases(), 'value'), 'description' => 'Filtrar por escopo'],
                        'stack' => ['type' => 'string', 'description' => 'Filtrar por stack (ex: Laravel)'],
                        'limit' => ['type' => 'integer', 'default' => 20, 'description' => 'Número máximo de resultados'],
                    ],
                ],
            ],
            'memory_search' => [
                'name' => 'memory_search',
                'description' => 'Busca memórias por texto livre combinando relevância lexical e semântica',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Termo de busca'],
                        'limit' => ['type' => 'integer', 'default' => 10],
                    ],
                    'required' => ['query'],
                ],
            ],
            'memory_get' => [
                'name' => 'memory_get',
                'description' => 'Retorna os detalhes de uma memória específica pelo ID',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string', 'description' => 'UUID da memória'],
                    ],
                    'required' => ['id'],
                ],
            ],
            'memory_related' => [
                'name' => 'memory_related',
                'description' => 'Retorna memórias relacionadas pelo knowledge graph, incluindo o caminho e as evidências de cada relação',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string', 'description' => 'UUID da memória de origem'],
                        'depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 3, 'default' => 2],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20],
                        'format' => ['type' => 'string', 'enum' => ['json', 'mermaid'], 'default' => 'json', 'description' => 'Formato de saída: "json" (padrão) ou "mermaid" para visualização gráfica em diagrama'],
                    ],
                    'required' => ['id'],
                ],
            ],
            'relation_extract_propose' => [
                'name' => 'relation_extract_propose',
                'description' => 'Propõe uma relação semântica entre duas memórias via IA. A relação nasce `proposed` e só entra no knowledge graph após aprovação humana na UI de admin. Não muta o grafo público.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'source_memory_id' => ['type' => 'string', 'description' => 'UUID da memória de origem (visível ao token)'],
                        'target_memory_id' => ['type' => 'string', 'description' => 'UUID da memória de destino (visível ao token)'],
                        'relation_hint' => [
                            'type' => 'string',
                            'enum' => ['causes', 'resolves', 'prevents', 'supports', 'contradicts', 'supersedes', 'depends_on', 'derived_from', 'duplicates'],
                            'description' => 'Opcional — dica de tipo de relação. Se omitido, a IA decide.',
                        ],
                    ],
                    'required' => ['source_memory_id', 'target_memory_id'],
                ],
            ],
            'memory_create' => [
                'name' => 'memory_create',
                'description' => 'Cria uma nova memória técnica',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => ['type' => 'string', 'description' => 'Título da memória'],
                        'description' => ['type' => 'string', 'description' => 'Descrição detalhada'],
                        'type' => ['type' => 'string', 'enum' => array_column(MemoryType::cases(), 'value'), 'description' => 'Tipo'],
                        'stack' => ['type' => 'string', 'description' => 'Stack (ex: Laravel)'],
                        'scope' => ['type' => 'string', 'enum' => array_column(MemoryScope::cases(), 'value'), 'description' => 'Escopo (padrão segue o escopo do token: project ou personal)'],
                        'probe_exit_code' => ['type' => 'integer', 'description' => 'Fast-track (Curadoria v2 §5.4): exit code do probe determinístico; 0 é pré-requisito'],
                        'probe_platform' => ['type' => 'string', 'description' => 'Fast-track: manifesto de plataforma (ex: "Linux x86_64 php 8.3 abc1234")'],
                        'probe_output_hash' => ['type' => 'string', 'description' => 'Fast-track: hash da saída/asserção do probe (não-vazia)'],
                        'official_reference' => ['type' => 'string', 'description' => 'Trilha A: URL da documentação oficial (com reference_version + probe, valida automático)'],
                        'reference_version' => ['type' => 'string', 'description' => 'Trilha A: versão pinada exata da doc/pacote/protocolo (obrigatória p/ fast-track)'],
                    ],
                    'required' => ['title', 'description', 'type'],
                ],
            ],
            'memory_stats' => [
                'name' => 'memory_stats',
                'description' => 'Retorna estatísticas das memórias (total, por tipo, por escopo, top stacks)',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => (object) [],
                ],
            ],
            'memory_update' => [
                'name' => 'memory_update',
                'description' => 'Atualiza campos de uma memória existente (título, descrição, tipo, stack, escopo)',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string', 'description' => 'UUID da memória'],
                        'title' => ['type' => 'string'],
                        'description' => ['type' => 'string'],
                        'type' => ['type' => 'string', 'enum' => array_column(MemoryType::cases(), 'value')],
                        'stack' => ['type' => 'string'],
                        'scope' => ['type' => 'string', 'enum' => array_column(MemoryScope::cases(), 'value')],
                    ],
                    'required' => ['id'],
                ],
            ],
            'memory_validate' => [
                'name' => 'memory_validate',
                'description' => 'Marca uma memória como validada',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string', 'description' => 'UUID da memória'],
                    ],
                    'required' => ['id'],
                ],
            ],
            'memory_promote' => [
                'name' => 'memory_promote',
                'description' => 'Promove uma memória validada para escopo global (exige que já esteja validada)',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string', 'description' => 'UUID da memória'],
                    ],
                    'required' => ['id'],
                ],
            ],
            'memory_delete' => [
                'name' => 'memory_delete',
                'description' => 'Remove (soft-delete) uma memória. AÇÃO DESTRUTIVA: a primeira chamada retorna um preview + confirmation_token; chame novamente com o token para confirmar.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string', 'description' => 'UUID da memória'],
                        'confirmation_token' => ['type' => 'string', 'description' => 'Token retornado na primeira chamada, para confirmar a exclusão'],
                    ],
                    'required' => ['id'],
                ],
            ],
            'hub_briefing' => [
                'name' => 'hub_briefing',
                'description' => 'Consulta preventiva ANTES de implementar: retorna riscos conhecidos, padrões aprovados, lições relevantes, problemas recorrentes e skills para o contexto (stack + descrição da tarefa)',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'stack' => ['type' => 'string', 'description' => 'Stack/tecnologia do contexto (ex: Laravel, Docker)'],
                        'description' => ['type' => 'string', 'description' => 'Descrição da tarefa/feature a ser planejada'],
                    ],
                ],
            ],
            'memory_ingest' => [
                'name' => 'memory_ingest',
                'description' => 'Ingere um evento bruto (bug resolvido, decisão, lição) no pipeline de curadoria. O conteúdo é sanitizado, deduplicado e curado automaticamente numa memória.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'content' => ['type' => 'string', 'description' => 'Conteúdo bruto do evento'],
                        'source' => ['type' => 'string', 'description' => 'Origem (ex: claude-code, codex)', 'default' => 'mcp'],
                        'trigger' => ['type' => 'string', 'description' => 'Gatilho (ex: bug_resolved, decision)'],
                        'project' => ['type' => 'string', 'description' => 'Projeto de origem'],
                    ],
                    'required' => ['content'],
                ],
            ],
            'harness_paths' => [
                'name' => 'harness_paths',
                'description' => 'Retorna os caminhos de configuração recomendados para capturar de um harness (ex: claude-code, codex, antigravity, hermes). Leia esses arquivos na máquina de origem e envie via harness_capture.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'harness' => ['type' => 'string', 'enum' => array_column(HarnessType::cases(), 'value'), 'description' => 'Harness alvo'],
                    ],
                    'required' => ['harness'],
                ],
            ],
            'harness_capture' => [
                'name' => 'harness_capture',
                'description' => 'Sobe (salva no hub) a configuração de um harness. Segredos são redigidos automaticamente. Envie os arquivos como lista de {path, content}.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'harness' => ['type' => 'string', 'enum' => array_column(HarnessType::cases(), 'value')],
                        'name' => ['type' => 'string', 'description' => 'Nome do perfil (ex: default, trabalho)', 'default' => 'default'],
                        'scope' => ['type' => 'string', 'enum' => array_column(HarnessScope::cases(), 'value'), 'description' => 'Camada: machine (global ~/), project (repo) ou hybrid (inferido se omitido)'],
                        'description' => ['type' => 'string'],
                        'files' => [
                            'type' => 'array',
                            'description' => 'Arquivos de config: [{path, content}]',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'path' => ['type' => 'string'],
                                    'content' => ['type' => 'string'],
                                ],
                            ],
                        ],
                    ],
                    'required' => ['harness', 'files'],
                ],
            ],
            'harness_list' => [
                'name' => 'harness_list',
                'description' => 'Lista os perfis de harness salvos no hub',
                'inputSchema' => ['type' => 'object', 'properties' => (object) []],
            ],
            'harness_provision' => [
                'name' => 'harness_provision',
                'description' => 'Retorna o plano de instalação para replicar um perfil de harness numa máquina limpa ou repositório (passos write_file + notas).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'harness' => ['type' => 'string', 'enum' => array_column(HarnessType::cases(), 'value')],
                        'name' => ['type' => 'string', 'default' => 'default'],
                        'layer' => ['type' => 'string', 'enum' => ['all', 'machine', 'project'], 'default' => 'all', 'description' => 'Filtrar passos por camada (machine = ~/, project = repositório)'],
                    ],
                    'required' => ['harness'],
                ],
            ],
            'harness_export_bundle' => [
                'name' => 'harness_export_bundle',
                'description' => 'Exporta um perfil de harness em Bundle JSON portátil (com manifesto de camadas e checksum SHA-256).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'harness' => ['type' => 'string', 'enum' => array_column(HarnessType::cases(), 'value')],
                        'name' => ['type' => 'string', 'default' => 'default'],
                    ],
                    'required' => ['harness'],
                ],
            ],
            'harness_import_bundle' => [
                'name' => 'harness_import_bundle',
                'description' => 'Importa um Bundle JSON portátil (dev-memory.harness-bundle.v1), validando checksum SHA-256, paths seguros e sanitizando segredos.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'bundle' => ['type' => 'object', 'description' => 'Objeto JSON do bundle exportado'],
                        'name' => ['type' => 'string', 'description' => 'Nome opcional para sobrescrever o nome do perfil'],
                    ],
                    'required' => ['bundle'],
                ],
            ],
            'harness_installer_script' => [
                'name' => 'harness_installer_script',
                'description' => 'Gera um script Bash de instalação idempotente para provisionar o harness em máquina limpa',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'harness' => ['type' => 'string', 'enum' => array_column(HarnessType::cases(), 'value')],
                        'name' => ['type' => 'string', 'default' => 'default'],
                    ],
                    'required' => ['harness'],
                ],
            ],
            'harness_hook_script' => [
                'name' => 'harness_hook_script',
                'description' => 'Gera um script de hook para o harness (captura contínua ou pre-flight guard)',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'harness' => ['type' => 'string', 'enum' => array_column(HarnessType::cases(), 'value')],
                        'hook_type' => ['type' => 'string', 'enum' => ['capture', 'preflight'], 'default' => 'capture', 'description' => 'Tipo de hook: "capture" (pós-execução) ou "preflight" (guarda preventiva pré-execução)'],
                        'mcp_url' => ['type' => 'string', 'description' => 'URL do endpoint MCP (ex: https://devmemory.fssdev.com.br/api/mcp)', 'default' => 'https://devmemory.fssdev.com.br/api/mcp'],
                    ],
                    'required' => ['harness'],
                ],
            ],
            'project_couple_check' => [
                'name' => 'project_couple_check',
                'description' => 'Executa o handshake e crosscheck de acoplamento MCP entre o repositório Git local e o projeto/token vinculado no Dev Memory Hub.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'repository_url' => ['type' => 'string', 'description' => 'URL do git remote origin ou formato owner/repo (ex: https://github.com/org/app)'],
                        'branch' => ['type' => 'string', 'description' => 'Branch atual do repositório local (opcional)'],
                        'client' => ['type' => 'string', 'description' => 'Cliente/CLI que ativou o acoplamento (ex: antigravity, claude-code, codex, bash-coupler)'],
                    ],
                    'required' => ['repository_url'],
                ],
            ],
            'skill_search' => [
                'name' => 'skill_search',
                'description' => 'Busca skills publicadas por texto, retornando apenas metadados (nome, versão, escopo, descrição). Use antes de skill_fetch.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Termo de busca'],
                        'scope' => ['type' => 'string', 'enum' => array_column(SkillScope::cases(), 'value'), 'description' => 'Filtrar por tier'],
                        'limit' => ['type' => 'integer', 'default' => 10],
                    ],
                    'required' => ['query'],
                ],
            ],
            'skill_fetch' => [
                'name' => 'skill_fetch',
                'description' => 'Retorna o SKILL.md completo de uma skill publicada (sob demanda). Chame somente quando for usar a skill.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'slug' => ['type' => 'string', 'description' => 'Slug da skill'],
                        'version' => ['type' => 'string', 'description' => 'Versão opcional'],
                    ],
                    'required' => ['slug'],
                ],
            ],
            'skill_scopes' => [
                'name' => 'skill_scopes',
                'description' => 'Lista as skills publicadas agrupadas por tier (project/shared/global/team/hub)',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [],
                ],
            ],
        ];
    }

    private function registerResources(): void
    {
        $this->resources = [
            'memories://list' => [
                'uri' => 'memories://list',
                'name' => 'Lista de Memórias',
                'description' => 'Catálogo completo de memórias técnicas',
                'mimeType' => 'application/json',
            ],
        ];
    }

    public function handle(array $request, ?ApiToken $token = null): ?array
    {
        $this->token = $token;
        $method = $request['method'] ?? null;

        if (! array_key_exists('id', $request)) {
            return null;
        }

        $id = $request['id'] ?? null;

        if ($id !== null && ! is_int($id) && ! is_string($id)) {
            return $this->errorResponse(null, 'Invalid Request', -32600);
        }

        return match ($method) {
            'initialize' => $this->handleInitialize($id),
            'tools/list' => $this->handleToolsList($id),
            'tools/call' => $this->handleToolsCall($request['params'] ?? [], $id),
            'resources/list' => $this->handleResourcesList($id),
            'resources/read' => $this->handleResourcesRead($request['params'] ?? [], $id),
            default => $this->errorResponse($id, 'Method not found', -32601),
        };
    }

    private function handleInitialize(int|string|null $id): array
    {
        return $this->response($id, [
            'protocolVersion' => '2024-11-05',
            'capabilities' => [
                'tools' => ['listChanged' => false],
                'resources' => ['listChanged' => false],
            ],
            'serverInfo' => [
                'name' => 'dev-memory-mcp',
                'version' => '1.0.0',
            ],
        ]);
    }

    private function handleToolsList(int|string|null $id): array
    {
        return $this->response($id, [
            'tools' => array_values($this->tools),
        ]);
    }

    private function handleToolsCall(array $params, int|string|null $id): array
    {
        $toolName = $params['name'] ?? null;
        $args = $params['arguments'] ?? [];

        try {
            $result = match ($toolName) {
                'memory_list' => $this->toolMemoryList($args),
                'memory_search' => $this->toolMemorySearch($args),
                'memory_get' => $this->toolMemoryGet($args),
                'memory_related' => $this->toolMemoryRelated($args),
                'relation_extract_propose' => $this->toolRelationExtractPropose($args),
                'memory_create' => $this->toolMemoryCreate($args),
                'memory_stats' => $this->toolMemoryStats(),
                'memory_update' => $this->toolMemoryUpdate($args),
                'memory_validate' => $this->toolMemoryValidate($args),
                'memory_promote' => $this->toolMemoryPromote($args),
                'memory_delete' => $this->toolMemoryDelete($args),
                'hub_briefing' => $this->toolHubBriefing($args),
                'memory_ingest' => $this->toolMemoryIngest($args),
                'harness_paths' => $this->toolHarnessPaths($args),
                'harness_capture' => $this->toolHarnessCapture($args),
                'harness_list' => $this->toolHarnessList(),
                'harness_provision' => $this->toolHarnessProvision($args),
                'harness_export_bundle' => $this->toolHarnessExportBundle($args),
                'harness_import_bundle' => $this->toolHarnessImportBundle($args),
                'harness_installer_script' => $this->toolHarnessInstallerScript($args),
                'harness_hook_script' => $this->toolHarnessHookScript($args),
                'project_couple_check' => $this->toolProjectCoupleCheck($args),
                'skill_search' => $this->toolSkillSearch($args),
                'skill_fetch' => $this->toolSkillFetch($args),
                'skill_scopes' => $this->toolSkillScopes(),
                default => null,
            };
        } catch (AuthorizationException $exception) {
            $result = ['error' => $exception->getMessage()];
        } catch (\Throwable $exception) {
            report($exception);

            return $this->errorResponse($id, $exception->getMessage(), -32603);
        }

        if ($result === null) {
            return $this->errorResponse($id, "Tool not found: {$toolName}", -32602);
        }

        try {
            $text = json_encode(
                $result,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE,
            );
        } catch (\JsonException $exception) {
            report($exception);

            return $this->errorResponse($id, 'Falha ao serializar o resultado da tool: '.$exception->getMessage(), -32603);
        }

        return $this->response($id, [
            'content' => [
                [
                    'type' => 'text',
                    'text' => $text,
                ],
            ],
        ]);
    }

    private function handleResourcesList(int|string|null $id): array
    {
        return $this->response($id, [
            'resources' => array_values($this->resources),
        ]);
    }

    private function handleResourcesRead(array $params, int|string|null $id): array
    {
        $uri = $params['uri'] ?? null;

        $memories = $this->access()->memories($this->token)
            ->orderBy('created_at', 'desc')
            ->limit(100)
            ->get(['id', 'title', 'type', 'stack', 'scope', 'created_at']);

        return $this->response($id, [
            'contents' => [
                [
                    'uri' => $uri,
                    'mimeType' => 'application/json',
                    'text' => json_encode($memories, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
                ],
            ],
        ]);
    }

    private function toolMemoryList(array $args): array
    {
        $query = $this->access()->memories($this->token)
            ->when($args['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->when($args['scope'] ?? null, fn ($q, $s) => $q->where('scope', $s))
            ->when($args['stack'] ?? null, fn ($q, $s) => $q->where('stack', 'like', "%{$s}%"))
            ->orderBy('created_at', 'desc')
            ->limit($args['limit'] ?? 20)
            ->get();

        return [
            'total' => $query->count(),
            'memories' => $query->map(fn ($m) => [
                'id' => $m->id,
                'title' => $m->title,
                'type' => $m->type->value,
                'stack' => $m->stack,
                'scope' => $m->scope->value,
                'created_at' => $m->created_at->toIso8601String(),
            ])->toArray(),
        ];
    }

    private function toolMemorySearch(array $args): array
    {
        $query = $args['query'] ?? '';
        $limit = $args['limit'] ?? 10;

        /** @var MemorySearchService $searchService */
        $searchService = app(MemorySearchService::class);
        $searchResult = $searchService->search($query, $this->visibilityFilters(), $limit);

        $results = $searchResult['results'];

        return [
            'query' => $query,
            'search_mode' => $searchResult['search_mode'],
            'reranked' => $searchResult['reranked'] ?? false,
            'total' => count($results),
            'results' => collect($results)->map(function ($item) {
                /** @var Memory $m */
                $m = $item['memory'] ?? $item;
                $similarity = $item['similarity'] ?? 0.0;
                $rankScore = $item['rank_score'] ?? 0.0;
                $rerankScore = $item['rerank_score'] ?? $rankScore;

                return [
                    'id' => $m->id,
                    'title' => $m->title,
                    'description' => mb_strcut((string) $m->description, 0, 200, 'UTF-8').(strlen((string) $m->description) > 200 ? '...' : ''),
                    'type' => $m->type->value,
                    'validation_status' => $m->validation_status->value,
                    'scope' => $m->scope->value,
                    'maturity' => $m->maturity?->value ?? 'provisional',
                    'similarity' => is_finite($similarity) ? round($similarity, 4) : 0.0,
                    'rank_score' => is_finite($rankScore) ? round($rankScore, 6) : 0.0,
                    'rerank_score' => is_finite($rerankScore) ? round($rerankScore, 4) : 0.0,
                    'score' => $m->recurrence_count,
                ];
            })->toArray(),
        ];
    }

    private function toolMemoryGet(array $args): array
    {
        $memory = $this->access()->memory($this->token, $args['id'] ?? '');

        if (! $memory) {
            return ['error' => 'Memória não encontrada'];
        }

        return [
            'id' => $memory->id,
            'title' => $memory->title,
            'description' => $memory->description,
            'type' => $memory->type->value,
            'stack' => $memory->stack,
            'scope' => $memory->scope->value,
            'validation_status' => $memory->validation_status->value,
            'validation_evidence' => $memory->validation_evidence,
            'official_reference' => $memory->official_reference,
            'recurrence_count' => $memory->recurrence_count,
            'created_at' => $memory->created_at->toIso8601String(),
            'updated_at' => $memory->updated_at->toIso8601String(),
        ];
    }

    private function toolMemoryRelated(array $args): array
    {
        $memory = $this->access()->memory($this->token, $args['id'] ?? '');

        if ($memory === null) {
            return ['error' => 'Memória não encontrada'];
        }

        $results = app(KnowledgeGraphQueryService::class)->relatedTo(
            $memory,
            (int) ($args['depth'] ?? 2),
            (int) ($args['limit'] ?? 20),
        );

        $format = $args['format'] ?? 'json';

        $output = [
            'memory_id' => $memory->id,
            'total' => count($results),
            'results' => collect($results)->map(fn (array $result) => [
                'id' => $result['memory']->id,
                'title' => $result['memory']->title,
                'type' => $result['memory']->type->value,
                'stack' => $result['memory']->stack,
                'scope' => $result['memory']->scope->value,
                'depth' => $result['depth'],
                'path' => $result['path'],
            ])->all(),
        ];

        if ($format === 'mermaid') {
            $output['mermaid'] = app(KnowledgeGraphQueryService::class)->renderMermaid($memory, $results);
        }

        return $output;
    }

    private function toolRelationExtractPropose(array $args): array
    {
        $source = $this->access()->memory($this->token, (string) ($args['source_memory_id'] ?? ''));
        $target = $this->access()->memory($this->token, (string) ($args['target_memory_id'] ?? ''));

        if ($source === null) {
            return ['error' => 'Memória de origem não encontrada (ou fora do escopo do token)'];
        }
        if ($target === null) {
            return ['error' => 'Memória de destino não encontrada (ou fora do escopo do token)'];
        }

        $hint = isset($args['relation_hint']) ? (string) $args['relation_hint'] : null;

        try {
            $result = app(RelationProposer::class)
                ->propose($source, $target, $hint);
        } catch (CurationFailedException $e) {
            return ['error' => 'Motor de curadoria indisponível: '.$e->getMessage()];
        } catch (\InvalidArgumentException $e) {
            return ['error' => $e->getMessage()];
        }

        return [
            'success' => true,
            ...$result,
            'message' => 'Relação proposta criada com status "proposed". Revisão humana required antes de entrar no knowledge graph.',
        ];
    }

    private function toolMemoryCreate(array $args): array
    {
        $allowedTypes = array_column(MemoryType::cases(), 'value');
        $allowedScopes = array_column(MemoryScope::cases(), 'value');

        $type = $args['type'] ?? null;
        $scope = $args['scope'] ?? $this->access()->defaultWriteScope($this->token)->value;

        if (trim((string) ($args['title'] ?? '')) === '' || trim((string) ($args['description'] ?? '')) === '') {
            return ['error' => 'title e description são obrigatórios'];
        }

        if (! in_array($type, $allowedTypes, true)) {
            return ['error' => 'Tipo inválido. Valores permitidos: '.implode(', ', $allowedTypes)];
        }

        if (! in_array($scope, $allowedScopes, true)) {
            return ['error' => 'Escopo inválido. Valores permitidos: '.implode(', ', $allowedScopes)];
        }

        if ($scope === MemoryScope::GLOBAL->value && ! $this->access()->canPublishGlobal($this->token)) {
            return ['error' => 'Apenas administradores podem criar memórias globais.'];
        }

        if (! $this->access()->isOperator($this->token)) {
            if ($this->access()->isPersonal($this->token) && $scope !== MemoryScope::PERSONAL->value) {
                return ['error' => 'Token pessoal só pode criar memórias no escopo personal.'];
            }
            if (! $this->access()->isPersonal($this->token) && $scope !== MemoryScope::PROJECT->value) {
                return ['error' => 'Token de projeto só pode criar memórias no escopo project.'];
            }
        }

        // Fast-Track (Curadoria v2 §2.1/§5.4): probe completo + zero-leak
        // promove direto a validated/project (ou personal). Qualquer requisito
        // faltando (ou segredo detectado) cai no Review Gate: pending.
        // Trilha A (fato externo): referência oficial + versão pinada +
        // probe de integração (exit 0 + hash). Sem pin, sem fast-track.
        $zeroLeak = app(CaptureSanitizer::class)
            ->sanitize($args['title']."\n".$args['description'], null)
            ->totalRedactions() === 0;
        $probeOk = ($args['probe_exit_code'] ?? null) === 0
            && trim((string) ($args['probe_output_hash'] ?? '')) !== '';
        $isLocalScope = in_array($scope, [MemoryScope::PROJECT->value, MemoryScope::PERSONAL->value], true);

        $track = null;
        if ($isLocalScope && $zeroLeak && $probeOk
            && trim((string) ($args['probe_platform'] ?? '')) !== '') {
            $track = 'probe';
        } elseif ($isLocalScope && $zeroLeak && $probeOk
            && trim((string) ($args['official_reference'] ?? '')) !== ''
            && trim((string) ($args['reference_version'] ?? '')) !== '') {
            $track = 'reference';
        }

        $evidence = $track === null ? null : array_filter([
            'track' => $track,
            'probe_exit_code' => 0,
            'probe_platform' => trim((string) ($args['probe_platform'] ?? '')) ?: null,
            'probe_output_hash' => trim((string) $args['probe_output_hash']),
            'reference_version' => $track === 'reference' ? trim((string) $args['reference_version']) : null,
            'validated_at' => now()->toIso8601String(),
        ], fn ($value) => $value !== null);

        $projectId = $scope === MemoryScope::PROJECT->value && ! $this->access()->isOperator($this->token)
            ? $this->access()->projectId($this->token)
            : null;
        $userId = $scope === MemoryScope::PERSONAL->value
            ? ($this->token?->user_id ?? auth()->id())
            : null;

        $memory = app(MemoryService::class)->create([
            'title' => $args['title'],
            'description' => $args['description'],
            'type' => $type,
            'stack' => $args['stack'] ?? null,
            'scope' => $scope,
            ...(($officialReference = trim((string) ($args['official_reference'] ?? ''))) !== ''
                ? ['official_reference' => $officialReference] : []),
            ...($track !== null ? [
                'validation_status' => 'validated',
                'validated_at' => now(),
                'validated_by' => "fast-track:{$track}",
                'validation_evidence' => $evidence,
            ] : []),
            'project_id' => $projectId,
            'user_id' => $userId,
        ]);

        return [
            'success' => true,
            'id' => $memory->id,
            'validation_status' => $memory->fresh()->validation_status->value,
            'message' => 'Memória criada com sucesso',
        ];
    }

    private function toolMemoryStats(): array
    {
        $memories = $this->access()->memories($this->token);

        return [
            'total' => (clone $memories)->count(),
            'by_type' => [
                'error' => (clone $memories)->where('type', 'error')->count(),
                'lesson' => (clone $memories)->where('type', 'lesson')->count(),
                'best_practice' => (clone $memories)->where('type', 'best_practice')->count(),
            ],
            'by_scope' => [
                'project' => (clone $memories)->where('scope', 'project')->count(),
                'personal' => (clone $memories)->where('scope', 'personal')->count(),
                'global' => (clone $memories)->where('scope', 'global')->count(),
            ],
            'top_stacks' => (clone $memories)->selectRaw('stack, COUNT(*) as count')
                ->whereNotNull('stack')
                ->groupBy('stack')
                ->orderByDesc('count')
                ->limit(5)
                ->get()
                ->toArray(),
        ];
    }

    private function toolMemoryUpdate(array $args): array
    {
        $memory = $this->access()->writableMemory($this->token, $args['id'] ?? '');

        if (! $memory) {
            return ['error' => 'Memória não encontrada'];
        }

        $data = [];

        foreach (['title', 'description', 'stack'] as $field) {
            if (array_key_exists($field, $args)) {
                $data[$field] = $args[$field];
            }
        }

        if (isset($args['type'])) {
            if (! in_array($args['type'], array_column(MemoryType::cases(), 'value'), true)) {
                return ['error' => 'Tipo inválido'];
            }
            $data['type'] = $args['type'];
        }

        if (isset($args['scope'])) {
            if (! in_array($args['scope'], array_column(MemoryScope::cases(), 'value'), true)) {
                return ['error' => 'Escopo inválido'];
            }
            if ($args['scope'] === MemoryScope::GLOBAL->value && ! $this->access()->canPublishGlobal($this->token)) {
                return ['error' => 'Apenas administradores podem promover memórias para o escopo global.'];
            }
            $data['scope'] = $args['scope'];
        }

        if ($data === []) {
            return ['error' => 'Nenhum campo para atualizar'];
        }

        app(MemoryService::class)->update($memory, $data);

        return ['success' => true, 'id' => $memory->id, 'message' => 'Memória atualizada'];
    }

    private function toolMemoryValidate(array $args): array
    {
        $memory = $this->access()->writableMemory($this->token, $args['id'] ?? '');

        if (! $memory) {
            return ['error' => 'Memória não encontrada'];
        }

        app(MemoryService::class)->validate($memory);

        return ['success' => true, 'id' => $memory->id, 'validation_status' => 'validated'];
    }

    private function toolMemoryPromote(array $args): array
    {
        $memory = $this->access()->memory($this->token, $args['id'] ?? '');

        if (! $memory) {
            return ['error' => 'Memória não encontrada'];
        }

        if (! $this->access()->canPublishGlobal($this->token)) {
            return ['error' => 'Apenas administradores podem promover memórias para o escopo global.'];
        }

        try {
            app(MemoryService::class)->promoteToGlobal($memory);
        } catch (\InvalidArgumentException $e) {
            return ['error' => 'A memória precisa estar validada antes de promover a global'];
        }

        return ['success' => true, 'id' => $memory->id, 'scope' => 'global'];
    }

    private function toolMemoryDelete(array $args): array
    {
        $memory = $this->access()->writableMemory($this->token, $args['id'] ?? '');

        if (! $memory) {
            return ['error' => 'Memória não encontrada'];
        }

        $guard = app(ConfirmationGuard::class);
        $token = $args['confirmation_token'] ?? null;
        $actorId = $this->token?->id ?? 'stdio';

        if ($token !== null) {
            if (! $guard->consume('memory_delete', $memory->id, $token, $actorId)) {
                return ['error' => 'Token de confirmação inválido ou expirado. Repita a operação sem token para obter um novo.'];
            }

            app(MemoryService::class)->delete($memory);

            return ['success' => true, 'id' => $memory->id, 'message' => 'Memória removida (soft-delete, recuperável).'];
        }

        return $guard->challenge('memory_delete', $memory->id, [
            'title' => $memory->title,
            'type' => $memory->type->value,
            'stack' => $memory->stack,
            'recurrence_count' => $memory->recurrence_count,
            'validation_status' => $memory->validation_status->value,
        ], $actorId);
    }

    private function toolHubBriefing(array $args): array
    {
        $isOperator = $this->access()->isOperator($this->token);
        $isPersonal = $this->access()->isPersonal($this->token);

        $projectId = (! $isOperator && ! $isPersonal)
            ? $this->access()->projectId($this->token)
            : null;
        $personalUserId = $isPersonal
            ? $this->access()->personalUserId($this->token)
            : null;

        return app(HubBriefingService::class)->briefing(
            $args['stack'] ?? null,
            $args['description'] ?? null,
            $projectId,
            $personalUserId,
        );
    }

    private function resolveHarness(mixed $value): ?HarnessType
    {
        return HarnessType::tryFrom(is_string($value) ? $value : '');
    }

    private function toolHarnessPaths(array $args): array
    {
        $harness = $this->resolveHarness($args['harness'] ?? null);

        if ($harness === null) {
            return ['error' => 'Harness inválido'];
        }

        return [
            'harness' => $harness->value,
            'recommended_paths' => $harness->recommendedPaths(),
            'machine_paths' => $harness->machinePaths(),
            'project_paths' => $harness->projectPaths(),
            'skill_directories' => $harness->skillDirectories(),
            'note' => 'Leia os arquivos que existirem e envie via harness_capture como [{path, content}].',
        ];
    }

    private function toolHarnessCapture(array $args): array
    {
        $harness = $this->resolveHarness($args['harness'] ?? null);

        if ($harness === null) {
            return ['error' => 'Harness inválido'];
        }

        $files = $args['files'] ?? null;

        if (! is_array($files) || $files === []) {
            return ['error' => 'files é obrigatório (lista de {path, content})'];
        }

        $scope = isset($args['scope']) ? HarnessScope::tryFrom((string) $args['scope']) : null;
        if (isset($args['scope']) && $scope === null) {
            return ['error' => 'Escopo de harness inválido. Use: machine, project ou hybrid.'];
        }

        $projectId = ($scope !== HarnessScope::MACHINE && $this->token?->project_id !== null)
            ? $this->token->project_id
            : null;

        try {
            $profile = app(HarnessProfileService::class)->capture(
                harness: $harness,
                files: $files,
                name: $args['name'] ?? 'default',
                description: $args['description'] ?? null,
                owner: $this->token?->user,
                scope: $scope,
                projectId: $projectId,
            );
        } catch (\InvalidArgumentException $e) {
            return ['error' => $e->getMessage()];
        }

        $redacted = collect($profile->files)
            ->filter(fn ($f) => ! empty($f['redactions']))
            ->pluck('path')
            ->values()
            ->all();

        return [
            'success' => true,
            'harness' => $profile->harness->value,
            'scope' => ($profile->scope ?? HarnessScope::HYBRID)->value,
            'name' => $profile->name,
            'version' => $profile->version,
            'bundle_hash' => $profile->bundle_hash,
            'files_stored' => count($profile->files),
            'files_with_redactions' => $redacted,
            'message' => 'Configuração salva. Segredos foram redigidos automaticamente.',
        ];
    }

    private function toolHarnessList(): array
    {
        return [
            'profiles' => $this->access()->harnessProfiles($this->token)->orderBy('harness')->orderBy('name')
                ->get()
                ->map(fn ($p) => [
                    'harness' => $p->harness->value,
                    'scope' => ($p->scope ?? HarnessScope::HYBRID)->value,
                    'name' => $p->name,
                    'version' => $p->version,
                    'files' => count($p->files),
                    'updated_at' => $p->updated_at->toIso8601String(),
                ])->all(),
        ];
    }

    private function toolHarnessProvision(array $args): array
    {
        $harness = $this->resolveHarness($args['harness'] ?? null);

        if ($harness === null) {
            return ['error' => 'Harness inválido'];
        }

        $profile = $this->access()->harnessProfiles($this->token)->where('harness', $harness->value)
            ->where('name', $args['name'] ?? 'default')
            ->first();

        if ($profile === null) {
            return ['error' => 'Perfil não encontrado. Capture a configuração primeiro com harness_capture.'];
        }

        $layer = isset($args['layer']) ? (string) $args['layer'] : null;

        return app(HarnessProfileService::class)->provisionPlan($profile, $layer);
    }

    private function toolHarnessExportBundle(array $args): array
    {
        $harness = $this->resolveHarness($args['harness'] ?? null);

        if ($harness === null) {
            return ['error' => 'Harness inválido'];
        }

        $profile = $this->access()->harnessProfiles($this->token)
            ->with('project:id,slug')
            ->where('harness', $harness->value)
            ->where('name', $args['name'] ?? 'default')
            ->first();

        if ($profile === null) {
            return ['error' => 'Perfil não encontrado. Capture a configuração primeiro com harness_capture.'];
        }

        return app(HarnessProfileService::class)->exportBundle($profile);
    }

    private function toolHarnessImportBundle(array $args): array
    {
        $bundle = $args['bundle'] ?? null;

        if (! is_array($bundle)) {
            return ['error' => 'bundle deve ser um objeto JSON válido (schema dev-memory.harness-bundle.v1).'];
        }

        try {
            $profile = app(HarnessProfileService::class)->importBundle(
                bundle: $bundle,
                owner: $this->token?->user,
                overrideName: isset($args['name']) ? (string) $args['name'] : null,
                projectId: $this->token?->project_id,
            );
        } catch (\InvalidArgumentException $e) {
            return ['error' => $e->getMessage()];
        }

        return [
            'success' => true,
            'harness' => $profile->harness->value,
            'scope' => ($profile->scope ?? HarnessScope::HYBRID)->value,
            'name' => $profile->name,
            'version' => $profile->version,
            'bundle_hash' => $profile->bundle_hash,
            'files_stored' => count($profile->files),
            'message' => 'Bundle importado e validado com sucesso.',
        ];
    }

    private function toolHarnessInstallerScript(array $args): array
    {
        $harness = $this->resolveHarness($args['harness'] ?? null);

        if ($harness === null) {
            return ['error' => 'Harness inválido'];
        }

        $profile = $this->access()->harnessProfiles($this->token)->where('harness', $harness->value)
            ->where('name', $args['name'] ?? 'default')
            ->first();

        if ($profile === null) {
            return ['error' => 'Perfil não encontrado. Capture a configuração primeiro com harness_capture.'];
        }

        $generator = app(HarnessInstallerGenerator::class);

        return [
            'harness' => $harness->value,
            'name' => $profile->name,
            'version' => $profile->version,
            'script' => $generator->generateScript($profile),
        ];
    }

    private function toolHarnessHookScript(array $args): array
    {
        $harness = $this->resolveHarness($args['harness'] ?? null);

        if ($harness === null) {
            return ['error' => 'Harness inválido'];
        }

        $mcpUrl = $args['mcp_url'] ?? 'https://devmemory.fssdev.com.br/api/mcp';
        $hookType = $args['hook_type'] ?? 'capture';
        $generator = app(HarnessHookGenerator::class);

        $script = $hookType === 'preflight'
            ? $generator->generatePreflightHookScript($harness, $mcpUrl)
            : $generator->generateHookScript($harness, $mcpUrl);

        $paths = $hookType === 'preflight'
            ? $harness->preflightHookPaths()
            : $harness->hookPaths();

        return [
            'harness' => $harness->value,
            'hook_type' => $hookType,
            'hook_paths' => $paths,
            'script' => $script,
        ];
    }

    private function toolProjectCoupleCheck(array $args): array
    {
        if ($this->token === null) {
            return [
                'verified' => true,
                'status' => 'local_operator',
                'message' => 'Transporte stdio local ativo como operador do Dev Memory Hub.',
            ];
        }

        $repoInput = trim((string) ($args['repository_url'] ?? ''));
        if ($repoInput === '') {
            return ['error' => 'repository_url é obrigatório para o crosscheck de acoplamento.'];
        }

        $check = $this->token->verifyRepositoryHandshake($repoInput, autoBindIfEmpty: true);

        if ($check['status'] === 'verified') {
            $freshToken = $this->token->fresh(['project']);

            return [
                'verified' => true,
                'status' => 'verified',
                'token_name' => $freshToken->name,
                'scope' => $freshToken->effectiveScope()->value,
                'project' => $freshToken->project?->slug,
                'repository' => $freshToken->project?->repository_slug ?? $check['reported_repository'],
                'repository_url' => $freshToken->project?->repository_url,
                'strict_repo_check' => (bool) $freshToken->strict_repo_check,
                'coupled_at' => $freshToken->coupled_at?->toIso8601String(),
                'branch' => isset($args['branch']) ? (string) $args['branch'] : null,
                'client' => isset($args['client']) ? (string) $args['client'] : null,
                'message' => 'Acoplamento MCP verificado com sucesso! Repositório GitHub e token conferem.',
            ];
        }

        $isProjectScope = $this->token->effectiveScope() === TokenScope::PROJECT;

        return match ($check['status']) {
            'mismatch' => [
                'verified' => false,
                'status' => 'mismatch',
                'strict_blocked' => (bool) $check['blocked'],
                'token_name' => $this->token->name,
                'project' => $isProjectScope ? $this->token->project?->slug : null,
                'expected_repository' => $check['bound_repository'],
                'detected_repository' => $check['reported_repository'],
                'message' => "ALERTA DE CROSSCHECK: O token '{$this->token->name}' pertence ao repositório '{$check['bound_repository']}', mas foi acionado em '{$check['reported_repository']}'.",
            ],
            'invalid_header' => [
                'verified' => false,
                'status' => 'invalid_header',
                'strict_blocked' => (bool) $check['blocked'],
                'token_name' => $this->token->name,
                'project' => $isProjectScope ? $this->token->project?->slug : null,
                'expected_repository' => $check['bound_repository'],
                'detected_repository' => null,
                'message' => "Formato de repositório inválido no crosscheck do token '{$this->token->name}'. Use 'owner/repo' ou uma URL GitHub válida para '{$check['bound_repository']}'.",
            ],
            'unlinked' => [
                'verified' => false,
                'status' => 'unlinked',
                'strict_blocked' => (bool) $check['blocked'],
                'token_name' => $this->token->name,
                'scope' => $this->token->effectiveScope()->value,
                'project' => $isProjectScope ? $this->token->project?->slug : null,
                'expected_repository' => null,
                'detected_repository' => $check['reported_repository'],
                'message' => "Token '{$this->token->name}' não possui repositório GitHub vinculado para crosscheck.",
            ],
            'pending' => [
                'verified' => false,
                'status' => 'pending',
                'strict_blocked' => (bool) $check['blocked'],
                'token_name' => $this->token->name,
                'project' => $isProjectScope ? $this->token->project?->slug : null,
                'expected_repository' => $check['bound_repository'],
                'detected_repository' => null,
                'message' => "Crosscheck pendente para o token '{$this->token->name}': informe um repositório GitHub válido correspondente a '{$check['bound_repository']}'.",
            ],
            default => [
                'verified' => false,
                'status' => 'unverified',
                'strict_blocked' => (bool) ($check['blocked'] ?? false),
                'token_name' => $this->token->name,
                'project' => $isProjectScope ? $this->token->project?->slug : null,
                'expected_repository' => $check['bound_repository'] ?? null,
                'detected_repository' => $check['reported_repository'] ?? null,
                'message' => "Acoplamento não pôde ser verificado para o token '{$this->token->name}'.",
            ],
        };
    }

    private function toolMemoryIngest(array $args): array
    {
        $content = $args['content'] ?? '';

        if (trim($content) === '') {
            return ['error' => 'content é obrigatório'];
        }

        $isOperator = $this->access()->isOperator($this->token);
        $isPersonal = $this->access()->isPersonal($this->token);

        $capture = app(CaptureService::class)->ingest(
            rawContent: $content,
            sourceSystem: $args['source'] ?? 'mcp',
            triggerEvent: $args['trigger'] ?? null,
            sourceProject: $args['project'] ?? null,
            projectId: (! $isOperator && ! $isPersonal) ? $this->access()->projectId($this->token) : null,
            userId: $isPersonal ? $this->access()->personalUserId($this->token) : null,
            scope: $isPersonal ? MemoryScope::PERSONAL->value : MemoryScope::PROJECT->value,
        );

        if ($capture->wasRecentlyCreated) {
            CurateCaptureJob::dispatch($capture);
        }

        return [
            'capture_id' => $capture->id,
            'status' => $capture->status->value,
            'deduplicated' => ! $capture->wasRecentlyCreated,
            'message' => $capture->wasRecentlyCreated
                ? 'Captura recebida e enfileirada para curadoria.'
                : 'Captura idêntica já existente — ignorada (idempotência).',
        ];
    }

    private function toolSkillSearch(array $args): array
    {
        $query = (string) ($args['query'] ?? '');
        $scope = isset($args['scope']) ? (string) $args['scope'] : null;
        $limit = (int) ($args['limit'] ?? 10);

        return ['results' => app(SkillSearchService::class)->search($query, $scope, $limit)];
    }

    private function toolSkillFetch(array $args): array
    {
        $slug = (string) ($args['slug'] ?? '');
        $version = isset($args['version']) ? (string) $args['version'] : null;
        $found = app(SkillSearchService::class)->fetch($slug, $version);

        return $found ?? ['error' => "Skill não encontrada: {$slug}"];
    }

    private function toolSkillScopes(): array
    {
        $grouped = [];

        foreach (Skill::query()->where('status', SkillStatus::PUBLISHED)->get() as $skill) {
            $scope = $skill->scope instanceof SkillScope ? $skill->scope->value : (string) $skill->scope;
            $grouped[$scope][] = [
                'slug' => $skill->slug,
                'name' => $skill->name,
                'version' => $skill->version,
            ];
        }

        return ['scopes' => $grouped];
    }

    private function response(int|string|null $id, array $result): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ];
    }

    private function errorResponse(int|string|null $id, string $message, int $code): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ];
    }

    private function access(): McpAccessPolicy
    {
        return app(McpAccessPolicy::class);
    }

    private function visibilityFilters(): array
    {
        return $this->access()->visibilityFilters($this->token);
    }

    /**
     * Catálogo estruturado de todas as tools MCP registradas no servidor,
     * usado pela UI de documentação para garantir paridade 1:1 com o código.
     *
     * @return list<array<string, mixed>>
     */
    public function toolCatalog(): array
    {
        $meta = [
            'memory_list' => ['category' => 'Leitura & Grafo Causal', 'permission' => 'Qualquer token', 'when' => 'Listar e filtrar memórias recentes por tipo, escopo ou stack.', 'example' => ['type' => 'error', 'stack' => 'Laravel', 'limit' => 10]],
            'memory_search' => ['category' => 'Leitura & Grafo Causal', 'permission' => 'Qualquer token', 'when' => 'Busca híbrida (lexical + vetorial pgvector + RRF + reranker) antes de implementar ou debugar.', 'example' => ['query' => 'CSRF token mismatch Livewire', 'limit' => 5]],
            'memory_get' => ['category' => 'Leitura & Grafo Causal', 'permission' => 'Qualquer token', 'when' => 'Obter o conteúdo integral, evidências e referência oficial de uma memória por UUID.', 'example' => ['id' => '01950000-0000-7000-8000-000000000001']],
            'memory_related' => ['category' => 'Leitura & Grafo Causal', 'permission' => 'Qualquer token', 'when' => 'Navegar no Knowledge Graph causal (até 3 saltos) para ver causas, soluções e dependências.', 'example' => ['id' => '01950000-0000-7000-8000-000000000001', 'depth' => 2, 'format' => 'json']],
            'memory_stats' => ['category' => 'Leitura & Grafo Causal', 'permission' => 'Qualquer token', 'when' => 'Consultar totais visíveis ao token por tipo, escopo e top stacks.', 'example' => (object) []],
            'relation_extract_propose' => ['category' => 'Leitura & Grafo Causal', 'permission' => 'Qualquer token (revisão admin)', 'when' => 'Propor ligação semântica via IA entre duas memórias (nasce proposed até aprovação humana).', 'example' => ['source_memory_id' => '<uuid-origem>', 'target_memory_id' => '<uuid-destino>', 'relation_hint' => 'resolves']],
            'memory_create' => ['category' => 'Escrita & Governança', 'permission' => 'Escopo do token (global=admin)', 'when' => 'Registrar diretamente uma memória estruturada (suporta fast-track com probe/referência oficial).', 'example' => ['title' => 'Timeout no pgvector', 'description' => 'Ajustar HNSW ef_search', 'type' => 'lesson', 'stack' => 'PostgreSQL']],
            'memory_update' => ['category' => 'Escrita & Governança', 'permission' => 'Escrita no escopo do token', 'when' => 'Corrigir ou enriquecer campos de uma memória pertencente ao escopo do token.', 'example' => ['id' => '<uuid>', 'stack' => 'Laravel 13']],
            'memory_validate' => ['category' => 'Escrita & Governança', 'permission' => 'Escrita no escopo do token', 'when' => 'Marcar memória do escopo como validada após verificação prática.', 'example' => ['id' => '<uuid>']],
            'memory_promote' => ['category' => 'Escrita & Governança', 'permission' => 'Somente Admin Global', 'when' => 'Promover memória validada para escopo global compartilhado entre todos os tokens.', 'example' => ['id' => '<uuid>']],
            'memory_delete' => ['category' => 'Escrita & Governança', 'permission' => 'Destrutiva 2-Fases', 'when' => 'Soft-delete seguro: 1ª chamada gera preview + confirmation_token; 2ª chamada confirma.', 'example' => ['id' => '<uuid>', 'confirmation_token' => '<token-24-chars>']],
            'hub_briefing' => ['category' => 'Inteligência & Curadoria', 'permission' => 'Qualquer token', 'when' => 'Consulta preventiva obrigatória ANTES de planejar/codar: riscos, padrões, lições e conexões do grafo.', 'example' => ['stack' => 'Laravel', 'description' => 'Implementar autenticação MCP por token']],
            'memory_ingest' => ['category' => 'Inteligência & Curadoria', 'permission' => 'Qualquer token', 'when' => 'Ingerir evento bruto (bug resolvido, decisão); sanitiza segredos, deduplica e cura via fila.', 'example' => ['content' => 'Erro X resolvido aplicando Y...', 'source' => 'antigravity', 'trigger' => 'bug_resolved']],
            'harness_paths' => ['category' => 'Portabilidade de Harness', 'permission' => 'Qualquer token', 'when' => 'Descobrir os arquivos de config recomendados para capturar de um CLI (claude-code, codex, antigravity, hermes).', 'example' => ['harness' => 'antigravity']],
            'harness_capture' => ['category' => 'Portabilidade de Harness', 'permission' => 'Qualquer token (dono)', 'when' => 'Enviar arquivos de configuração do harness para o hub (segredos são redigidos automaticamente).', 'example' => ['harness' => 'antigravity', 'name' => 'default', 'files' => [['path' => 'AGENTS.md', 'content' => '...']]]],
            'harness_list' => ['category' => 'Portabilidade de Harness', 'permission' => 'Perfis do usuário', 'when' => 'Listar perfis de harness salvos e versões disponíveis.', 'example' => (object) []],
            'harness_provision' => ['category' => 'Portabilidade de Harness', 'permission' => 'Perfis do usuário', 'when' => 'Obter plano passo-a-passo (write_file + notas) para replicar um perfil em máquina limpa ou projeto.', 'example' => ['harness' => 'antigravity', 'name' => 'default', 'layer' => 'all']],
            'harness_export_bundle' => ['category' => 'Portabilidade de Harness', 'permission' => 'Perfis do usuário', 'when' => 'Exportar o Bundle JSON portátil (camadas + checksum SHA-256) para portar entre hubs/máquinas.', 'example' => ['harness' => 'antigravity', 'name' => 'default']],
            'harness_import_bundle' => ['category' => 'Portabilidade de Harness', 'permission' => 'Qualquer token (dono)', 'when' => 'Importar um Bundle JSON portátil validando checksum SHA-256 e sanitizando segredos.', 'example' => ['bundle' => ['schema' => 'dev-memory.harness-bundle.v1', 'harness' => 'antigravity', 'files' => [['path' => 'AGENTS.md', 'content' => '# Regras']]]]],
            'harness_installer_script' => ['category' => 'Portabilidade de Harness', 'permission' => 'Perfis do usuário', 'when' => 'Gerar script Bash idempotente para provisionar o harness em outra máquina.', 'example' => ['harness' => 'antigravity', 'name' => 'default']],
            'harness_hook_script' => ['category' => 'Portabilidade de Harness', 'permission' => 'Qualquer token', 'when' => 'Gerar script de hook (capture pós-execução ou preflight preventivo) para o harness.', 'example' => ['harness' => 'claude-code', 'hook_type' => 'capture']],
            'project_couple_check' => ['category' => 'Portabilidade de Harness', 'permission' => 'Qualquer token', 'when' => 'Validar o acoplamento (crosscheck) entre o git remote origin local e o repositório GitHub vinculado ao token.', 'example' => ['repository_url' => 'https://github.com/org/meu-projeto', 'branch' => 'main', 'client' => 'antigravity']],
            'skill_search' => ['category' => 'Catálogo de Skills', 'permission' => 'Qualquer token', 'when' => 'Buscar skills publicadas por palavra-chave e tier (retorna apenas metadados leves).', 'example' => ['query' => 'laravel', 'scope' => 'global', 'limit' => 10]],
            'skill_fetch' => ['category' => 'Catálogo de Skills', 'permission' => 'Qualquer token', 'when' => 'Carregar o SKILL.md completo de uma skill específica sob demanda.', 'example' => ['slug' => 'laravel-best-practices']],
            'skill_scopes' => ['category' => 'Catálogo de Skills', 'permission' => 'Qualquer token', 'when' => 'Listar todas as skills publicadas agrupadas por tier (project/shared/global/team/hub).', 'example' => (object) []],
        ];

        $catalog = [];

        foreach ($this->tools as $name => $definition) {
            $schema = $definition['inputSchema'] ?? [];
            $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
            $info = $meta[$name] ?? [
                'category' => 'Outros',
                'permission' => 'Qualquer token',
                'when' => $definition['description'] ?? '',
                'example' => (object) [],
            ];

            $params = [];
            foreach ($properties as $paramName => $paramSpec) {
                $params[] = [
                    'name' => $paramName,
                    'type' => (string) ($paramSpec['type'] ?? 'any'),
                    'required' => in_array($paramName, $required, true),
                    'default' => $paramSpec['default'] ?? null,
                    'enum' => $paramSpec['enum'] ?? null,
                    'description' => (string) ($paramSpec['description'] ?? ''),
                ];
            }

            $catalog[] = [
                'name' => $name,
                'category' => $info['category'],
                'permission' => $info['permission'],
                'description' => (string) ($definition['description'] ?? ''),
                'when' => $info['when'],
                'params' => $params,
                'example_payload' => json_encode([
                    'jsonrpc' => '2.0',
                    'method' => 'tools/call',
                    'params' => [
                        'name' => $name,
                        'arguments' => $info['example'],
                    ],
                    'id' => 1,
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ];
        }

        return $catalog;
    }
}
