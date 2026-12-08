<?php

declare(strict_types=1);

namespace App\Enums;

enum HarnessScope: string
{
    case MACHINE = 'machine';
    case PROJECT = 'project';
    case HYBRID = 'hybrid';

    public function label(): string
    {
        return match ($this) {
            self::MACHINE => 'Global / Máquina',
            self::PROJECT => 'Projeto',
            self::HYBRID => 'Híbrido (Completo)',
        };
    }

    public function badgeVariant(): string
    {
        return match ($this) {
            self::MACHINE => 'purple',
            self::PROJECT => 'teal',
            self::HYBRID => 'yellow',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::MACHINE => 'Configurações globais de usuário (~/.claude, ~/.codex, ~/.gemini, ~/.hermes) replicáveis em máquinas novas',
            self::PROJECT => 'Arquivos relativos ao repositório (.mcp.json, AGENTS.md, CLAUDE.md, .skills.json, skills/hooks locais)',
            self::HYBRID => 'Pacote completo combinando arquivos globais da máquina e arquivos locais do projeto',
        };
    }
}
