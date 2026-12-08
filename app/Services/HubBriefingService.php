<?php

namespace App\Services;

use App\Enums\MemoryType;
use App\Enums\SkillScope;
use App\Enums\SkillStatus;
use App\Enums\ValidationStatus;
use App\Models\Memory;
use App\Models\Project;
use App\Models\Skill;
use App\Services\KnowledgeGraph\KnowledgeGraphQueryService;
use App\Services\Search\MemorySearchService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Preventive consultation (Graph RAG): given a context (stack + description),
 * returns the accumulated knowledge relevant BEFORE implementation — known risks,
 * approved patterns, related lessons, recurring problems, knowledge graph relations,
 * and published skills. Deterministic and fast so it fits the planning moment.
 */
class HubBriefingService
{
    public function __construct(
        private ?MemorySearchService $searchService = null,
        private ?KnowledgeGraphQueryService $graphQueryService = null,
    ) {
        $this->searchService ??= app(MemorySearchService::class);
        $this->graphQueryService ??= app(KnowledgeGraphQueryService::class);
    }

    public function briefing(
        ?string $stack = null,
        ?string $description = null,
        ?string $visibleProjectId = null,
        ?int $visiblePersonalUserId = null,
    ): array {
        $risks = $this->format(
            $this->visible($this->validated($stack), $visibleProjectId, $visiblePersonalUserId)->where('type', MemoryType::ERROR)
                ->orderByDesc('recurrence_count')->limit(8)->get()
        );

        $patterns = $this->format(
            $this->visible($this->validated($stack), $visibleProjectId, $visiblePersonalUserId)->where('type', MemoryType::BEST_PRACTICE)
                ->orderByDesc('recurrence_count')->limit(8)->get()
        );

        $lessons = $this->format(
            $this->visible($this->validated($stack), $visibleProjectId, $visiblePersonalUserId)->where('type', MemoryType::LESSON)
                ->orderByDesc('recurrence_count')->limit(8)->get()
        );

        $related = $this->format($this->matchDescription($description, $visibleProjectId, $stack, $visiblePersonalUserId));

        $graphInsights = $this->extractGraphInsights([...$risks, ...$patterns, ...$lessons, ...$related]);

        $totalMemories = count($risks) + count($patterns) + count($lessons) + count($related);

        return [
            'context' => ['stack' => $stack, 'description' => $description],
            'total_memories' => $totalMemories,
            'known_risks' => $risks,
            'approved_patterns' => $patterns,
            'relevant_lessons' => $lessons,
            'related_to_description' => $related,
            'graph_insights' => $graphInsights,
            'skills' => $this->skills($stack, $visibleProjectId, $visiblePersonalUserId),
            'summary' => sprintf(
                '%d risco(s) conhecido(s), %d padrão(ões) aprovado(s), %d lição(ões) relevante(s)%s%s.',
                count($risks),
                count($patterns),
                count($lessons),
                $stack ? " para {$stack}" : '',
                count($graphInsights) > 0 ? sprintf(', %d conexão(ões) no grafo', count($graphInsights)) : '',
            ),
        ];
    }

    private function validated(?string $stack): Builder
    {
        return Memory::query()
            ->where('validation_status', ValidationStatus::VALIDATED)
            // Curadoria v2 §5.3: alvo de aresta `supersedes` validada nunca
            // entra no briefing, mesmo se ainda estiver `validated` (a
            // transição p/ superseded é defesa em profundidade, não pré-req).
            ->whereNotExists(fn ($sub) => $sub
                ->selectRaw('1')
                ->from('knowledge_edges')
                ->join('knowledge_nodes', 'knowledge_nodes.id', '=', 'knowledge_edges.target_node_id')
                ->whereColumn('knowledge_nodes.memory_id', 'memories.id')
                ->where('knowledge_edges.relation_type', 'supersedes')
                ->where('knowledge_edges.status', 'validated'))
            ->when($stack, fn (Builder $q, string $s) => $q->where('stack', 'like', "%{$s}%"));
    }

    private function matchDescription(
        ?string $description,
        ?string $visibleProjectId,
        ?string $stack = null,
        ?int $visiblePersonalUserId = null,
    ): Collection {
        if ($description === null || trim($description) === '') {
            return collect();
        }

        $found = collect();

        // 1. Tenta busca híbrida semântica/lexical se o searchService estiver disponível
        if ($this->searchService !== null) {
            try {
                $filters = array_filter([
                    'visible_project_id' => $visibleProjectId,
                    'visible_personal_user_id' => $visiblePersonalUserId,
                    'stack' => $stack,
                ]);
                $searchResult = $this->searchService->search($description, $filters, limit: 8);
                $found = collect($searchResult['results'] ?? [])
                    ->map(fn ($item) => is_array($item) ? ($item['memory'] ?? null) : $item)
                    ->filter(fn ($m) => $m instanceof Memory && $m->validation_status === ValidationStatus::VALIDATED);
            } catch (\Throwable) {
                // Degradação graciosa para busca léxica direta
            }
        }

        // 2. Mescla com busca léxica por termos para garantir cobertura de palavras-chave exatas
        $terms = collect(preg_split('/\s+/', $description))
            ->map(fn ($t) => trim($t))
            ->filter(fn ($t) => mb_strlen($t) >= 4)
            ->take(6);

        if ($terms->isNotEmpty()) {
            $lexical = $this->visible($this->validated(null)
                ->where(function (Builder $q) use ($terms) {
                    foreach ($terms as $term) {
                        $q->orWhere('title', 'like', "%{$term}%")
                            ->orWhere('description', 'like', "%{$term}%");
                    }
                })
                ->orderByDesc('recurrence_count')
                ->limit(8), $visibleProjectId, $visiblePersonalUserId)
                ->get();

            $found = $found->concat($lexical)->unique('id')->take(8);
        }

        // Curadoria v2 §5.3: a busca híbrida não passa por validated(),
        // então alvos de `supersedes` validado são removidos aqui também.
        if ($found->isNotEmpty()) {
            $supersededIds = Memory::query()
                ->whereIn('id', $found->pluck('id'))
                ->whereExists(fn ($sub) => $sub
                    ->selectRaw('1')
                    ->from('knowledge_edges')
                    ->join('knowledge_nodes', 'knowledge_nodes.id', '=', 'knowledge_edges.target_node_id')
                    ->whereColumn('knowledge_nodes.memory_id', 'memories.id')
                    ->where('knowledge_edges.relation_type', 'supersedes')
                    ->where('knowledge_edges.status', 'validated'))
                ->pluck('id');

            $found = $found->reject(fn (Memory $m) => $supersededIds->contains($m->id))->values();
        }

        return $found;
    }

    private function extractGraphInsights(array $formattedMemories): array
    {
        if ($this->graphQueryService === null || empty($formattedMemories)) {
            return [];
        }

        $insights = [];
        $ids = collect($formattedMemories)->pluck('id')->unique()->take(5);

        foreach ($ids as $id) {
            $memory = Memory::find($id);
            if (! $memory) {
                continue;
            }

            try {
                $related = $this->graphQueryService->relatedTo($memory, depth: 2, limit: 3);
                foreach ($related as $rel) {
                    $targetMem = $rel['memory'] ?? null;
                    if (! $targetMem) {
                        continue;
                    }

                    foreach ($rel['path'] ?? [] as $segment) {
                        $insights[] = [
                            'source_id' => $memory->id,
                            'source_title' => $memory->title,
                            'relation' => $segment['relation'] ?? 'related_to',
                            'direction' => $segment['direction'] ?? 'outgoing',
                            'target_id' => $targetMem->id,
                            'target_title' => $targetMem->title,
                            'target_stack' => $targetMem->stack,
                            'confidence' => $segment['confidence'] ?? 1.0,
                        ];
                    }
                }
            } catch (\Throwable) {
                // Tolerante a falhas na consulta de grafos
            }
        }

        return collect($insights)->unique(fn ($item) => $item['source_id'].'-'.$item['target_id'].'-'.$item['relation'])->values()->all();
    }

    private function visible(Builder $query, ?string $projectId, ?int $personalUserId = null): Builder
    {
        if ($personalUserId !== null) {
            return $query->where(function (Builder $query) use ($personalUserId) {
                $query->where('scope', 'global')
                    ->orWhere(fn (Builder $query) => $query->where('scope', 'personal')->where('user_id', $personalUserId));
            });
        }

        if ($projectId === null) {
            return $query;
        }

        return $query->where(function (Builder $query) use ($projectId) {
            $query->where('scope', 'global')
                ->orWhere(fn (Builder $query) => $query->where('scope', 'project')->where('project_id', $projectId));
        });
    }

    private function skills(?string $stack, ?string $visibleProjectId = null, ?int $visiblePersonalUserId = null): array
    {
        $projectSlug = $visibleProjectId !== null ? Project::find($visibleProjectId)?->slug : null;

        return Skill::where('status', SkillStatus::PUBLISHED)
            ->get()
            ->filter(function (Skill $skill) use ($visibleProjectId, $visiblePersonalUserId, $projectSlug) {
                $scope = $skill->scope instanceof SkillScope ? $skill->scope->value : (string) $skill->scope;

                if ($visiblePersonalUserId !== null) {
                    return $scope === SkillScope::GLOBAL->value;
                }

                if ($visibleProjectId !== null) {
                    if ($scope === SkillScope::GLOBAL->value) {
                        return true;
                    }

                    $projects = is_array($skill->projects) ? $skill->projects : [];

                    return $projectSlug !== null
                        && in_array($scope, [SkillScope::PROJECT->value, SkillScope::SHARED->value], true)
                        && in_array($projectSlug, $projects, true);
                }

                return true;
            })
            ->filter(function (Skill $skill) use ($stack) {
                if ($stack === null) {
                    return true;
                }

                foreach ($skill->manifest['activation']['technologies'] ?? [] as $tech) {
                    if (stripos($tech, $stack) !== false || stripos($stack, $tech) !== false) {
                        return true;
                    }
                }

                return false;
            })
            ->map(fn (Skill $s) => ['slug' => $s->slug, 'name' => $s->name, 'version' => $s->version])
            ->values()
            ->toArray();
    }

    private function format(Collection $memories): array
    {
        return $memories->map(fn (Memory $m) => [
            'id' => $m->id,
            'title' => $m->title,
            'stack' => $m->stack,
            'recurrence' => $m->recurrence_count,
            'reference' => $m->official_reference,
        ])->values()->toArray();
    }
}
