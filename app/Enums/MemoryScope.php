<?php

namespace App\Enums;

enum MemoryScope: string
{
    case PROJECT = 'project';
    case GLOBAL = 'global';
    case PERSONAL = 'personal';

    public function label(): string
    {
        return match ($this) {
            self::PROJECT => 'Projeto',
            self::GLOBAL => 'Global',
            self::PERSONAL => 'Pessoal',
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::PROJECT => 'bg-neo-teal',
            self::GLOBAL => 'bg-neo-purple',
            self::PERSONAL => 'bg-neo-yellow',
        };
    }
}
