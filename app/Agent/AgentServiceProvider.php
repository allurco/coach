<?php

namespace App\Agent;

use App\Agent\Services\AiProviderResolver;
use App\Services\SecretScrubber;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Events\AgentFailedOver;
use Laravel\Ai\Events\ProviderFailedOver;

/**
 * The Agent layer — see ADR 0003.
 *
 * Owns:
 *  - CoachAgent + the tool registry (app/Agent/Tools/)
 *  - AgentConversation + CoachMemory + UserAiProvider models (app/Agent/Models/)
 *  - CoachInteraction + AiProviderResolver + CoachReplyProcessor + EmailReplyParser (app/Agent/Services/)
 *  - CoachWebhookController + the /webhooks/coach-email route
 *
 * Gating: when `coach.agent.enabled` is false (env COACH_AGENT_ENABLED=false),
 * boot() short-circuits before loading any of the agent's external surface
 * (currently the webhook route). The Filament chat page is still discovered
 * by the panel today — moving it under app/Agent and gating its registration
 * here is Candidate 1 / a later phase.
 */
class AgentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AiProviderResolver::class);
    }

    public function boot(): void
    {
        if (! config('coach.agent.enabled', true)) {
            return;
        }

        $this->loadRoutesFrom(__DIR__.'/routes.php');
        $this->loadViewsFrom(__DIR__.'/resources/views', 'agent');
        $this->registerFailoverLogging();
    }

    protected function registerFailoverLogging(): void
    {
        Event::listen(AgentFailedOver::class, function (AgentFailedOver $event): void {
            $resolver = app(AiProviderResolver::class);
            $scrubber = app(SecretScrubber::class);

            Log::warning('AI provider failover triggered during agent run', [
                'invocation_id' => $event->invocationId,
                'agent' => $event->agent::class,
                'provider' => $event->provider->name(),
                'model' => $event->model,
                'exception' => $event->exception::class,
                'message' => $scrubber->scrub($event->exception->getMessage(), $resolver->activeSecrets()),
            ]);
        });

        Event::listen(ProviderFailedOver::class, function (ProviderFailedOver $event): void {
            $resolver = app(AiProviderResolver::class);
            $scrubber = app(SecretScrubber::class);

            Log::warning('AI provider failover triggered', [
                'provider' => $event->provider->name(),
                'model' => $event->model,
                'exception' => $event->exception::class,
                'message' => $scrubber->scrub($event->exception->getMessage(), $resolver->activeSecrets()),
            ]);
        });

        Event::listen(Looping::class, function (): void {
            if ($this->app->resolved(AiProviderResolver::class)) {
                $this->app->make(AiProviderResolver::class)->flushActiveSecrets();
            }
        });
    }
}
