<?php

use App\Agent\Agents\CoachAgent;
use App\Models\User;
use Laravel\Ai\Attributes\CacheInstructions;
use Laravel\Ai\Attributes\CacheToolDefinitions;
use Laravel\Ai\Attributes\RepairToolCalls;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Prompts\AgentPrompt;

it('configures max steps and prompt/tool caching options on CoachAgent', function () {
    $options = TextGenerationOptions::forAgent(new CoachAgent);

    expect($options->maxSteps)->toBe(10)
        ->and($options->cacheInstructions)->toBeInstanceOf(CacheInstructions::class)
        ->and($options->cacheToolDefinitions)->toBeInstanceOf(CacheToolDefinitions::class);
});

it('enables automatic tool-call repair on CoachAgent', function () {
    expect(RepairToolCalls::isAppliedTo(new CoachAgent))->toBeTrue();
});

it('applies a 120-second default timeout on CoachAgent prompts while allowing per-call overrides', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    CoachAgent::fake(['Default timeout reply', 'Custom timeout reply']);

    (new CoachAgent)->forUser($user)->prompt('Check plan');
    (new CoachAgent)->forUser($user)->prompt('Quick ping', timeout: 30);

    CoachAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->prompt === 'Check plan' && $prompt->timeout === 120);
    CoachAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->prompt === 'Quick ping' && $prompt->timeout === 30);
});

it('resolves hardening options cleanly even when unauthenticated', function () {
    auth()->logout();

    $agent = new CoachAgent;
    $options = TextGenerationOptions::forAgent($agent);

    expect($options->maxSteps)->toBe(10)
        ->and(RepairToolCalls::isAppliedTo($agent))->toBeTrue();
});
