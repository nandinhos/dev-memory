<?php

namespace App\Models;

use App\Enums\CaptureStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Capture extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'project_id',
        'user_id',
        'scope',
        'source_system',
        'trigger_event',
        'source_project',
        'raw_content',
        'sanitized_content',
        'metadata',
        'idempotency_key',
        'status',
        'memory_id',
    ];

    protected $casts = [
        'metadata' => 'array',
        'status' => CaptureStatus::class,
        // Conteúdo cru pode conter segredos que escaparam da sanitização —
        // criptografado at-rest com a APP_KEY. Migração re-grava os existentes.
        'raw_content' => 'encrypted',
        'sanitized_content' => 'encrypted',
    ];

    public function memory(): BelongsTo
    {
        return $this->belongsTo(Memory::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
