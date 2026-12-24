# Coach — Context

This is the glossary for the Coach codebase. Terms here are canonical;
use them exactly. Implementation details do not belong in this file —
this is a dictionary, not a spec.

## Coach

The product. A holistic, liquid personal accountability platform that
helps people unblock themselves and achieve their goals. Open-source
(`allurco/coach`). Forkable. The Laravel application is the headless,
API-first **Coach Brain**; chat is one capability, and each client or
communications endpoint is a **Surface** (not the product itself).

## Surface

Any interface where the user's Coach Brain materializes — a Next.js Web
app, native iOS/macOS/Windows/Linux apps, a coding agent via MCP, Email,
WhatsApp, Telegram, a smart speaker, or a landline phone call. Avoid
ambiguous terms like *Client* or *Channel*; use **Surface**.

Every connected Surface is registered as a tenant-owned, revocable
`UserSurface` record carrying a **trust level** (`trusted_visual`,
`headless_authenticated`, `ambient_unverified`) and explicit
**capabilities** (`text`, `audio`, `sse`, `approvals`, `secure_cards`,
`browser_handoff`, `manage_connections`). Surfaces connect via **1-time
pairing** so users never re-enter keys across devices.

**Diligent Human Connection Invariant:** Connecting external apps
(email, social networks, BYOK providers, Computer), saving or rotating
**Secure Cards**, and authorizing high-impact **Approvable** actions
strictly require a **Trusted Visual Surface**. Non-visual Surfaces
(landline voice, speakers, email, coding agents) never handle secrets or
app connections; they pause and escalate to a Trusted Visual Surface
(see [ADR 0013](docs/adr/0013-headless-multi-surface-coach-brain.md)).

## Domain Pack

A pack represents **a kind of life-thing the coach reasons about** —
a coarse-grained area of someone's life. Examples (planned, not all
shipped): Finance, Health, Career, Relationships, Study.

A Domain Pack owns the data, signals, and pack-specific behaviour
for its area. The Coach core knows nothing about Finance; the Finance
pack contributes Finance to the Coach.

**Counter-examples — these are not packs:**

- "Budgeting" is not a pack. It's one capability *inside* the Finance
  pack. Packs are domain-sized, not capability-sized.
- "Money Coach" is not a pack. That's a *coach edition* — a possible
  later concept where a fork pre-composes packs + persona + theme.
  Editions are deferred; packs are the unit we're designing now.

Finance is the first Domain Pack. Its existence proves the pack
contract — until a second pack exists, the contract is hypothetical.

## Goal

A user-defined focus area — "Pay off the credit card", "Run a 10k",
"Get my CNPJ regularised". Every Action and AgentConversation attaches
to a Goal. A user always has at least one active Goal.

A Goal carries a **label** that identifies which Domain Pack owns it
(see `Goal::LABELS`). Values like `finance`, `health`, `legal`,
`learning` correspond 1:1 to Domain Packs. `general` is the safe
fallback when no pack claims the goal.

This means: **Goal.label = Pack identifier.** A Goal labelled
`finance` is owned by the Finance pack; the pack's tools, signals,
and copy are the ones available to that Goal.

## Action

A single concrete commitment the user makes in service of a Goal —
"Cancel the second credit card by Friday", "Lift weights Tuesday".
Actions belong to the core, not to any pack. Any pack can produce
Actions; the core owns the lifecycle (pending, in-progress,
completed, cancelled, snooze).

The legacy `Action::CATEGORIES` enum mixes pack-specific values
(`financial`, `tax`) into a central list — that's a leak, not a
feature. Packs should contribute their own sub-categories; the
core should not enumerate them.

## Signal

A read-only summary a Domain Pack publishes about the user, intended
to be consumed by the agent when building a prompt. Examples:
"net monthly delta: −R$ 1,200" (Finance), "slept under 6h for 3
consecutive nights" (Health), "filed 0 invoices this month" (Legal).

Signals are how packs **talk to each other through the agent** — the
agent collects every enabled pack's signals on every prompt, so when
coaching a health goal it still sees the financial signal, and vice
versa. This is the mechanism behind the product's holistic stance:
*you can't coach health while ignoring debt.*

**Packs do not reference each other directly.** Finance never imports
Health. Cross-pack synthesis ("the user's back pain may be stress
from the budget shortfall") happens in the agent's reasoning, not
in pack code. The integrating intelligence is the LLM; packs only
publish facts.

## Agent

The coaching interpreter. Reads Signals from every enabled Domain
Pack, builds prompts, runs the LLM, persists conversations, and
emits coaching to the user. Lives in its own layer (`app/Agent/`),
separate from Domain Packs.

The Agent is **optional but singular**: a fork either ships with an
agent or without one, and if with one, it's a single coherent
agent — not a stack of agents the way Packs stack.

Agent-owned concepts:
- The coaching persona (the prompt voice)
- The prompt builder (composes core context + every enabled Pack's
  signals into the system prompt)
- The Agent Tool registry (the Agent Tools the agent may call — see
  **Agent Tool**, distinct from **Tool**)
- The Skill registry (the on-demand **Skills** the agent may load — see
  **Skill**)
- The Provider Profile & model router (BYOK credentials, abstract model
  slots, and failover — see **Provider Profile**)
- AgentConversation (the persisted thread per Goal)
- Agent Memory (free-form facts the agent stores about the user,
  pack-agnostic — currently `CoachMemory`)
- The optional per-user **Computer** runtime (see **Computer**)

The Agent is what makes Coach holistic in practice. Packs publish
facts in isolation; the Agent is the only thing that sees the whole
person at once.

## Tool

A **deterministic, zero-token user-facing capability** the user opens in
a Workspace — the Budget planner, the Plan, the Contacts manager. Tools
are what a Visual Surface's Workspace tab bar / right rail shows, and
what the core **ToolRegistry** advertises via the Tool Manifest API. A
Tool is either **core** (applies to every Goal — Plan, Contacts) or
**pack-contributed** (scoped to a Pack's Goals — Budget belongs to
Finance). Each Pack may designate one **primary** Tool: the slot that
sits next to Chat and changes with the active Goal's pack (Finance →
Budget, a future Fitness pack → a workout Tool).

Packs contribute Tools by self-registering into the core `ToolRegistry`
from their ServiceProvider alongside their versioned pack JSON API
(`/api/v1/packs/<pack>/*`) — the same self-registration pattern as Tips
and commands (see [ADR 0006](docs/adr/0006-packs-self-register-into-core-catalogs.md)
and [ADR 0013](docs/adr/0013-headless-multi-surface-coach-brain.md)).
First-party Core and Finance Tools render with native views in Visual
Surfaces, while community/marketplace Packs may ship an optional
declarative UI schema so Visual Surfaces render them without an app
binary update. (Legacy Livewire component metadata stays on the
descriptor while the frozen Filament Workspace remains.)

**Tool ≠ Agent Tool.** A Pack often ships both for the same area:
Finance contributes a *Budget* **Tool** (the visible deterministic
planner) and a *ReadBudget* **Agent Tool** (the invisible LLM function).
They are different artifacts that may share a topic.

"Tool Box" is **retired terminology** — it named the old standalone
Filament pages (Plan/Goals/Contacts) that the Workspace replaces.

## Agent Tool

An **LLM-callable function** the Agent invokes mid-conversation —
`ReadBudget`, `CreateAction`, `ShareViaEmail`. Invisible to the user;
the user sees only its effect. Registered in the Agent layer
(`CoachAgent`), distinct from the user-facing **Tool**.

An Agent Tool with external side effects or irreversible state changes
may require **Human-in-the-Loop Approval** before executing — pausing
the turn until the user explicitly approves, edits, or denies it in the
Workspace (see [ADR 0010](docs/adr/0010-human-in-the-loop-tool-approvals.md)).

## Skill

An **on-demand coaching playbook** the Agent loads mid-conversation via
`LoadSkill` only when a task matches its description — for example,
Finance's budget-reading and invoice-analysis rules, or an onboarding
guide.

Skills keep the baseline system prompt small by moving situational
procedures out of every turn. Like Tools and Agent Tools, Domain Packs
self-register their Skills into the Agent's `SkillRegistry` from their
ServiceProvider (see [ADR 0009](docs/adr/0009-progressive-disclosure-agent-skills.md)).

*(Not to be confused with developer/coding-agent skills in `.agents/skills/`,
which guide engineering tools working on this repository rather than the
Coach product agent.)*

## Provider Profile

A user's (or instance's) **BYOK LLM configuration**: an encrypted API
key / endpoint for a supported provider (Gemini, Anthropic, OpenAI,
OpenRouter, Ollama, OpenAI-compatible), model choices for Coach's
abstract slots (`interactive` and `background`), and a failover priority
order.

Coach never hardcodes a single LLM vendor; the Agent resolves providers
at runtime per user, falling back to instance `.env` defaults when a
user has not configured BYOK keys (see
[ADR 0008](docs/adr/0008-abstract-model-providers-byok-and-failover.md)).

## Computer

An **isolated, per-user execution environment** (shell, persistent
workspace filesystem, and Linux browser) that the Agent can operate on
the user's behalf through Computer Agent Tools. A Computer **never**
executes on the Coach application server and is **never** shared across
users.

A user either connects their own VPS (a hardened Docker container
accessed over SSH with a per-user keypair) or uses a managed Coach Cloud
sandbox running the same Linux container image — both hidden behind one
`ComputerDriver` contract and gated by the Workspace's approval and
interactive browser-handoff flow (see
[ADR 0011](docs/adr/0011-agent-computer-isolated-execution-runtime.md)).

## Workspace

The **per-Goal screen** rendered by a **Trusted Visual Surface**: the
chat plus that Goal's deterministic **Tools**, driven by the Coach
Brain API. The user reaches a Workspace by selecting a Goal from the
Goals start screen. On mobile the Workspace fills the screen and a
bottom tab bar swaps between Chat and the Goal's Tools; on desktop it's
master–detail (Goals rail, chat, and Tool rail). The frozen legacy
Filament/Livewire Workspace remains intact until the Next.js Web Surface
reaches parity.

## Secure Card

A **write-only, encrypted credential card** rendered by a **Trusted
Visual Surface** whenever a user saves a secret in Coach — BYOK LLM API
keys, VPS SSH keys, service tokens, or domain-scoped site logins.
Appears both in Settings and inline inside Workspace chat when the Agent
emits a structured `RequestSecureCard` event.

Plaintext secrets submitted through a Secure Card are encrypted at rest
by the Coach Brain and never returned in API responses; the card
collapses to a sealed summary (opaque `sec_...` handle, label, scope,
masked suffix, Rotate/Revoke). **The Agent never sees plaintext secret
values**, non-visual Surfaces can never create or read Secure Cards, and
tool/Computer outputs are scrubbed before returning to the LLM (see
[ADR 0012](docs/adr/0012-secure-credential-cards-and-secret-vault.md)
and [ADR 0013](docs/adr/0013-headless-multi-surface-coach-brain.md)).

## Core

The universal, non-pluggable foundation. Owns the concepts every
Coach fork needs regardless of which Domain Packs are enabled or
whether the Agent is present:

- The User (identity, locale, multi-tenant scoping)
- The Goal (the focus area; pack identity via `Goal.label`)
- The Action (commitments toward a Goal)
- The Contact (people involved in the user's life)
- The Surface registry and 1-time pairing (`UserSurface`)
- The Secure Card secret vault (`SecureCredential`)
- The Tool Manifest registry (`ToolRegistry`)
- Locale infrastructure and the shared lang loader
- Authentication, invitations, the global owner-scope pattern

Core is **not** optional. A Coach fork without Core is not a Coach.
By contrast, Domain Packs and the Agent are both removable; the Core
is what's left when you remove them.

Core stays in idiomatic Laravel paths (`app/Models`, `app/Services`,
`app/Http`, `app/Providers`) — it's not in an `app/Core/` folder.
The path-as-layer convention only applies to extracted layers
(packs, agent); core inherits Laravel's defaults.
