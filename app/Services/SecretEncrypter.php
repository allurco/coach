<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Contracts\Encryption\Encrypter as EncrypterContract;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Encrypts and decrypts SecureCredential payloads using an optional
 * dedicated COACH_VAULT_KEY, falling back cleanly to Laravel's APP_KEY
 * encrypter for zero-config self-hosted setups (see ADR 0012).
 */
class SecretEncrypter
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function encryptArray(array $payload): string
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $this->encrypter()->encryptString($json);
    }

    /**
     * @return array<string, mixed>
     */
    public function decryptArray(string $ciphertext): array
    {
        $json = $this->encrypter()->decryptString($ciphertext);
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw new RuntimeException('Decrypted credential payload is not an array.');
        }

        return $decoded;
    }

    /**
     * Build a safe masked suffix hint without revealing short secrets.
     */
    public function maskHint(string $secret): string
    {
        $trimmed = trim($secret);

        if (mb_strlen($trimmed) < 8) {
            return '••••';
        }

        return '••••'.mb_substr($trimmed, -4);
    }

    protected function encrypter(): EncrypterContract
    {
        $vaultKey = config('coach.vault.key');

        if (! is_string($vaultKey) || trim($vaultKey) === '') {
            return Crypt::getFacadeRoot();
        }

        $key = Str::startsWith($vaultKey, 'base64:')
            ? base64_decode(Str::after($vaultKey, 'base64:'), true)
            : $vaultKey;

        if (! is_string($key) || $key === '') {
            throw new RuntimeException('Configured COACH_VAULT_KEY is invalid.');
        }

        $cipher = (string) config('app.cipher', 'AES-256-CBC');

        return new Encrypter($key, $cipher);
    }
}
