<?php

declare(strict_types=1);

namespace App\Agent\Services;

use InvalidArgumentException;

/**
 * Resolved provider/model failover target ready to hand directly to
 * laravel/ai's prompt(..., provider: $target->providers) or stream().
 */
final readonly class ModelTarget
{
    /**
     * @param  array<string, string>  $providers  Ordered [providerName => modelId] failover map.
     * @param  'byok'|'instance'  $source
     */
    public function __construct(
        public array $providers,
        public string $source,
    ) {
        if ($this->providers === []) {
            throw new InvalidArgumentException('ModelTarget requires at least one provider.');
        }
    }

    public function primaryProvider(): string
    {
        return (string) array_key_first($this->providers);
    }

    public function primaryModel(): string
    {
        return $this->providers[$this->primaryProvider()];
    }
}
