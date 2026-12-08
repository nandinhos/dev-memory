<?php

namespace App\Models;

use App\Enums\SkillScope;
use App\Enums\SkillStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Skill extends Model
{
    use HasUuids;

    protected $fillable = [
        'skill_group_id',
        'slug',
        'name',
        'version',
        'manifest',
        'status',
        'scope',
        'projects',
        'classification',
        'harness_compat',
        'published_at',
        'embedding_model',
        'embedding_hash',
    ];

    protected $casts = [
        'manifest' => 'array',
        'status' => SkillStatus::class,
        'scope' => SkillScope::class,
        'projects' => 'array',
        'classification' => 'array',
        'harness_compat' => 'array',
        'published_at' => 'datetime',
    ];

    public function skillGroup(): BelongsTo
    {
        return $this->belongsTo(SkillGroup::class);
    }
}
