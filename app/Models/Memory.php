<?php

namespace App\Models;

use App\Enums\DocumentationValidationStatus;
use App\Enums\MemoryMaturity;
use App\Enums\MemoryScope;
use App\Enums\MemorySource;
use App\Enums\MemoryType;
use App\Enums\Severity;
use App\Enums\ValidationStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Memory extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'project_id',
        'user_id',
        'title',
        'description',
        'type',
        'stack',
        'scope',
        'maturity',
        'embedding',
        'embedding_model',
        'embedding_hash',
        'validation_status',
        'doc_validation_status',
        'doc_validation_report',
        'doc_validated_at',
        'reanalyzed_by_ai',
        'official_reference',
        'recurrence_count',
        // Extended fields
        'source_system',
        'source_project',
        'source_file',
        'original_id',
        'severity',
        'external_reference',
        'validated_at',
        'validated_by',
        'validation_evidence',
    ];

    protected $casts = [
        'type' => MemoryType::class,
        'scope' => MemoryScope::class,
        'maturity' => MemoryMaturity::class,
        'embedding' => 'array',
        'validation_status' => ValidationStatus::class,
        'doc_validation_status' => DocumentationValidationStatus::class,
        'doc_validation_report' => 'array',
        'doc_validated_at' => 'datetime',
        'reanalyzed_by_ai' => 'boolean',
        'source_system' => MemorySource::class,
        'severity' => Severity::class,
        'recurrence_count' => 'integer',
        'validated_at' => 'datetime',
        'validation_evidence' => 'array',
    ];

    public function scopeByMaturity($query, $maturity)
    {
        return $query->where('maturity', $maturity);
    }

    public function scopeWithEmbedding($query)
    {
        return $query->whereNotNull('embedding');
    }

    public function scopeFilter($query, array $filters)
    {
        if (($filters['visible_project_id'] ?? null) !== null) {
            $projectId = $filters['visible_project_id'];
            $query->where(function ($query) use ($projectId) {
                $query->where('scope', MemoryScope::GLOBAL)
                    ->orWhere(function ($query) use ($projectId) {
                        $query->where('scope', MemoryScope::PROJECT)
                            ->where('project_id', $projectId);
                    });
            });
        }

        if (($filters['visible_personal_user_id'] ?? null) !== null) {
            $userId = $filters['visible_personal_user_id'];
            $query->where(function ($query) use ($userId) {
                $query->where('scope', MemoryScope::GLOBAL)
                    ->orWhere(function ($query) use ($userId) {
                        $query->where('scope', MemoryScope::PERSONAL)
                            ->where('user_id', $userId);
                    });
            });
        }

        $query->when($filters['type'] ?? null, fn ($q, $type) => $q->where('type', $type)
        );
        $query->when($filters['stack'] ?? null, fn ($q, $stack) => $q->where('stack', 'like', "%{$stack}%")
        );
        $query->when($filters['scope'] ?? null, fn ($q, $scope) => $q->where('scope', $scope)
        );
        $query->when($filters['search'] ?? null, fn ($q, $search) => $q->where(fn ($q) => $q->where('title', 'like', "%{$search}%")
            ->orWhere('description', 'like', "%{$search}%")
        )
        );
    }

    public function scopeErrors($query)
    {
        return $query->where('type', MemoryType::ERROR);
    }

    public function scopeLessons($query)
    {
        return $query->where('type', MemoryType::LESSON);
    }

    public function scopeBestPractices($query)
    {
        return $query->where('type', MemoryType::BEST_PRACTICE);
    }

    public function scopeGlobal($query)
    {
        return $query->where('scope', MemoryScope::GLOBAL);
    }

    public function scopeProject($query)
    {
        return $query->where('scope', MemoryScope::PROJECT);
    }

    public function scopePersonal($query)
    {
        return $query->where('scope', MemoryScope::PERSONAL);
    }

    public function scopeValidated($query)
    {
        return $query->where('validation_status', ValidationStatus::VALIDATED);
    }

    public function scopeSkillCandidates($query, int $minRecurrence = 3)
    {
        return $query->validated()->where('recurrence_count', '>=', $minRecurrence);
    }

    public function skillGroups()
    {
        return $this->belongsToMany(SkillGroup::class);
    }

    public function memoryProject(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function knowledgeNode(): HasOne
    {
        return $this->hasOne(KnowledgeNode::class);
    }
}
