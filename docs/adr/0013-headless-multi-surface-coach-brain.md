# ADR 0013 — Headless Multi-Surface Coach Brain (API-First Architecture)

- **Status:** Accepted
- **Date:** 2026-12-24
- **Amends:** [ADR 0004](./0004-layer-owned-filament-ui-lives-inside-the-layer.md), [ADR 0005](./0005-shared-ui-lives-in-app-livewire.md), [ADR 0007](./0007-chat-centric-workspace-and-tool-contribution.md)
- **Refines UI delivery in:** [ADR 0008](./0008-abstract-model-providers-byok-and-failover.md), [ADR 0010](./0010-human-in-the-loop-tool-approvals.md), [ADR 0011](./0011-agent-computer-isolated-execution-runtime.md), [ADR 0012](./0012-secure-credential-cards-and-secret-vault.md)

## Context

ADRs `0004`, `0005`, and `0007` assumed Coach's primary user interface
was a Filament + Livewire panel inside the Laravel repository. That
assumption carried over into early drafts of ADRs `0008–0012`, which
sketched Filament settings pages and Livewire chat cards for BYOK
Provider Profiles, Human-in-the-Loop Tool Approvals, Agent Computer
setup, and Secure Cards.

As the product vision crystallized, that single-panel architecture
became a bottleneck:

- **Coach is meant to be an everywhere, liquid personal accountability
  entity.** A user wants their single Coach Brain (Goals, Actions,
  Signals, Memory, BYOK Provider Profiles, Secure Cards, and isolated
  Computer) to materialize across a dedicated Web app (Next.js), future
  native desktop and mobile apps (iOS, macOS, Windows, Linux), coding
  agents (Antigravity, Claude Code, Cursor, Codex via MCP), Email,
  messaging apps (WhatsApp, Telegram), speakers, and even landline phone
  calls — with **1-time configuration** and continuous shared state.
- **Building new UI in Filament creates dead-end investment.** Every new
  product screen built in Filament/Livewire would need to be rebuilt for
  the standalone Web app and native apps anyway, while leaving non-web
  Surfaces without a first-class API contract.
- **Deterministic Pack Tools must stay zero-token across Surfaces.**
  Users need fast, deterministic Tools (Plan, Contacts, Finance Budget,
  and future marketplace/fork Packs) that run without LLM token spend,
  paired with on-demand Python/code execution inside their isolated
  Computer when ad-hoc automation is needed.
- **Security cannot be flattened across Surfaces.** A voice phone call
  or speaker conversation must never connect external apps, collect
  passwords/API keys, or silently approve high-impact actions.

## Decision

### 1. Headless, API-First Coach Brain; Freeze Legacy Filament UI

This Laravel repository becomes the **headless Coach Brain**: the single
authoritative, multi-tenant backend exposing one canonical protocol
suite for every **Surface**:

- **Versioned HTTP API (`/api/v1/*`) + Server-Sent Events (SSE)** for
  streaming Agent turns, tool activity, approval prompts, Secure Card
  requests, and Computer browser-handoff sessions — authenticated via
  scoped Laravel Sanctum Bearer tokens.
- **Remote Streamable HTTP MCP Server (`/mcp`)** via `laravel/mcp` for
  coding agents, exposing fast direct Core state tools (zero double-LLM
  hop) alongside conversational coaching (`ask_coach`).
- **Pluggable Surface Adapters** (starting with Email, followed by
  WhatsApp, Telegram, and Brazil PSTN/Landline Voice in dedicated
  follow-up PRDs) normalized into the same tenant-scoped conversation
  and capability pipeline.

**Legacy UI policy:** Existing Filament/Livewire pages and `app/Livewire`
components are **frozen** (kept working and passing tests until the
standalone Next.js Web Surface reaches parity), and **no new product UI
is built in Filament**. Every new feature from ADRs `0008–0012` ships as
headless Core/Agent/Pack API contracts first.

### 2. Canonical `Surface` Model, Capabilities & 1-Time Pairing

Adopt **`Surface`** as the canonical glossary term (replacing *Client*
and *Channel*). Every connected interface is represented by a
tenant-owned `UserSurface` model (enforced by the `owner` global scope)
declaring:

- `kind` (`web`, `ios`, `macos`, `windows`, `linux`, `mcp`, `email`, and
  future `whatsapp`, `telegram`, `phone_call`, `speaker`)
- `label`, `last_seen_at`, `revoked_at`
- `trust_level`: `trusted_visual`, `headless_authenticated`, or
  `ambient_unverified`
- `capabilities`: explicit set from `text`, `audio`, `sse`, `approvals`,
  `secure_cards`, `browser_handoff`, `manage_connections`
- optional dedicated endpoint / adapter metadata (e.g., per-user email
  reply route or future dedicated phone/WABA/bot identifiers)

**1-Time Pairing:** A Trusted Visual Surface issues a short-lived,
single-use hashed pairing token (`SurfacePairingToken`) scoped to a
target Surface kind and capability profile. The new device or coding
agent exchanges that pairing token once to receive its scoped Sanctum
Bearer token and Brain endpoint metadata — zero manual copying of
passwords or BYOK keys across devices.

### 3. Diligent Human Connection Invariant

Server-side middleware and policies enforce a strict trust boundary:

- Creating/rotating/revoking **Secure Cards**, connecting external apps
  (email accounts, social networks, BYOK Provider Profiles, Computer
  VPS), pairing/revoking Surfaces, and approving high-impact
  `Approvable` Agent Tools require a **`trusted_visual`** Surface with
  the matching capability.
- Non-visual Surfaces (Email, MCP, and future Voice/Speaker/Messaging)
  are rejected at the server boundary if they attempt restricted
  mutations. When an Agent turn on a non-visual Surface triggers an
  `Approvable` tool or needs a missing `SecureCard`, the Brain persists
  the paused turn and escalates it to the user's pending queue for
  resolution on any Trusted Visual Surface.

### 4. Headless Domain Pack APIs & Declarative Tool Manifests

Preserve the three-layer architecture (Core, Agent, Domain Packs) while
shifting Pack UI contribution from Livewire-only components to
API-first contracts:

- Domain Packs self-register their versioned JSON endpoints under
  `/api/v1/packs/<pack>/*` from their ServiceProvider (starting with
  Finance at `/api/v1/packs/finance/*`). Disabling a Pack removes its
  routes, Tool Manifests, Signals, Agent Tools, Skills, Tips, and
  Placeholders together.
- `ToolRegistry` expands its Tool descriptor to publish API endpoint
  metadata and an optional **declarative UI schema** (lists, metrics,
  tables, forms) alongside legacy Livewire metadata. First-party Visual
  Surfaces render rich native views for Core and Finance Tools while
  automatically rendering community/marketplace Pack Tools from their
  declarative schema without requiring a client binary update.

### 5. Shared Canonical Conversations & Ambient Routing

Every Goal keeps a single canonical Conversation shared across all
Surfaces (switching from Next.js Web to iOS to MCP preserves full
continuity). Goal-less Surfaces (Email, MCP `ask_coach`, future Voice
and Messaging) submit turns through a unified ambient entry point that
routes to the matching Goal's canonical Conversation (or falls back to
the holistic `general` Goal).

### 6. Dual-Driver Dedicated Surface Endpoints

Communication Surfaces (Email, and future Telegram, WhatsApp, and
Brazil PSTN/Landline Voice) use **dedicated per-user endpoints/numbers**
behind a dual-driver `SurfaceAdapter` contract matching the BYO + Coach
Cloud pattern of ADRs `0008` and `0011`:

- **Self-serve / BYO driver**: self-hosters connect their own carrier,
  Meta/Twilio WhatsApp token, `@BotFather` token, or Resend domain via a
  **Secure Card**.
- **Coach Cloud managed driver**: Coach Cloud provisions and maps
  dedicated tenant endpoints (e.g., CNPJ/Trust Hub Anatel-compliant
  Brazil DIDs, Meta Tech Provider Embedded Signup WABAs, or managed
  reply addresses) 1:1 to each user's `UserSurface`.

## Consequences

- **One backend serves every Surface**: the upcoming Next.js Web app,
  future iOS/macOS/Windows/Linux apps, coding agents over `/mcp`, and
  communications adapters all speak one versioned contract with
  consistent multi-tenant isolation and dual-locale (`pt_BR` / `en`)
  localization.
- **No wasted Filament UI work**: ADRs `0008`, `0010`, `0011`, and
  `0012` deliver their Settings, Approval Cards, Browser Handoff, and
  Secure Cards as `/api/v1/*` + SSE contracts instead of new Filament
  pages.
- **Legacy web UI stays stable during migration**: existing self-hosted
  users keep working on the frozen Filament panel until Next.js reaches
  parity, at which point Filament can be cleanly retired in a future
  ADR.
- **New infrastructure dependencies**: requires `laravel/sanctum` for
  scoped Surface Bearer tokens (pending explicit user approval on the
  first API slice); reuses `laravel/mcp` (already installed).
- **Portability invariant**: keeping every Brain entity cleanly keyed to
  `user_id` prepares for a follow-up 1-step encrypted Brain Export /
  Import flow so users can move their Brain between self-hosted and
  Coach Cloud hosts effortlessly.

## Alternatives considered

- **Migrate the Laravel web UI to Inertia + React**: rejected because
  Coach is not just a web app — future native iOS/macOS/Windows/Linux
  apps and MCP/Voice Surfaces still require a full REST + SSE API.
  Inertia would force maintaining duplicate Inertia page controllers
  alongside `/api/v1/*` controllers. A standalone Next.js Web Surface
  consumes the exact same `/api/v1/*` contract as every native app.
- **Continue building product UI in Filament/Livewire**: rejected
  because it locks BYOK setup, Secure Cards, Computer handoff, and
  deterministic Tools to one server-rendered admin panel, contradicting
  the multi-Surface vision.
- **Shared multi-user bot / phone number for messaging and voice**:
  rejected in favor of dedicated per-user endpoints/numbers so each
  user's Coach feels like a personal, private entity with clean tenant
  routing and zero shared-inbox ambiguity.
- **Allow voice/messaging Surfaces to configure apps or secrets**:
  rejected due to security and phishing risks; diligent human consent on
  a Trusted Visual Surface is non-negotiable.

## Why this matters

Without ADR 0013, contributors reading ADRs `0004`, `0005`, `0007`, and
the Filament sketches in `0008–0012` would keep adding Filament pages
and Livewire components that diverge from the API-first Brain. This ADR
locks the boundary: **Laravel is the headless multi-Surface Coach Brain;
every visual experience is a Surface consuming `/api/v1/*` and SSE.**
