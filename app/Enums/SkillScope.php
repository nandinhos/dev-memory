<?php

namespace App\Enums;

enum SkillScope: string
{
    case PROJECT = 'project';
    case SHARED = 'shared';
    case GLOBAL = 'global';
    case TEAM = 'team';
    case HUB = 'hub';

    public function label(): string
    {
        return match ($this) {
            self::PROJECT => 'Projeto',
            self::SHARED => 'Compartilhada',
            self::GLOBAL => 'Global',
            self::TEAM => 'Time',
            self::HUB => 'Hub',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
