<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Project extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'user_id',
        'name',
        'slug',
        'repository_url',
        'repository_slug',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function apiTokens(): HasMany
    {
        return $this->hasMany(ApiToken::class);
    }

    /**
     * Extrai o identificador canônico "owner/repo" em lowercase a partir de
     * URLs HTTPS, SSH (git@github.com:owner/repo.git) ou formato curto "owner/repo".
     */
    public static function parseRepositorySlug(?string $input): ?string
    {
        if ($input === null) {
            return null;
        }

        $clean = trim($input);
        if ($clean === '') {
            return null;
        }

        // Remove query string / fragmento e sufixo .git ou barra final
        $clean = preg_replace('/[?#].*$/', '', $clean) ?? $clean;
        $clean = rtrim($clean, '/');
        if (str_ends_with(strtolower($clean), '.git')) {
            $clean = substr($clean, 0, -4);
        }

        // SSH SCP-like: git@github.com:owner/repo
        if (preg_match('#^(?:[a-z0-9_.-]+@)?github\.com[:/]([a-z0-9_.-]+/[a-z0-9_.-]+)$#i', $clean, $matches)) {
            return strtolower($matches[1]);
        }

        // URL completa: https://github.com/owner/repo ou ssh://git@github.com/owner/repo
        if (preg_match('#^(?:https?|ssh|git)://(?:[^/@]+@)?github\.com/([a-z0-9_.-]+/[a-z0-9_.-]+)(?:/.*)?$#i', $clean, $matches)) {
            return strtolower($matches[1]);
        }

        // Qualquer outro host Git (GitLab/Bitbucket/Self-hosted) com owner/repo no final
        if (preg_match('#^(?:https?|ssh|git)://(?:[^/@]+@)?[^/]+/([a-z0-9_.-]+/[a-z0-9_.-]+)$#i', $clean, $matches)) {
            return strtolower($matches[1]);
        }
        if (preg_match('#^(?:[a-z0-9_.-]+@)[^:]+:([a-z0-9_.-]+/[a-z0-9_.-]+)$#i', $clean, $matches)) {
            return strtolower($matches[1]);
        }

        // Formato curto direto: owner/repo
        if (preg_match('#^([a-z0-9_.-]+/[a-z0-9_.-]+)$#i', $clean, $matches)) {
            return strtolower($matches[1]);
        }

        return null;
    }

    public static function canonicalGithubUrl(?string $input): ?string
    {
        $slug = static::parseRepositorySlug($input);

        return $slug !== null ? "https://github.com/{$slug}" : null;
    }
}
