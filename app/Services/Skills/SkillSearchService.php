<?php

namespace App\Services\Skills;

use App\Enums\SkillScope;
use App\Enums\SkillStatus;
use App\Models\Skill;

/**
 * Busca e entrega sob demanda de skills publicadas.
 * `search()` retorna apenas metadados; `fetch()` retorna o SKILL.md completo.
 */
class SkillSearchService
{
    /**
     * @return list<array<string, mixed>>
     */
    public function search(string $query, ?string $scope = null, int $limit = 10): array
    {
        $limit = max(1, min($limit, 50));

        $builder = Skill::query()->where('status', SkillStatus::PUBLISHED);

        if ($scope !== null && $scope !== '') {
            $builder->where('scope', $scope);
        }

        $term = trim($query);

        if ($term !== '') {
            $like = '%'.mb_strtolower($term).'%';

            $builder->where(function ($where) use ($like) {
                $where->whereRaw('lower(name) like ?', [$like])
                    ->orWhereRaw('lower(slug) like ?', [$like]);
            });
        }

        return $builder->orderBy('name')->limit($limit)->get()->map(function (Skill $skill) {
            return [
                'slug' => $skill->slug,
                'name' => $skill->name,
                'version' => $skill->version,
                'scope' => $skill->scope instanceof SkillScope ? $skill->scope->value : (string) $skill->scope,
                'status' => $skill->status instanceof SkillStatus ? $skill->status->value : (string) $skill->status,
                'description' => (string) ($skill->manifest['description'] ?? $skill->manifest['title'] ?? ''),
                'classification' => $skill->classification,
            ];
        })->all();
    }

    /**
     * @return array{slug: string, version: string|null, path: string, content: string}|null
     */
    public function fetch(string $slug, ?string $version = null): ?array
    {
        $repo = (string) config('services.skills_repo.path');

        foreach ([$repo.'/global/'.$slug.'/SKILL.md', $repo.'/skills/'.$slug.'/SKILL.md'] as $path) {
            if (is_file($path)) {
                return [
                    'slug' => $slug,
                    'version' => $version,
                    'path' => $path,
                    'content' => (string) file_get_contents($path),
                ];
            }
        }

        return null;
    }
}
