<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Запрос расширения через шлюз — только метаданные (модель, токены, стоимость, скорость), без содержимого.
 */
#[Fillable([
    'user_id', 'api_key_id', 'ai_model_id', 'format', 'status',
    'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens',
    'cost', 'cost_currency', 'estimated', 'ttft_ms', 'duration_ms', 'error',
])]
class CodeRequest extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'cost' => 'decimal:8',
            'estimated' => 'boolean',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cache_read_tokens' => 'integer',
            'cache_write_tokens' => 'integer',
            'ttft_ms' => 'integer',
            'duration_ms' => 'integer',
        ];
    }

    public function aiModel(): BelongsTo
    {
        return $this->belongsTo(AiModel::class);
    }

    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class);
    }
}
