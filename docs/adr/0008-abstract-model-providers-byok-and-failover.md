# ADR 0008 — Abstract Model/Provider Layer, Per-User BYOK, Failover, and Agent Hardening

- **Status:** Proposed (UI delivery refined by [ADR 0013](./0013-headless-multi-surface-coach-brain.md))
- **Date:** 2026-12-23

> **Note (2026-12-24, ADR 0013):** BYOK Provider Profile configuration
> ships via the Coach Brain HTTP API (`/api/v1/ai-providers`) for
> Trusted Visual Surfaces rather than a new Filament settings page.

## Context

Coach currently hardcodes Google Gemini at every LLM invocation site:

- `app/Agent/Services/CoachInteraction.php` passes `provider: Lab::Gemini`
- `app/Console/Commands/CoachMorningPing.php`, `CoachWeeklyBriefing.php`,
  and `CoachStuckCheck.php` hardcode both `provider: Lab::Gemini` and
  `model: 'gemini-2.5-flash'`
- `app/Domains/Finance/Console/Commands/CoachMonthlyBudgetReminder.php`
  hardcodes `provider: Lab::Gemini`
- `config/coach.php` assumes Gemini model IDs under `coach.models.*`
- `app/Agent/Agents/CoachAgent.php` declares no `laravel/ai` v1
  guardrail or caching attributes (`#[RepairToolCalls]`, `#[MaxSteps]`,
  `#[Timeout]`, `#[CacheInstructions]`, `#[CacheToolDefinitions]`)

This creates three problems as Coach evolves into both a forkable
self-hosted platform and a multi-tenant SaaS:

1. **Vendor lock-in**: users cannot choose Anthropic, OpenAI,
   OpenRouter, Ollama, or OpenAI-compatible providers without editing
   PHP code.
2. **No BYOK (Bring Your Own Key)**: in a multi-tenant deployment,
   every user shares one instance-wide `GEMINI_API_KEY`. Users who want
   to supply their own API keys, pick their own models, or run local
   models cannot do so.
3. **No failover or loop hardening**: a single provider outage or rate
   limit breaks chat and scheduled pings outright; hallucinated tool
   names or runaway tool loops have no SDK-level recovery or bounds.

`laravel/ai` v1.7 now ships first-party primitives that directly solve
these: runtime on-demand providers via `AiManager::build(array $config)`
(automatically flushed between queue jobs and Octane requests by
`AiServiceProvider::registerStateFlushing()`), array-based provider
failover (`provider: [$primary, $fallback]`), and declarative agent
attributes.

## Decision

### 1. Declarative Agent Hardening on `CoachAgent` (Slice 1)

Apply five `laravel/ai` v1 attributes directly to `CoachAgent`:

- `#[RepairToolCalls]` — automatically feeds unknown tool-name errors
  back to the model with the list of valid tools (adding one implicit
  repair step) instead of failing the turn.
- `#[MaxSteps(10)]` — caps multi-step tool loops per turn so a confused
  model cannot spin indefinitely.
- `#[Timeout(120)]` — explicit upper bound on provider HTTP calls
  (matching interactive streaming needs without hanging workers).
- `#[CacheInstructions]` and `#[CacheToolDefinitions]` — enable prompt
  caching on providers that support explicit cache breakpoints
  (Anthropic, Bedrock, OpenRouter) and safely no-op on providers with
  implicit/automatic caching (Gemini, OpenAI).

### 2. Abstract Model Slots & `ModelRouter` (Slice 2)

No code outside the Agent's provider-resolution service may name a
concrete provider (`Lab::Gemini`) or model string (`gemini-2.5-flash`).

Coach standardizes on two **abstract model slots** (`ModelSlot` enum):

- `ModelSlot::Interactive` — high-reasoning model for multi-tool chat
  turns in the Workspace.
- `ModelSlot::Background` — fast, low-cost model for scheduled pings,
  email replies, and lightweight single-shot prompts.

All call sites (`CoachInteraction`, Core scheduled commands, Pack
scheduled commands) request a slot via `AiProviderResolver` (in
`app/Agent/Services/`), which returns a resolved `ModelTarget`:

- ordered list of runtime provider names (for `laravel/ai` failover),
- corresponding model map (`[providerName => modelId]`),
- or a clean `AiNotConfiguredException` when neither user BYOK nor
  instance defaults exist.

### 3. Per-User BYOK (`UserAiProvider`) with `.env` Fallback

Add a user-owned model `App\Agent\Models\UserAiProvider`
(`user_ai_providers` table) with the mandatory `owner` global scope
(filtering by `auth()->id()`):

| Column | Type | Notes |
| --- | --- | --- |
| `id` | `bigIncrements` | Primary key |
| `user_id` | `foreignId` (indexed) | Owner tenant (cascade delete) |
| `label` | `string(80)` | User-friendly name (e.g. "My Anthropic", "Local Ollama") |
| `driver` | `string(40)` | Supported `laravel/ai` driver: `gemini`, `anthropic`, `openai`, `openrouter`, `ollama`, `openai-compatible` |
| `api_key` | `text` (nullable, `encrypted` cast) | Stored encrypted via Laravel `APP_KEY`; nullable only for local `ollama` / unauthenticated compatible endpoints |
| `base_url` | `string(255)` (nullable) | Required for `ollama` / `openai-compatible`; optional override for others |
| `interactive_model` | `string(120)` | Concrete model ID for `ModelSlot::Interactive` |
| `background_model` | `string(120)` | Concrete model ID for `ModelSlot::Background` |
| `priority` | `unsignedSmallInteger` | Failover order (lower number = tried first) |
| `is_enabled` | `boolean` (default `true`) | Allows pausing a provider without deleting its key |
| `last_verified_at` | `timestamp` (nullable) | Set when the user's "Test connection" succeeds |
| `timestamps` | — | Standard timestamps |

#### Resolution precedence

1. **User BYOK profiles**: query enabled `UserAiProvider` rows for the
   acting `User` ordered by `priority ASC, id ASC`.
   - For each row, register an ephemeral runtime provider via
     `AiManager::build([...])` named `user_{userId}_provider_{rowId}`
     (never colliding with built-in `Lab` enum names or `config/ai.php`
     keys).
   - Build a failover map `[$runtimeName => $modelForSlot, ...]` and
     pass it directly to `laravel/ai`'s `prompt()` / `stream()`.
2. **Instance `.env` fallback**: if the user has zero enabled
   `UserAiProvider` rows (the common self-hosted single-user path),
   resolve from `config('coach.ai.failover')` / `config('coach.ai.default_provider')`
   using `config('coach.models.interactive')` and
   `config('coach.models.background')`.
   - Existing `GEMINI_API_KEY` + `COACH_MODEL_INTERACTIVE` /
     `COACH_MODEL_BACKGROUND` `.env` files keep working with zero
     breaking changes.

#### Provider failover mechanics

`laravel/ai` natively accepts an associative `[provider => model]`
failover array (e.g. `['user_1_provider_2' => 'claude-sonnet-4-5', 'user_1_provider_5' => 'gemini-2.5-pro']`). When the primary provider
fails with a rate limit, timeout, or 5xx error, the SDK automatically
fails over to the next entry and dispatches `AgentFailedOver` /
`ProviderFailedOver`, which Coach logs (never logging API keys) for
observability.

### 4. BYOK Management UI (Filament & Secure Cards)

Expose a user-scoped **AI Providers** settings page (accessible from the
user menu, localized in both `pt_BR` and `en`) built on Coach's reusable
**Secure Card** pattern ([ADR 0012](./0012-secure-credential-cards-and-secret-vault.md)):

- Add / edit / reorder / enable / disable `UserAiProvider` profiles,
  backing secret storage through `SecureCredential` (write-only masked
  inputs, encrypted via `SecretEncrypter`, audited on create/rotate/use/revoke).
- API keys are write-only in the UI: after saving, show only a masked
  hint (e.g., `sk-ant-…9f2a`), never echo the plaintext secret back into
  Livewire payloads or HTML.
- Provide a **Test connection** action that runs a minimal 1-token
  probe (`agent()->prompt('Reply OK', provider: ..., model: ...)`) and
  records `last_verified_at` or surfaces the provider error clearly.
- Validate `base_url` against SSRF rules when `driver` is
  `openai-compatible` in cloud/multi-tenant mode (allow loopback/private
  URLs only when explicitly permitted via `COACH_ALLOW_LOCAL_AI_URLS=true`
  for self-hosters running Ollama).

### 5. Security & Multi-Tenant Invariants

- `UserAiProvider` MUST enforce the `owner` global scope and have
  dedicated cross-tenant isolation tests.
- Plaintext API keys MUST NEVER appear in logs, exception messages,
  Livewire public properties, Blade HTML, or `CoachMemory`.
- Runtime provider configs built via `AiManager::build()` carry the
  user's ID in their name and rely on `AiServiceProvider`'s state
  flushing; console commands iterating over multiple users MUST isolate
  each user's runtime provider name so User A's provider is never reused
  for User B.

## Consequences

- Coach becomes genuinely model-agnostic: self-hosters can keep a simple
  `.env`, power users can bring Anthropic/OpenAI/Gemini/OpenRouter/Ollama
  keys, and SaaS deployments can operate in pure BYOK mode (by omitting
  instance API keys in `.env`).
- `CoachMonthlyBudgetReminder` (in the Finance pack) and Core's
  scheduled commands stop importing `Laravel\Ai\Enums\Lab` and instead
  ask `AiProviderResolver` for `ModelSlot::Background`.
- Streaming prompt tests and command tests stay fast via
  `CoachAgent::fake()`.
- Minor tradeoff: model-specific quirks (like Gemini's strict array
  `items` schema requirement noted in `ShareViaEmail`) must stay
  compatible with the strictest supported provider's JSON Schema rules
  — an existing habit Coach already enforces via `ToolSchemasTest`.

## Alternatives considered

- **Global `.env` provider switch only (no per-user BYOK).** Simpler,
  but blocks multi-tenant BYOK and forces every user on a hosted
  instance onto one operator-paid key.
- **Store BYOK columns directly on `users`.** Avoids a join table, but
  cannot represent ordered failover chains (primary + fallback providers)
  or multiple endpoints cleanly.
- **Custom HTTP client / LiteLLM proxy required.** Adds operational
  infrastructure for every self-hoster when `laravel/ai` v1 already
  ships native gateways for all 6 target drivers + `AiManager::build()`.

## Implementation slices

- **Slice 1 (PR 1)**: Add `#[RepairToolCalls]`, `#[MaxSteps]`,
  `#[Timeout]`, `#[CacheInstructions]`, `#[CacheToolDefinitions]` to
  `CoachAgent` + unit tests verifying attributes and step caps.
- **Slice 2a (PR 2)**: `ModelSlot` enum, `UserAiProvider` model +
  migration, `AiProviderResolver`, refactor all 5 hardcoded `Lab::Gemini`
  call sites, failover & multi-tenant isolation tests.
- **Slice 2b (PR 3)**: Filament BYOK settings UI (create/edit/reorder/
  test connection) + `pt_BR`/`en` copy + SSRF validation on `base_url`.
