<?php

declare(strict_types=1);

namespace App\Agent\Models;

use App\Agent\Enums\ModelSlot;
use App\Models\SecureCredential;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-user BYOK AI Provider Profile (see ADR 0008 and ADR 0012).
 *
 * Stores routing metadata (driver, optional base_url, model slots, failover
 * priority) while secret API keys live encrypted in SecureCredential.
 */
class UserAiProvider extends Model
{
    protected $fillable = [
        'user_id',
        'secure_credential_id',
        'label',
        'driver',
        'base_url',
        'interactive_model',
        'background_model',
        'priority',
        'is_enabled',
        'last_verified_at',
    ];

    protected function casts(): array
    {
        return [
            'priority' => 'integer',
            'is_enabled' => 'boolean',
            'last_verified_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope('owner', function (Builder $query): void {
            if ($userId = auth()->id()) {
                $query->where("{$query->getModel()->getTable()}.user_id", $userId);
            }
        });

        static::creating(function (self $provider): void {
            if (empty($provider->user_id) && ($userId = auth()->id())) {
                $provider->user_id = $userId;
            }
        });
    }

    public function modelFor(ModelSlot $slot): string
    {
        return match ($slot) {
            ModelSlot::Interactive => $this->interactive_model,
            ModelSlot::Background => $this->background_model,
        };
    }

    /**
     * Tenant-scoped runtime provider name passed to AiManager::build(),
     * guaranteed never to collide with built-in Lab or config/ai.php names.
     */
    public function runtimeProviderName(): string
    {
        return "user_{$this->user_id}_provider_{$this->id}";
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function credential(): BelongsTo
    {
        return $this->belongsTo(SecureCredential::class, 'secure_credential_id');
    }
}
