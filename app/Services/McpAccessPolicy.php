<?php

namespace App\Services;

use App\Enums\MemoryScope;
use App\Enums\TokenScope;
use App\Models\ApiToken;
use App\Models\HarnessProfile;
use App\Models\Memory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Centraliza a fronteira de dados do transporte MCP.
 *
 * O transporte stdio local não carrega token e é tratado como operação do
 * operador do hub. O transporte HTTP sempre recebe um ApiToken pelo
 * middleware e respeita o escopo da credencial:
 * - global (admin): acesso completo de operador
 * - project: memórias globais + memórias do projeto do token
 * - personal: memórias globais + memórias pessoais do usuário dono do token
 */
class McpAccessPolicy
{
    public function memories(?ApiToken $token): Builder
    {
        if ($this->isOperator($token)) {
            return Memory::query();
        }

        if ($this->isPersonal($token)) {
            $userId = $this->personalUserId($token);

            return Memory::query()->where(function (Builder $query) use ($userId) {
                $query->where('scope', MemoryScope::GLOBAL->value)
                    ->orWhere(function (Builder $query) use ($userId) {
                        $query->where('scope', MemoryScope::PERSONAL->value)
                            ->where('user_id', $userId);
                    });
            });
        }

        $projectId = $this->projectId($token);

        return Memory::query()->where(function (Builder $query) use ($projectId) {
            $query->where('scope', MemoryScope::GLOBAL->value)
                ->orWhere(function (Builder $query) use ($projectId) {
                    $query->where('scope', MemoryScope::PROJECT->value)
                        ->where('project_id', $projectId);
                });
        });
    }

    public function memory(?ApiToken $token, string $id): ?Memory
    {
        return $this->memories($token)->find($id);
    }

    /**
     * Lookup usado por operações de mutação (update/validate/delete).
     *
     * Para operadores retorna tudo; para tokens de projeto/pessoal retorna SÓ
     * memórias do próprio escopo. Memórias globais continuam visíveis para leitura
     * (`memories`/`memory`), mas não podem ser alteradas por quem não é admin —
     * isso evita que um token de projeto/pessoal vazado sequestre conhecimento global.
     */
    public function writableMemory(?ApiToken $token, string $id): ?Memory
    {
        if ($this->isOperator($token)) {
            return Memory::query()->find($id);
        }

        if ($this->isPersonal($token)) {
            $userId = $this->personalUserId($token);

            return Memory::query()
                ->where('scope', MemoryScope::PERSONAL->value)
                ->where('user_id', $userId)
                ->find($id);
        }

        $projectId = $this->projectId($token);

        return Memory::query()
            ->where('scope', MemoryScope::PROJECT->value)
            ->where('project_id', $projectId)
            ->find($id);
    }

    public function canPublishGlobal(?ApiToken $token): bool
    {
        return $this->isOperator($token);
    }

    public function isPersonal(?ApiToken $token): bool
    {
        return $token !== null && $token->effectiveScope() === TokenScope::PERSONAL;
    }

    public function defaultWriteScope(?ApiToken $token): MemoryScope
    {
        return $this->isPersonal($token) ? MemoryScope::PERSONAL : MemoryScope::PROJECT;
    }

    public function personalUserId(?ApiToken $token): int
    {
        if ($token?->user_id === null) {
            throw new AuthorizationException('Token pessoal MCP sem usuário associado.');
        }

        return (int) $token->user_id;
    }

    /**
     * @return array<string, mixed>
     */
    public function visibilityFilters(?ApiToken $token): array
    {
        if ($this->isOperator($token)) {
            return [];
        }

        if ($this->isPersonal($token)) {
            return ['visible_personal_user_id' => $this->personalUserId($token)];
        }

        return ['visible_project_id' => $this->projectId($token)];
    }

    public function projectId(?ApiToken $token): string
    {
        if ($token?->project_id === null) {
            throw new AuthorizationException('Token MCP sem projeto associado. Emita um novo token vinculado a um projeto.');
        }

        return $token->project_id;
    }

    public function harnessProfiles(?ApiToken $token): Builder
    {
        if ($this->isOperator($token)) {
            return HarnessProfile::query();
        }

        if ($token?->user_id === null) {
            throw new AuthorizationException('Token MCP inválido para acesso a perfis de harness.');
        }

        return HarnessProfile::query()->where('user_id', $token->user_id);
    }

    public function isOperator(?ApiToken $token): bool
    {
        return $token === null || ($token->effectiveScope() === TokenScope::GLOBAL && $token->user?->is_admin === true);
    }
}
