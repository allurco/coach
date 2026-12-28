<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\SecretEncrypter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/**
 * User-owned encrypted credential backing Coach's Secure Cards (ADR 0012).
 *
 * Raw secret payloads are encrypted via SecretEncrypter, hidden from
 * array/JSON serialization, and never exposed to the LLM.
 */
class SecureCredential extends Model
{
    use HasUlids;

    protected $fillable = [
        'user_id',
        'kind',
        'label',
        'scope',
        'payload',
        'hint',
        'last_used_at',
        'last_verified_at',
        'revoked_at',
    ];

    /** @var list<string> */
    protected $hidden = [
        'payload',
    ];

    protected function casts(): array
    {
        return [
            'scope' => 'array',
            'last_used_at' => 'datetime',
            'last_verified_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope('owner', function (Builder $query): void {
            if ($userId = auth()->id()) {
                $query->where("{$query->getModel()->getTable()}.user_id", $userId);
            }
        });

        static::creating(function (self $credential): void {
            if (empty($credential->user_id) && ($userId = auth()->id())) {
                $credential->user_id = $userId;
            }
        });
    }

    /**
     * Encrypt and persist a new SecureCredential for the given user.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $scope
     */
    public static function storeFor(
        User $user,
        string $kind,
        string $label,
        array $payload,
        array $scope = [],
        ?string $hintSource = null,
        string $actorContext = 'ui',
    ): self {
        $encrypter = app(SecretEncrypter::class);

        $credential = static::withoutGlobalScope('owner')->create([
            'user_id' => $user->getKey(),
            'kind' => $kind,
            'label' => $label,
            'scope' => $scope,
            'payload' => $encrypter->encryptArray($payload),
            'hint' => $hintSource !== null ? $encrypter->maskHint($hintSource) : null,
        ]);

        $credential->recordAudit('created', $actorContext);

        return $credential;
    }

    /**
     * Decrypt the credential payload for server-side execution and record an audit log entry.
     *
     * @return array<string, mixed>
     */
    public function decryptPayload(string $actorContext = 'runtime', ?string $target = null): array
    {
        if ($this->isRevoked()) {
            throw new RuntimeException("SecureCredential [{$this->id}] has been revoked and cannot be decrypted.");
        }

        $decrypted = app(SecretEncrypter::class)->decryptArray((string) $this->payload);

        $this->forceFill(['last_used_at' => now()])->saveQuietly();
        $this->recordAudit('used', $actorContext, $target);

        return $decrypted;
    }

    /**
     * Replace the encrypted payload and hint, recording a rotation audit entry.
     *
     * @param  array<string, mixed>  $payload
     */
    public function rotatePayload(
        array $payload,
        ?string $hintSource = null,
        string $actorContext = 'ui',
    ): self {
        if ($this->isRevoked()) {
            throw new RuntimeException("SecureCredential [{$this->id}] has been revoked and cannot be rotated.");
        }

        $encrypter = app(SecretEncrypter::class);

        $this->forceFill([
            'payload' => $encrypter->encryptArray($payload),
            'hint' => $hintSource !== null ? $encrypter->maskHint($hintSource) : $this->hint,
        ])->save();

        $this->recordAudit('rotated', $actorContext);

        return $this;
    }

    public function revoke(string $actorContext = 'ui'): self
    {
        $this->forceFill(['revoked_at' => now()])->save();
        $this->recordAudit('revoked', $actorContext);

        return $this;
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /**
     * Non-secret representation safe to show in prompts, tools, or Livewire state.
     *
     * @return array{id: string, handle: string, kind: string, label: string, scope: array<string, mixed>, hint: ?string, last_used_at: ?string, last_verified_at: ?string, is_revoked: bool}
     */
    public function toSafeMetadata(): array
    {
        return [
            'id' => $this->id,
            'handle' => 'sec_'.$this->id,
            'kind' => $this->kind,
            'label' => $this->label,
            'scope' => $this->scope ?? [],
            'hint' => $this->hint,
            'last_used_at' => $this->last_used_at?->toIso8601String(),
            'last_verified_at' => $this->last_verified_at?->toIso8601String(),
            'is_revoked' => $this->isRevoked(),
        ];
    }

    public function recordAudit(string $action, string $actorContext, ?string $target = null): void
    {
        CredentialAuditLog::withoutGlobalScope('owner')->create([
            'user_id' => $this->user_id,
            'credential_id' => $this->id,
            'action' => $action,
            'actor_context' => $actorContext,
            'target' => $target,
        ]);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(CredentialAuditLog::class, 'credential_id');
    }
}
