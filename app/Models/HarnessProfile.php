<?php

namespace App\Models;

use App\Enums\HarnessScope;
use App\Enums\HarnessType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HarnessProfile extends Model
{
    use HasUuids;

    protected $fillable = [
        'user_id',
        'project_id',
        'harness',
        'scope',
        'name',
        'version',
        'description',
        'files',
        'bundle_hash',
    ];

    protected $casts = [
        'harness' => HarnessType::class,
        'scope' => HarnessScope::class,
        'files' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
