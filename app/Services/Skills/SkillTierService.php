<?php

namespace App\Services\Skills;

/**
 * Resolve a distribuição de skills por tier (project/shared/global/team/hub)
 * com base no frontmatter (scope + projects) e no `.skills.json` do projeto.
 *
 * Lógica pura (sem banco) para ser testável isoladamente.
 */
class SkillTierService
{
    public const HARNESS_DIRS = [
        'claude' => '.claude/skills',
        'codex' => '.codex/skills',
        'agents' => '.agents/skills',
        'opencode' => '.opencode/skills',
        'pi' => '.pi/skills',
        'cursor' => '.cursor/skills',
    ];

    /**
     * @param  list<string>  $harnesses
     * @return array<string, string>
     */
    public function harnessDirs(array $harnesses): array
    {
        $out = [];

        foreach ($harnesses as $harness) {
            if (isset(self::HARNESS_DIRS[$harness])) {
                $out[$harness] = self::HARNESS_DIRS[$harness];
            }
        }

        return $out;
    }

    /**
     * @param  array{scope?: string, projects?: list<string>}  $skill
     * @param  array{project?: string, consume?: list<string>, includeGlobal?: bool}  $projectConfig
     */
    public function appliesToProject(array $skill, array $projectConfig): bool
    {
        $scope = $skill['scope'] ?? 'global';
        $projects = (array) ($skill['projects'] ?? []);
        $project = $projectConfig['project'] ?? null;
        $consume = (array) ($projectConfig['consume'] ?? ['global', 'shared', 'project']);
        $includeGlobal = (bool) ($projectConfig['includeGlobal'] ?? true);

        return match ($scope) {
            'global' => $includeGlobal && in_array('global', $consume, true),
            'shared' => in_array('shared', $consume, true) && $project !== null && in_array($project, $projects, true),
            'project' => in_array('project', $consume, true) && $project !== null && in_array($project, $projects, true),
            'team' => in_array('team', $consume, true),
            'hub' => in_array('hub', $consume, true),
            default => false,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function projectConfig(string $projectPath): array
    {
        $file = rtrim($projectPath, '/').'/.skills.json';

        if (! is_file($file)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($file), true);

        return is_array($decoded) ? $decoded : [];
    }
}
