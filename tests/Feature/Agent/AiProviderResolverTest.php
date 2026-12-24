<?php

use App\Agent\Agents\CoachAgent;
use App\Agent\Enums\AiProviderDriver;
use App\Agent\Enums\ModelSlot;
use App\Agent\Exceptions\AiNotConfiguredException;
use App\Agent\Models\UserAiProvider;
use App\Agent\Services\AiProviderResolver;
use App\Agent\Services\CoachInteraction;
use App\Models\SecureCredential;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\AiManager;
use Laravel\Ai\Events\AgentFailedOver;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Prompts\AgentPrompt;

it('resolves per-user BYOK profiles in priority order with distinct interactive and background models', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $anthropicCred = SecureCredential::storeFor(
        user: $user,
        kind: 'ai_provider_key',
        label: 'Anthropic Key',
        payload: ['api_key' => 'sk-ant-test-key-1111'],
        scope: ['provider' => 'anthropic'],
        hintSource: 'sk-ant-test-key-1111',
    );
    $geminiCred = SecureCredential::storeFor(
        user: $user,
        kind: 'ai_provider_key',
        label: 'Gemini Key',
        payload: ['api_key' => 'AIza-test-key-2222'],
        scope: ['provider' => 'gemini'],
        hintSource: 'AIza-test-key-2222',
    );

    $secondary = UserAiProvider::create([
        'secure_credential_id' => $geminiCred->id,
        'label' => 'Fallback Gemini',
        'driver' => AiProviderDriver::Gemini->value,
        'interactive_model' => 'gemini-2.5-pro',
        'background_model' => 'gemini-2.5-flash',
        'priority' => 20,
        'is_enabled' => true,
    ]);

    $primary = UserAiProvider::create([
        'secure_credential_id' => $anthropicCred->id,
        'label' => 'Primary Claude',
        'driver' => AiProviderDriver::Anthropic->value,
        'interactive_model' => 'claude-sonnet-4-5',
        'background_model' => 'claude-haiku-4-5',
        'priority' => 10,
        'is_enabled' => true,
    ]);

    $resolver = app(AiProviderResolver::class);

    $interactive = $resolver->resolve($user, ModelSlot::Interactive);
    $background = $resolver->resolve($user, ModelSlot::Background);

    expect($interactive->source)->toBe('byok')
        ->and($interactive->providers)->toBe([
            $primary->runtimeProviderName() => 'claude-sonnet-4-5',
            $secondary->runtimeProviderName() => 'gemini-2.5-pro',
        ])
        ->and($interactive->primaryProvider())->toBe($primary->runtimeProviderName())
        ->and($interactive->primaryModel())->toBe('claude-sonnet-4-5')
        ->and($background->providers)->toBe([
            $primary->runtimeProviderName() => 'claude-haiku-4-5',
            $secondary->runtimeProviderName() => 'gemini-2.5-flash',
        ]);

    // Verify AiManager actually registered the runtime provider with the decrypted key.
    $runtimeConfig = app(AiManager::class)->getInstanceConfig($primary->runtimeProviderName());
    expect($runtimeConfig['driver'])->toBe('anthropic')
        ->and($runtimeConfig['key'])->toBe('sk-ant-test-key-1111');
});

it('skips disabled BYOK profiles and profiles whose credentials were revoked', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $revokedCred = SecureCredential::storeFor(
        user: $user,
        kind: 'ai_provider_key',
        label: 'Revoked',
        payload: ['api_key' => 'sk-revoked-0000'],
    );
    $revokedCred->revoke();

    $activeCred = SecureCredential::storeFor(
        user: $user,
        kind: 'ai_provider_key',
        label: 'Active OpenAI',
        payload: ['api_key' => 'sk-active-9999'],
    );

    UserAiProvider::create([
        'secure_credential_id' => $revokedCred->id,
        'label' => 'Revoked Primary',
        'driver' => AiProviderDriver::Anthropic->value,
        'interactive_model' => 'claude-sonnet-4-5',
        'background_model' => 'claude-haiku-4-5',
        'priority' => 1,
        'is_enabled' => true,
    ]);

    UserAiProvider::create([
        'secure_credential_id' => $activeCred->id,
        'label' => 'Disabled Profile',
        'driver' => AiProviderDriver::OpenAi->value,
        'interactive_model' => 'gpt-4.1',
        'background_model' => 'gpt-4.1-mini',
        'priority' => 2,
        'is_enabled' => false,
    ]);

    $valid = UserAiProvider::create([
        'secure_credential_id' => $activeCred->id,
        'label' => 'Valid OpenAI',
        'driver' => AiProviderDriver::OpenAi->value,
        'interactive_model' => 'gpt-4.1',
        'background_model' => 'gpt-4.1-mini',
        'priority' => 3,
        'is_enabled' => true,
    ]);

    $target = app(AiProviderResolver::class)->resolve($user, ModelSlot::Interactive);

    expect($target->providers)->toBe([
        $valid->runtimeProviderName() => 'gpt-4.1',
    ]);
});

it('isolates UserAiProvider rows across tenants and works when unauthenticated', function () {
    $alice = User::factory()->create();
    $bob = User::factory()->create();

    $aliceCred = SecureCredential::storeFor($alice, 'ai_provider_key', 'Alice', ['api_key' => 'sk-alice-1234']);
    $bobCred = SecureCredential::storeFor($bob, 'ai_provider_key', 'Bob', ['api_key' => 'sk-bob-5678']);

    $this->actingAs($alice);
    $aliceProvider = UserAiProvider::create([
        'secure_credential_id' => $aliceCred->id,
        'label' => 'Alice Claude',
        'driver' => AiProviderDriver::Anthropic->value,
        'interactive_model' => 'claude-sonnet-4-5',
        'background_model' => 'claude-haiku-4-5',
        'priority' => 10,
    ]);

    $this->actingAs($bob);
    $bobProvider = UserAiProvider::create([
        'secure_credential_id' => $bobCred->id,
        'label' => 'Bob OpenAI',
        'driver' => AiProviderDriver::OpenAi->value,
        'interactive_model' => 'gpt-4.1',
        'background_model' => 'gpt-4.1-mini',
        'priority' => 10,
    ]);

    // Global scope filters strictly to the authenticated user.
    expect(UserAiProvider::pluck('id')->all())->toBe([$bobProvider->id]);

    // Even when unauthenticated (e.g. console/webhook before auth()->login), resolver scopes strictly to $user.
    auth()->logout();

    $aliceTarget = app(AiProviderResolver::class)->resolve($alice, ModelSlot::Interactive);
    $bobTarget = app(AiProviderResolver::class)->resolve($bob, ModelSlot::Interactive);

    expect($aliceTarget->primaryProvider())->toBe($aliceProvider->runtimeProviderName())
        ->and($bobTarget->primaryProvider())->toBe($bobProvider->runtimeProviderName())
        ->and($aliceTarget->primaryProvider())->not->toBe($bobTarget->primaryProvider());
});

it('falls back to instance .env provider and failover config when a user has no BYOK profiles', function () {
    $user = User::factory()->create();

    config()->set('ai.providers.gemini.key', 'AIza-env-fallback');
    config()->set('ai.providers.anthropic.key', 'sk-ant-env-fallback');
    config()->set('coach.ai.failover', [
        'gemini' => ['interactive' => 'gemini-2.5-pro', 'background' => 'gemini-2.5-flash'],
        'anthropic' => ['interactive' => 'claude-sonnet-4-5', 'background' => 'claude-haiku-4-5'],
    ]);

    $target = app(AiProviderResolver::class)->resolve($user, ModelSlot::Interactive);

    expect($target->source)->toBe('instance')
        ->and($target->providers)->toBe([
            'gemini' => 'gemini-2.5-pro',
            'anthropic' => 'claude-sonnet-4-5',
        ]);
});

it('throws localized AiNotConfiguredException when neither BYOK nor instance provider is configured', function () {
    $user = User::factory()->create();

    config()->set('coach.ai.failover', []);
    config()->set('coach.ai.default_provider', 'gemini');
    config()->set('ai.providers.gemini.key', null);

    expect(fn () => app(AiProviderResolver::class)->resolve($user, ModelSlot::Interactive))
        ->toThrow(AiNotConfiguredException::class, (string) __('coach.errors.ai_not_configured'));
});

it('blocks private and loopback base URLs unless local AI URLs are explicitly allowed', function (string $blockedUrl) {
    config()->set('coach.ai.allow_local_urls', false);

    expect(fn () => AiProviderResolver::validateBaseUrl($blockedUrl, allowLocal: false))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'localhost' => 'http://localhost:11434',
    'loopback ip' => 'http://127.0.0.1:11434/v1',
    'aws metadata' => 'http://169.254.169.254/latest/meta-data',
    'rfc1918 private' => 'http://192.168.1.50:11434',
    'non-http scheme' => 'file:///etc/passwd',
]);

it('allows loopback Ollama URLs when COACH_ALLOW_LOCAL_AI_URLS is enabled', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    config()->set('coach.ai.allow_local_urls', true);

    $ollama = UserAiProvider::create([
        'label' => 'Local Ollama',
        'driver' => AiProviderDriver::Ollama->value,
        'base_url' => 'http://127.0.0.1:11434',
        'interactive_model' => 'llama3.3',
        'background_model' => 'llama3.2',
        'priority' => 5,
    ]);

    $target = app(AiProviderResolver::class)->resolve($user, ModelSlot::Interactive);

    expect($target->source)->toBe('byok')
        ->and($target->providers)->toBe([$ollama->runtimeProviderName() => 'llama3.3']);
});

it('dispatches CoachInteraction through the resolved BYOK provider and model', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $cred = SecureCredential::storeFor($user, 'ai_provider_key', 'BYOK OpenAI', ['api_key' => 'sk-test-byok-7777']);
    $profile = UserAiProvider::create([
        'secure_credential_id' => $cred->id,
        'label' => 'My OpenAI',
        'driver' => AiProviderDriver::OpenAi->value,
        'interactive_model' => 'gpt-4.1',
        'background_model' => 'gpt-4.1-mini',
        'priority' => 1,
    ]);

    CoachAgent::fake(['All good from BYOK!']);

    $result = app(CoachInteraction::class)->run(
        user: $user,
        promptText: 'Check in',
        modelKey: 'interactive',
    );

    expect($result->text)->toBe('All good from BYOK!');

    CoachAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->provider->name() === $profile->runtimeProviderName()
        && $prompt->model === 'gpt-4.1'
    );
});

it('logs AgentFailedOver events without leaking API keys', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $secret = 'sk-ant-never-log-this-secret-8888';
    $cred = SecureCredential::storeFor($user, 'ai_provider_key', 'Anthropic', ['api_key' => $secret]);
    $profile = UserAiProvider::create([
        'secure_credential_id' => $cred->id,
        'label' => 'Anthropic',
        'driver' => AiProviderDriver::Anthropic->value,
        'interactive_model' => 'claude-sonnet-4-5',
        'background_model' => 'claude-haiku-4-5',
        'priority' => 1,
    ]);

    app(AiProviderResolver::class)->resolve($user, ModelSlot::Interactive);
    $providerInstance = app(AiManager::class)->textProvider($profile->runtimeProviderName());

    Log::spy();

    event(new AgentFailedOver(
        invocationId: 'inv-1',
        agent: new CoachAgent,
        provider: $providerInstance,
        model: 'claude-sonnet-4-5',
        exception: new RateLimitedException("Rate limit hit for {$secret}"),
    ));

    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($secret): bool {
        return str_contains($message, 'failover')
            && ! str_contains(json_encode($context), $secret);
    });
});

it('dispatches scheduled console pings through the user BYOK background slot', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $cred = SecureCredential::storeFor($user, 'ai_provider_key', 'Background Anthropic', ['api_key' => 'sk-ant-bg-1234']);
    $profile = UserAiProvider::create([
        'secure_credential_id' => $cred->id,
        'label' => 'Anthropic BG',
        'driver' => AiProviderDriver::Anthropic->value,
        'interactive_model' => 'claude-sonnet-4-5',
        'background_model' => 'claude-haiku-4-5',
        'priority' => 1,
    ]);

    CoachAgent::fake(['Focus on paying the credit card today.']);

    $this->artisan('coach:morning-ping', ['--user' => $user->id, '--dry' => true])
        ->assertSuccessful();

    CoachAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->provider->name() === $profile->runtimeProviderName()
        && $prompt->model === 'claude-haiku-4-5'
    );
});
