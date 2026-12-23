<?php

namespace App\Agent\Models;

use App\Models\Goal;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Read-side model on top of the laravel/ai-managed agent_conversations
 * table. We don't use this to write rows (the AI SDK owns inserts via its
 * conversation store) — only to query and relate.
 */
class AgentConversation extends Model
{
    protected $table = 'agent_conversations';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'participant_type',
        'participant_id',
        'goal_id',
        'title',
    ];

    protected static function booted(): void
    {
        // Same multi-tenant guard as Action / CoachMemory: queries auto-filter
        // to the authenticated user. Console / webhook code paths login the
        // user first so this scope kicks in there too.
        static::addGlobalScope('owner', function (Builder $query) {
            $table = $query->getModel()->getTable();

            if ($user = auth()->user()) {
                $query->where("{$table}.participant_type", $user->getMorphClass())
                    ->where("{$table}.participant_id", $user->getKey());
            } elseif ($userId = auth()->id()) {
                $query->where("{$table}.participant_type", (new User)->getMorphClass())
                    ->where("{$table}.participant_id", $userId);
            }
        });
    }

    public function participant(): MorphTo
    {
        return $this->morphTo();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'participant_id');
    }

    public function goal(): BelongsTo
    {
        return $this->belongsTo(Goal::class);
    }
}
