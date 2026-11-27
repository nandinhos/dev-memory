<?php

namespace App\Services\Skills;

use App\Models\Skill;

/**
 * Monta o payload leve usado para indexação semântica das skills.
 * Indexa apenas metadados (nome, descrição, classificação, gatilhos) —
 * nunca o corpo completo do SKILL.md (economia de contexto).
 */
class SkillIndexService
{
    public function payload(Skill $skill): string
    {
        $manifest = is_array($skill->manifest) ? $skill->manifest : [];
        $classification = is_array($skill->classification) ? $skill->classification : [];

        $parts = [
            $skill->name,
            $skill->slug,
            (string) ($manifest['title'] ?? ''),
            (string) ($manifest['description'] ?? ''),
            implode(' ', (array) ($classification['domains'] ?? [])),
            implode(' ', (array) ($classification['triggers'] ?? [])),
        ];

        return trim((string) preg_replace('/\s+/', ' ', implode(' ', array_filter($parts))));
    }
}
