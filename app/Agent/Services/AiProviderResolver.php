<?php

declare(strict_types=1);

namespace App\Agent\Services;

use App\Agent\Enums\AiProviderDriver;
use App\Agent\Enums\ModelSlot;
use App\Agent\Exceptions\AiNotConfiguredException;
use App\Agent\Models\UserAiProvider;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Laravel\Ai\AiManager;
use Throwable;

/**
 * Resolves the ordered [provider => model] failover map for a user and
 * abstract ModelSlot (see ADR 0008).
 *
 * Precedence:
 *   1. Enabled per-user BYOK UserAiProvider rows (priority ASC, id ASC),
 *      registered on demand via AiManager::build() with decrypted keys
 *      from SecureCredential.
 *   2. Instance `.env` / `config/coach.php` failover or default provider
 *      when `coach.ai.fallback_to_env` is true.
 */
class AiProviderResolver
{
    /** @var list<string> */
    protected array $activeSecrets = [];

    public function __construct(protected ?AiManager $aiManager = null) {}

    public function resolve(User $user, ModelSlot|string $slot): ModelTarget
    {
        $resolvedSlot = ModelSlot::fromString($slot);

        $byokProviders = $this->resolveUserByokProviders($user, $resolvedSlot);

        if ($byokProviders !== []) {
            return new ModelTarget($byokProviders, source: 'byok');
        }

        $instanceProviders = $this->resolveInstanceProviders($resolvedSlot);

        if ($instanceProviders !== []) {
            return new ModelTarget($instanceProviders, source: 'instance');
        }

        throw AiNotConfiguredException::forUser();
    }

    /**
     * Active plaintext secrets decrypted during this process cycle, used by
     * log/error scrubbers so credentials never leak into logs (ADR 0012).
     *
     * @return list<string>
     */
    public function activeSecrets(): array
    {
        return $this->activeSecrets;
    }

    public function flushActiveSecrets(): void
    {
        $this->activeSecrets = [];
    }

    /**
     * Validate a custom provider base URL against SSRF rules.
     *
     * @throws InvalidArgumentException
     */
    public static function validateBaseUrl(string $url, bool $allowLocal = false): void
    {
        $trimmed = trim($url);
        $parts = parse_url($trimmed);

        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            throw new InvalidArgumentException("Invalid AI provider base URL [{$trimmed}].");
        }

        $scheme = strtolower($parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException("AI provider base URL must use http or https (got [{$scheme}]).");
        }

        if ($allowLocal) {
            return;
        }

        $host = strtolower(trim($parts['host'], '[]'));

        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            throw new InvalidArgumentException("AI provider base URL host [{$host}] is blocked by SSRF policy.");
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : self::resolveHostIps($host);

        foreach ($ips as $ip) {
            $isPublic = filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
            );

            if ($isPublic === false) {
                throw new InvalidArgumentException("AI provider base URL host [{$host}] resolves to a private or reserved IP.");
            }
        }
    }

    /**
     * @return array<string, string>
     */
    protected function resolveUserByokProviders(User $user, ModelSlot $slot): array
    {
        $profiles = UserAiProvider::withoutGlobalScope('owner')
            ->where('user_id', $user->getKey())
            ->where('is_enabled', true)
            ->orderBy('priority')
            ->orderBy('id')
            ->with(['credential' => fn ($query) => $query->withoutGlobalScope('owner')])
            ->get();

        $providers = [];
        $allowLocal = (bool) config('coach.ai.allow_local_urls', false);
        $manager = $this->aiManager ?? app(AiManager::class);

        foreach ($profiles as $profile) {
            $driver = AiProviderDriver::tryFrom((string) $profile->driver);
            if ($driver === null) {
                continue;
            }

            if ($profile->base_url !== null && trim($profile->base_url) !== '') {
                try {
                    self::validateBaseUrl($profile->base_url, $allowLocal);
                } catch (InvalidArgumentException $e) {
                    Log::warning('Skipping BYOK AI provider with invalid base_url', [
                        'user_id' => $user->getKey(),
                        'provider_profile_id' => $profile->id,
                        'driver' => $driver->value,
                    ]);

                    continue;
                }
            } elseif ($driver->requiresBaseUrl()) {
                continue;
            }

            $apiKey = $this->decryptProfileApiKey($profile);

            if ($driver->requiresApiKey() && ($apiKey === null || $apiKey === '')) {
                continue;
            }

            if (is_string($apiKey) && $apiKey !== '') {
                $this->activeSecrets[] = $apiKey;
            }

            $runtimeName = $profile->runtimeProviderName();
            $config = [
                'name' => $runtimeName,
                'driver' => $driver->value,
                'key' => $apiKey ?? '',
            ];

            if ($profile->base_url !== null && trim($profile->base_url) !== '') {
                $config['url'] = trim($profile->base_url);
            }

            $manager->build($config);
            $providers[$runtimeName] = $profile->modelFor($slot);
        }

        return $providers;
    }

    /**
     * @return array<string, string>
     */
    protected function resolveInstanceProviders(ModelSlot $slot): array
    {
        if (! config('coach.ai.fallback_to_env', true)) {
            return [];
        }

        $configuredFailover = config('coach.ai.failover', []);
        $providers = [];

        if (is_array($configuredFailover) && $configuredFailover !== []) {
            foreach ($configuredFailover as $key => $entry) {
                $providerName = is_string($key) ? $key : (is_string($entry) ? $entry : null);

                if ($providerName === null || ! $this->instanceProviderIsUsable($providerName)) {
                    continue;
                }

                $model = is_array($entry)
                    ? ($entry[$slot->value] ?? null)
                    : null;

                $providers[$providerName] = is_string($model) && $model !== ''
                    ? $model
                    : $this->defaultModelForInstanceProvider($providerName, $slot);
            }

            return $providers;
        }

        $defaultProvider = (string) config('coach.ai.default_provider', config('ai.default', 'gemini'));

        if ($defaultProvider === '' || ! $this->instanceProviderIsUsable($defaultProvider)) {
            return [];
        }

        return [
            $defaultProvider => $this->defaultModelForInstanceProvider($defaultProvider, $slot),
        ];
    }

    protected function instanceProviderIsUsable(string $providerName): bool
    {
        $providerConfig = config("ai.providers.{$providerName}");

        if (! is_array($providerConfig)) {
            return false;
        }

        $driver = AiProviderDriver::tryFrom((string) ($providerConfig['driver'] ?? $providerName));

        if ($driver !== null && ! $driver->requiresApiKey()) {
            return true;
        }

        $key = $providerConfig['key'] ?? null;

        if (is_string($key) && trim($key) !== '') {
            $this->activeSecrets[] = $key;

            return true;
        }

        return false;
    }

    protected function defaultModelForInstanceProvider(string $providerName, ModelSlot $slot): string
    {
        $configured = config("coach.models.{$slot->value}");

        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        $driver = AiProviderDriver::tryFrom($providerName) ?? AiProviderDriver::Gemini;

        return $slot === ModelSlot::Interactive
            ? $driver->defaultInteractiveModel()
            : $driver->defaultBackgroundModel();
    }

    protected function decryptProfileApiKey(UserAiProvider $profile): ?string
    {
        $credential = $profile->credential;

        if ($credential === null || $credential->isRevoked()) {
            return null;
        }

        try {
            $payload = $credential->decryptPayload(
                actorContext: 'ai_provider_resolver',
                target: (string) $profile->driver,
            );
        } catch (Throwable) {
            return null;
        }

        $apiKey = $payload['api_key'] ?? null;

        return is_string($apiKey) && trim($apiKey) !== '' ? trim($apiKey) : null;
    }

    /**
     * @return list<string>
     */
    protected static function resolveHostIps(string $host): array
    {
        $ips = [];

        $ipv4s = @gethostbynamel($host);
        if (is_array($ipv4s)) {
            foreach ($ipv4s as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    $ips[] = $ip;
                }
            }
        }

        return $ips;
    }
}
