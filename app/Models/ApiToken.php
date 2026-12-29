<?php

namespace App\Models;

use App\Enums\TokenScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class ApiToken extends Model
{
    use HasUuids;

    protected $fillable = [
        'user_id',
        'project_id',
        'is_global',
        'scope',
        'strict_repo_check',
        'env_var_name',
        'name',
        'token_hash',
        'encrypted_token',
        'last_used_at',
        'handshake_status',
        'last_handshake_repo',
        'coupled_at',
        'expires_at',
    ];

    protected $casts = [
        'last_used_at' => 'datetime',
        'coupled_at' => 'datetime',
        'expires_at' => 'datetime',
        'is_global' => 'boolean',
        'strict_repo_check' => 'boolean',
        'scope' => TokenScope::class,
        'encrypted_token' => 'encrypted',
    ];

    protected $hidden = [
        'token_hash',
        'encrypted_token',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Issue a new token for a user, returning the model and the plaintext
     * (the SHA-256 hash is used for O(1) lookup and the encrypted value allows
     * on-demand reveal/copy in the admin UI).
     *
     * @return array{0: self, 1: string}
     */
    public static function issue(
        User $user,
        string $name,
        ?\DateTimeInterface $expiresAt = null,
        ?Project $project = null,
        bool $global = false,
        ?TokenScope $scope = null,
        bool $strictRepoCheck = false,
        ?string $envVarName = null,
    ): array {
        $plain = Str::random(48);

        $effectiveScope = $scope ?? ($global ? TokenScope::GLOBAL : TokenScope::PROJECT);
        $isGlobal = $effectiveScope === TokenScope::GLOBAL;

        if ($isGlobal && ! $user->is_admin) {
            throw new \InvalidArgumentException('Somente administradores podem emitir tokens globais.');
        }

        if ($effectiveScope === TokenScope::PROJECT) {
            if ($project === null) {
                $slug = Str::slug($name) ?: 'default';
                $project = Project::firstOrCreate(
                    ['user_id' => $user->id, 'slug' => $slug],
                    ['name' => $name],
                );
            } elseif ($project->user_id !== $user->id && ! $user->is_admin) {
                throw new \InvalidArgumentException('O projeto precisa pertencer ao usuário que emite o token.');
            }
        } else {
            $project = null;
        }

        $token = static::create([
            'user_id' => $user->id,
            'project_id' => $project?->id,
            'is_global' => $isGlobal,
            'scope' => $effectiveScope,
            'strict_repo_check' => $effectiveScope === TokenScope::PROJECT ? $strictRepoCheck : false,
            'env_var_name' => static::sanitizeEnvVarName($envVarName),
            'name' => $name,
            'token_hash' => hash('sha256', $plain),
            'encrypted_token' => $plain,
            'handshake_status' => $project?->repository_slug !== null ? 'pending' : null,
            'expires_at' => $expiresAt,
        ]);

        return [$token, $plain];
    }

    public function canReveal(): bool
    {
        return is_string($this->encrypted_token) && $this->encrypted_token !== '';
    }

    public function maskedPreview(): string
    {
        if (! $this->canReveal()) {
            return '•••••••••••••••••••••••• (token legado — apenas hash SHA-256)';
        }

        $plain = $this->encrypted_token;

        return substr($plain, 0, 6).str_repeat('•', 24).substr($plain, -4);
    }

    public function effectiveScope(): TokenScope
    {
        return $this->scope ?? ($this->is_global ? TokenScope::GLOBAL : TokenScope::PROJECT);
    }

    public static function sanitizeEnvVarName(?string $name): string
    {
        $normalized = strtoupper(trim((string) $name));
        $normalized = preg_replace('/[^A-Z0-9_]/', '_', $normalized) ?? '';

        if (preg_match('/^[A-Z][A-Z0-9_]{2,63}$/', $normalized)) {
            return $normalized;
        }

        return 'DEV_MEMORY_MCP_TOKEN';
    }

    public function effectiveEnvVarName(): string
    {
        return static::sanitizeEnvVarName($this->env_var_name);
    }

    public function rotate(?\DateTimeInterface $expiresAt = null): string
    {
        $plain = Str::random(48);

        $attributes = [
            'token_hash' => hash('sha256', $plain),
            'encrypted_token' => $plain,
        ];

        if ($expiresAt !== null) {
            $attributes['expires_at'] = $expiresAt;
        } elseif ($this->isExpired()) {
            $attributes['expires_at'] = null;
        }

        $this->update($attributes);

        return $plain;
    }

    public function isStrictRepoCheckActive(): bool
    {
        return $this->effectiveScope() === TokenScope::PROJECT && (bool) $this->strict_repo_check;
    }

    public static function normalizeRepositorySlug(?string $reportedRepo): ?string
    {
        if (is_string($reportedRepo)) {
            $clean = preg_replace('/[?#].*$/', '', trim($reportedRepo)) ?? '';
            $path = null;

            if (preg_match('#^(?:https?|ssh|git)://[^/]+(/.*)$#i', $clean, $matches)) {
                $path = $matches[1];
            } elseif (preg_match('#^[^/@\s]+@[^:/\s]+:(.*)$#i', $clean, $matches)) {
                $path = $matches[1];
            }

            if ($path !== null) {
                foreach (explode('/', $path) as $segment) {
                    if ($segment === '.' || $segment === '..') {
                        return null;
                    }
                }
            }
        }

        $slug = Project::parseRepositorySlug($reportedRepo);

        if ($slug === null) {
            return null;
        }

        foreach (explode('/', $slug) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }

        return $slug;
    }

    /**
     * Realiza o crosscheck entre o repositório Git reportado pelo cliente MCP
     * e o repositório GitHub vinculado ao projeto deste token.
     *
     * @return array{status: string, bound_repository: ?string, reported_repository: ?string, blocked: bool}
     */
    public function verifyRepositoryHandshake(?string $reportedRepo, bool $autoBindIfEmpty = false): array
    {
        $hasNonEmptyInput = is_string($reportedRepo) && trim($reportedRepo) !== '';
        $reportedSlug = static::normalizeRepositorySlug($reportedRepo);

        if ($this->effectiveScope() !== TokenScope::PROJECT) {
            return [
                'status' => 'unlinked',
                'bound_repository' => null,
                'reported_repository' => $reportedSlug,
                'blocked' => false,
            ];
        }

        $this->loadMissing('project');
        $expectedSlug = static::normalizeRepositorySlug($this->project?->repository_slug);

        if ($expectedSlug === null && $autoBindIfEmpty && $reportedSlug !== null && $this->project !== null) {
            $this->project->update([
                'repository_slug' => $reportedSlug,
                'repository_url' => Project::canonicalGithubUrl($reportedSlug),
            ]);
            $expectedSlug = $reportedSlug;
        }

        if ($expectedSlug === null) {
            return [
                'status' => 'unlinked',
                'bound_repository' => null,
                'reported_repository' => $reportedSlug,
                'blocked' => false,
            ];
        }

        $isStrict = $this->isStrictRepoCheckActive();

        if ($reportedSlug === null) {
            if ($hasNonEmptyInput) {
                if ($this->handshake_status !== 'invalid_header') {
                    $this->forceFill([
                        'handshake_status' => 'invalid_header',
                    ])->save();
                }

                return [
                    'status' => 'invalid_header',
                    'bound_repository' => $expectedSlug,
                    'reported_repository' => null,
                    'blocked' => $isStrict,
                ];
            }

            return [
                'status' => $this->handshake_status ?? 'pending',
                'bound_repository' => $expectedSlug,
                'reported_repository' => null,
                'blocked' => $isStrict,
            ];
        }

        if ($reportedSlug === $expectedSlug) {
            if ($this->handshake_status !== 'verified' || $this->last_handshake_repo !== $reportedSlug || $this->coupled_at === null) {
                $this->forceFill([
                    'handshake_status' => 'verified',
                    'last_handshake_repo' => $reportedSlug,
                    'coupled_at' => $this->coupled_at ?? now(),
                ])->save();
            }

            return [
                'status' => 'verified',
                'bound_repository' => $expectedSlug,
                'reported_repository' => $reportedSlug,
                'blocked' => false,
            ];
        }

        if ($this->handshake_status !== 'mismatch' || $this->last_handshake_repo !== $reportedSlug) {
            $this->forceFill([
                'handshake_status' => 'mismatch',
                'last_handshake_repo' => $reportedSlug,
            ])->save();
        }

        return [
            'status' => 'mismatch',
            'bound_repository' => $expectedSlug,
            'reported_repository' => $reportedSlug,
            'blocked' => $isStrict,
        ];
    }

    public static function findByPlaintext(?string $plain): ?self
    {
        if ($plain === null || $plain === '') {
            return null;
        }

        return static::firstWhere('token_hash', hash('sha256', $plain));
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}
