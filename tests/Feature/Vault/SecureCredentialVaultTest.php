<?php

use App\Models\CredentialAuditLog;
use App\Models\SecureCredential;
use App\Models\User;
use App\Services\SecretEncrypter;
use App\Services\SecretScrubber;
use Illuminate\Support\Facades\DB;

it('encrypts secrets at rest, hides raw payloads from serialization, and audits lifecycle events', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $plaintextKey = 'sk-ant-api03-super-secret-value-9f2a';

    $credential = SecureCredential::storeFor(
        user: $user,
        kind: 'ai_provider_key',
        label: 'Primary Anthropic',
        payload: ['api_key' => $plaintextKey],
        scope: ['provider' => 'anthropic'],
        hintSource: $plaintextKey,
        actorContext: 'settings_ui',
    );

    // Raw DB column must never contain the plaintext secret.
    $rawPayload = (string) DB::table('secure_credentials')
        ->where('id', $credential->id)
        ->value('payload');

    expect($rawPayload)->not->toContain($plaintextKey)
        ->and($credential->hint)->toBe('••••9f2a')
        ->and($credential->toArray())->not->toHaveKey('payload')
        ->and($credential->toJson())->not->toContain($plaintextKey);

    // Safe metadata exposes only opaque handle and non-secret fields.
    $safe = $credential->toSafeMetadata();
    expect($safe['handle'])->toBe('sec_'.$credential->id)
        ->and($safe['label'])->toBe('Primary Anthropic')
        ->and($safe['hint'])->toBe('••••9f2a')
        ->and(json_encode($safe))->not->toContain($plaintextKey);

    // Decrypting updates last_used_at and records a `used` audit entry.
    $decrypted = $credential->decryptPayload(actorContext: 'ai_provider_resolver', target: 'anthropic');
    expect($decrypted)->toBe(['api_key' => $plaintextKey])
        ->and($credential->fresh()->last_used_at)->not->toBeNull();

    // Rotating replaces the secret + hint and records a `rotated` audit entry.
    $rotatedKey = 'sk-ant-api03-rotated-secret-value-7c1b';
    $credential->rotatePayload(['api_key' => $rotatedKey], hintSource: $rotatedKey, actorContext: 'settings_ui');

    expect($credential->fresh()->hint)->toBe('••••7c1b')
        ->and($credential->fresh()->decryptPayload(actorContext: 'test'))->toBe(['api_key' => $rotatedKey]);

    // Revoking blocks future decryption and records a `revoked` audit entry.
    $credential->revoke(actorContext: 'settings_ui');
    expect($credential->fresh()->isRevoked())->toBeTrue();

    expect(fn () => $credential->fresh()->decryptPayload(actorContext: 'test'))
        ->toThrow(RuntimeException::class);

    $actions = CredentialAuditLog::where('credential_id', $credential->id)
        ->orderBy('id')
        ->pluck('action')
        ->all();

    expect($actions)->toBe(['created', 'used', 'rotated', 'used', 'revoked']);
});

it('isolates SecureCredential and CredentialAuditLog across tenants via owner global scope', function () {
    $alice = User::factory()->create();
    $bob = User::factory()->create();

    $aliceCred = SecureCredential::storeFor(
        user: $alice,
        kind: 'ai_provider_key',
        label: 'Alice Key',
        payload: ['api_key' => 'sk-alice-secret-1111'],
        hintSource: 'sk-alice-secret-1111',
    );

    $bobCred = SecureCredential::storeFor(
        user: $bob,
        kind: 'ai_provider_key',
        label: 'Bob Key',
        payload: ['api_key' => 'sk-bob-secret-2222'],
        hintSource: 'sk-bob-secret-2222',
    );

    $this->actingAs($alice);

    expect(SecureCredential::pluck('id')->all())->toBe([$aliceCred->id])
        ->and(CredentialAuditLog::pluck('credential_id')->all())->toBe([$aliceCred->id]);

    $this->actingAs($bob);

    expect(SecureCredential::pluck('id')->all())->toBe([$bobCred->id])
        ->and(CredentialAuditLog::pluck('credential_id')->all())->toBe([$bobCred->id]);
});

it('supports an isolated COACH_VAULT_KEY distinct from APP_KEY', function () {
    $vaultKey = 'base64:'.base64_encode(random_bytes(32));
    config()->set('coach.vault.key', $vaultKey);

    $encrypter = new SecretEncrypter;
    $ciphertext = $encrypter->encryptArray(['api_key' => 'sk-isolated-vault-key']);

    expect($encrypter->decryptArray($ciphertext))->toBe(['api_key' => 'sk-isolated-vault-key']);

    // Default APP_KEY encrypter must not be able to decrypt a COACH_VAULT_KEY ciphertext.
    config()->set('coach.vault.key', null);
    $fallbackEncrypter = new SecretEncrypter;

    expect(fn () => $fallbackEncrypter->decryptArray($ciphertext))->toThrow(Throwable::class);
});

it('masks short secrets without exposing characters', function () {
    $encrypter = new SecretEncrypter;

    expect($encrypter->maskHint('short'))->toBe('••••')
        ->and($encrypter->maskHint('sk-proj-12345678abcd'))->toBe('••••abcd');
});

it('scrubs plaintext, base64, and url-encoded secret variants from tool output', function () {
    $secret = 'sk-ant-api03-Secret/Value+1234=';
    $scrubber = new SecretScrubber;

    $output = implode("\n", [
        "raw: {$secret}",
        'b64: '.base64_encode($secret),
        'rawurl: '.rawurlencode($secret),
        'url: '.urlencode($secret),
        'safe: hello world',
    ]);

    $scrubbed = $scrubber->scrub($output, [$secret, '', 'abc']);

    expect($scrubbed)
        ->not->toContain($secret)
        ->not->toContain(base64_encode($secret))
        ->not->toContain(rawurlencode($secret))
        ->not->toContain(urlencode($secret))
        ->toContain('[REDACTED]')
        ->toContain('safe: hello world');
});
