# ADR 0012 — Secure Credential Cards (Zero-LLM-Exposure Secret Vault)

- **Status:** Proposed (UI delivery refined by [ADR 0013](./0013-headless-multi-surface-coach-brain.md))
- **Date:** 2026-12-23

> **Note (2026-12-24, ADR 0013):** Secure Cards ship via the write-only
> Coach Brain HTTP/SSE API (`/api/v1/credentials/*`) enforced for
> Trusted Visual Surfaces rather than new Livewire/Filament components.

## Context

Across the new agentic roadmap, users need to save sensitive credentials
in Coach:

- **BYOK LLM API keys** ([ADR 0008](./0008-abstract-model-providers-byok-and-failover.md)):
  Gemini, Anthropic, OpenAI, OpenRouter, or custom endpoint keys.
- **Own-VPS / Computer credentials** ([ADR 0011](./0011-agent-computer-isolated-execution-runtime.md)):
  SSH private keys, VPS host/fingerprint config, or third-party service
  tokens used inside the Computer.
- **External service & website credentials**: API tokens or site logins
  the user wants Coach to remember and reuse safely (e.g., for browser
  automation or pack integrations).

In a chat-first AI product, naive credential handling fails in three
ways:

1. **Chat-history leakage**: if the Agent asks *"paste your API key
   here"*, the plaintext secret lands in `agent_conversation_messages`,
   is sent to the LLM provider on every subsequent turn, and risks being
   copied into `CoachMemory`.
2. **Livewire snapshot / HTML leakage**: returning saved plaintext keys
   in Livewire public properties exposes them in browser DOM payloads,
   network responses, and server error traces.
3. **Prompt-injection exfiltration**: if the LLM can read raw secret
   values via a tool or see them echoed in shell output, a malicious
   webpage or PDF could trick the agent into emailing or printing them.

## Decision

### 1. Secure Cards as the Single Pattern for Saving Credentials

Introduce **Secure Card** (defined in [CONTEXT.md](../../CONTEXT.md)) as
Coach's canonical UI + storage pattern for every user-supplied secret —
usable **both** in dedicated Settings pages (AI Providers, My Computer,
Credentials Vault) **and** inline in the Workspace chat.

**How an inline Secure Card works in the Workspace:**

1. When the Agent needs a credential that does not yet exist (e.g., a
   BYOK key, a service API token, or a site login), it calls a safe
   request tool (`RequestSecureCard`) — NEVER asking the user to type a
   secret into chat.
2. The Workspace renders a **Secure Card** UI component inline (visually
   distinct locked/shield card with masked `type="password"` inputs,
   explicit scope/domain binding, and a **Save securely** button).
3. Submitting the card posts directly to a dedicated Livewire action
   that encrypts and persists the secret to the database, **immediately
   clears the plaintext Livewire property** (so it is never serialized
   back in the response snapshot), and collapses the card into a
   **sealed state** showing only:
   - Label and kind badge (e.g., `API Key`, `Website Login`, `SSH Key`)
   - Scoped target (provider or allowed domain, e.g., `api.openai.com`)
   - Masked hint (last 4 characters only, e.g., `••••9f2a`)
   - Actions: **Rotate**, **Test**, **Revoke**
4. Only a non-secret confirmation event (*"Saved Secure Card `openai-main`
   (handle `sec_01...`)"*) is appended to the conversation so the Agent
   can continue without ever seeing the secret bytes.

### 2. Data Model (`secure_credentials` + `credential_audit_logs`)

`App\Models\SecureCredential` (lives in Core so both Agent BYOK/Computer
and future Domain Packs can store user-owned secrets safely, with
Coach's mandatory `owner` global scope filtering by `auth()->id()`):

| Column | Type | Notes |
| --- | --- | --- |
| `id` | `ulid` (`char(26)`) | Opaque handle (`sec_...` when displayed to the LLM) |
| `user_id` | `foreignId` (indexed) | Owner tenant (cascade delete) |
| `kind` | `string(40)` | `ai_provider_key`, `service_token`, `site_login`, `ssh_key` |
| `label` | `string(80)` | Human-friendly name shown to user and LLM |
| `scope` | `json` | Explicit binding: provider name (`anthropic`), allowed origins/domains (`["portal.example.com"]`), or allowed tool keys |
| `payload` | `longText` (`encrypted:array` cast) | Encrypted JSON secret fields (`api_key`, `username`/`password`, `private_key`, etc.) |
| `hint` | `string(32)` (nullable) | Non-sensitive display hint (e.g., last 4 chars `••••9f2a` or username prefix) |
| `last_used_at` | `timestamp` (nullable) | Updated on every server-side decryption |
| `last_verified_at` | `timestamp` (nullable) | Set when a connection test succeeds |
| `revoked_at` | `timestamp` (nullable) | Soft-revocation timestamp (revoked secrets cannot be decrypted) |
| `timestamps` | — | Standard timestamps |

`App\Models\CredentialAuditLog` (with `owner` global scope): logs every
`created`, `rotated`, `used`, `denied_scope_mismatch`, and `revoked`
event (`user_id`, `credential_id`, `action`, `actor_context`,
`target_domain_or_provider`, `created_at`) — never storing secret values.

### 3. Encryption & Key Management

- All secret payloads are encrypted at rest via Laravel's authenticated
  encryption (`AES-256-GCM` / `AES-256-CBC` + HMAC).
- Support an optional dedicated `COACH_VAULT_KEY` env var (falling back
  to `APP_KEY` for zero-config self-hosters) wrapped in a thin
  `SecretEncrypter` service so production SaaS operators can isolate and
  rotate vault encryption keys independently of session/cookie signing
  (`APP_KEY` + Laravel `APP_PREVIOUS_KEYS` rotation).
- `SecureCredential::$hidden` ALWAYS includes `payload` so accidental
  `toArray()` / JSON serialization never leaks secrets.

### 4. Zero-LLM-Exposure Execution Rules (Non-Negotiable)

1. **Opaque handles only in prompts & tools**: the LLM only ever sees
   `{id, label, kind, scope, hint}`. No Agent Tool may ever return a
   decrypted secret to the model.
2. **Server-side late decryption**:
   - **BYOK LLM providers (ADR 0008)**: `AiProviderResolver` decrypts
     the key in PHP memory strictly when constructing the runtime
     `AiManager::build()` instance.
   - **Browser logins on the Computer (ADR 0011)**: if a user explicitly
     stores a `site_login` Secure Card bound to `allowed_domains`, the
     Coach backend (never the LLM) verifies the active browser page's
     exact origin matches `allowed_domains`, requires a deterministic
     `Approvable` consent tap ([ADR 0010](./0010-human-in-the-loop-tool-approvals.md))
     before filling, and injects the password directly via Playwright's
     stdin/secret channel without passing the plaintext through LLM tool
     arguments or chat logs. For banking/2FA/CAPTCHA flows, interactive
     `noVNC` handoff (ADR 0011) remains preferred so Coach stores zero
     passwords at all.
   - **CLI / API tokens on the Computer (ADR 0011)**: passed strictly as
     ephemeral per-command environment variables for approved commands —
     never written to `/workspace` files.
3. **Output scrubbing**: every Computer `exec()` and tool output passes
   through a `SecretScrubber` that redacts any active credential values
   (and their base64/URL-encoded variants) with `[REDACTED]` before
   returning output to the LLM or persisting logs.
4. **Chat warning guardrail**: if a user accidentally pastes something
   matching common secret patterns (`sk-ant-...`, `sk-proj-...`,
   `AIza...`, `-----BEGIN ... PRIVATE KEY-----`) directly into the chat
   input, the Workspace intercepts it client/server-side before sending
   to the LLM and offers to store it in a **Secure Card** instead.

## Consequences

- BYOK keys (ADR 0008), Own-VPS SSH keys (ADR 0011), and future service
  or browser credentials all share one audited, encrypted storage
  foundation and one consistent Secure Card UX.
- Even under prompt injection inside a webpage or uploaded PDF, the LLM
  cannot read or exfiltrate stored credentials because it only ever sees
  opaque handles and scrubbed tool outputs.
- Users get a clear, trustworthy UI for managing credentials (view
  sealed cards, see last-used audit trail, rotate or revoke in one
  click) in both `pt_BR` and `en`.
- Minor tradeoff: `UserAiProvider` (ADR 0008) and `UserComputer`
  (ADR 0011) reference a `secure_credential_id` FK (or embed the same
  `SecretEncrypter` + Secure Card Livewire component) instead of
  reinventing ad-hoc password inputs per feature.

## Alternatives considered

- **Separate encrypted columns + ad-hoc password inputs in each
  feature (BYOK, VPS, future packs).** Works for one feature, but
  duplicates masking, rotation, audit logging, secret scrubbing, and
  inline chat capture across every subsystem.
- **Store secrets inside `CoachMemory` or `.env` only.** `CoachMemory`
  is injected into LLM prompts (catastrophic leak); `.env` cannot serve
  multi-tenant per-user credentials.
- **Require an external KMS / Vault server (HashiCorp Vault, AWS KMS)
  out of the box.** Breaks Coach's zero-infra self-hosting story. Wrapping
  encryption behind a `SecretEncrypter` interface keeps Laravel's
  built-in encryption as the default while letting Coach Cloud plug in
  KMS envelope encryption later without changing callers.

## Implementation slices

- **Slice 2a (integrated with ADR 0008)**: `SecureCredential` +
  `CredentialAuditLog` models & migrations, `SecretEncrypter`
  (`COACH_VAULT_KEY` with `APP_KEY` fallback), `SecretScrubber`, and the
  reusable **Secure Card** Livewire component (masked write-only input →
  sealed card with Rotate/Revoke), used immediately by BYOK provider
  setup.
- **Slice 4/5 integration (with ADR 0010 & ADR 0011)**: inline
  `RequestSecureCard` Workspace flow, chat paste-secret interceptor,
  domain-pinned browser credential injection (behind `Approvable`), and
  full audit viewer in Settings (`pt_BR` + `en`).
