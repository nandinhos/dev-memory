<?php

declare(strict_types=1);

namespace App\Enums;

enum TokenScope: string
{
    case PROJECT = 'project';
    case PERSONAL = 'personal';
    case GLOBAL = 'global';

    public function label(): string
    {
        return match ($this) {
            self::PROJECT => 'Projeto',
            self::PERSONAL => 'Pessoal',
            self::GLOBAL => 'Global (Operador)',
        };
    }

    public function badgeVariant(): string
    {
        return match ($this) {
            self::PROJECT => 'teal',
            self::PERSONAL => 'yellow',
            self::GLOBAL => 'purple',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::PROJECT => 'Lê memórias globais + do projeto; grava no projeto',
            self::PERSONAL => 'Lê memórias globais + pessoais do usuário; grava no âmbito pessoal',
            self::GLOBAL => 'Acesso completo de operador e publicação global (restrito a admin)',
        };
    }
}
