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
        if (! preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $slug)) {
            return null;
        }

        $repo = (string) config('services.skills_repo.path');
        $repoReal = realpath($repo);

        if ($repoReal === false) {
            return null;
        }

        $skill = Skill::query()
            ->where('slug', $slug)
            ->where('status', SkillStatus::PUBLISHED)
            ->when($version !== null && $version !== '', fn ($q) => $q->where('version', $version))
            ->first();

        $candidates = [];

        if ($skill !== null) {
            $scope = $skill->scope instanceof SkillScope ? $skill->scope->value : (string) $skill->scope;
            $projects = is_array($skill->projects) ? $skill->projects : [];

            $tierDir = match ($scope) {
                'project' => 'projects/'.($projects[0] ?? 'unknown'),
                'shared' => 'shared',
                'team' => 'team',
                default => 'global',
            };

            $candidates[] = $repo.'/'.$tierDir.'/'.$slug.'/SKILL.md';
        }

        if ($skill !== null || $version === null || $version === '') {
            $candidates[] = $repo.'/global/'.$slug.'/SKILL.md';
            $candidates[] = $repo.'/skills/'.$slug.'/SKILL.md';
        }

        foreach (array_unique($candidates) as $path) {
            $realPath = realpath($path);

            if ($realPath !== false
                && str_starts_with($realPath, $repoReal.DIRECTORY_SEPARATOR)
                && is_file($realPath)) {
                return [
                    'slug' => $slug,
                    'version' => $skill?->version ?? $version,
                    'path' => $path,
                    'content' => (string) file_get_contents($realPath),
                ];
            }
        }

        return null;
    }
}
