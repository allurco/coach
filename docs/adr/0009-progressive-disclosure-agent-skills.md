# ADR 0009 — Progressive-Disclosure Agent Skills via `SkillRegistry`

- **Status:** Proposed
- **Date:** 2026-12-23

## Context

`app/Agent/Services/CoachPromptBuilder.php` has grown to ~884 lines
(~41 KB). On every single chat turn — even a 1-line check-in like
"already paid it, mark done" — Coach injects the entire prompt:

- Core persona, today, locale knowledge, Signals, Goal focus, and memory
- 113 lines of detailed per-tool usage rules (`## Your tools`)
- Situational playbooks (`## TINY STEP`, `## MEMORY ARCHITECTURE`,
  onboarding examples)
- **A Finance-specific section hardcoded inside `app/Agent/`**:
  `## HARD RULE — monetary numbers ALWAYS come from ReadBudget` (plus
  credit-card/bank-statement analysis checklists in `Coach.php::runAi`)

This causes three concrete problems:

1. **Token cost & latency**: every turn pays for instructions that are
   only relevant in specific situations (uploading an invoice, reviewing
   a budget, being stuck, onboarding).
2. **Instruction dilution**: long monolithic system prompts weaken
   adherence to the rules that actually matter on the current turn
   (especially across different BYOK models from ADR 0008).
3. **Conceptual layer leak**: although PR #81 closed the last PHP class
   import from `app/Agent/` to `app/Domains/Finance/`, Finance's prompt
   rules still live verbatim inside `CoachPromptBuilder` and `Coach.php`.
   Adding Health, Career, or Study packs would either bloat
   `CoachPromptBuilder` further or force every pack's instructions into
   every turn.

`laravel/ai` v1.7 ships native progressive-disclosure skills via
`Laravel\Ai\Contracts\HasSkills`, `Laravel\Ai\Skills\Skill`, and the
built-in `Laravel\Ai\Tools\LoadSkill` tool. When an agent implements
`HasSkills`, the SDK injects only each skill's **name + one-line
description** into the `LoadSkill` tool schema; the model loads the full
playbook on demand only when the user's request matches.

## Decision

### 1. `CoachAgent` implements `Laravel\Ai\Contracts\HasSkills`

`CoachAgent::skills(): iterable` returns the active set of
`Laravel\Ai\Skills\Skill` instances assembled from:

1. **Core Agent skills** registered by `AgentServiceProvider`.
2. **Pack-contributed skills** self-registered into `SkillRegistry` from
   each enabled Domain Pack's `ServiceProvider` — following the exact
   self-registration pattern established in
   [ADR 0006](./0006-packs-self-register-into-core-catalogs.md) (sibling
   to `AgentToolRegistry`, `ToolRegistry`, `PlaceholderRegistry`, and
   `TipResolver`).

### 2. `App\Agent\Skills\SkillRegistry`

```php
final class SkillRegistry
{
    /** @var list<Closure(CoachAgent): Skill|string|null> */
    protected array $factories = [];

    public function register(Closure $factory): self;

    /** @return list<Skill|string> */
    public function build(CoachAgent $agent): array;
}
```

- Factories receive `CoachAgent` so a pack can scope a skill to the
  active Goal's pack or user locale if desired (returning `null` to omit
  a skill on irrelevant goals, or returning a `Skill` / directory path
  to expose it holistically across all goals).
- Disabling a Domain Pack removes its Skills automatically without
  touching `app/Agent/`.

### 3. What stays in the always-on system prompt vs. what moves to Skills

**Always-on kernel (stays in `CoachPromptBuilder`, kept compact):**

- Identity / persona & tone (locale-aware)
- Today's date & day-of-week awareness
- Holistic cross-goal **Signals** (from `PackRegistry`, per ADR 0002)
- Active Goal focus + user's latest "why" + active `CoachMemory` summary
- Plan stats summary & inviolable behavioral rules (real action vs.
  narration, no inventing numbers, confirmation posture)

**Moved into on-demand Skills (`LoadSkill`):**

| Skill name | Owner | Replaces |
| --- | --- | --- |
| `finance-budget` | `App\Domains\Finance` | `## HARD RULE — monetary numbers ALWAYS come from ReadBudget` in `CoachPromptBuilder` + budget snapshot & invoice/statement PJ-leak analysis rules |
| `document-analysis` | `App\Agent` | Inline 4-step attachment prompt prefix in `Coach.php::runAi` + locale attachment template lookup |
| `plan-and-actions` | `App\Agent` | Verbose `CreateAction` / `UpdateAction` / `MoveAction` / deadline-semantics examples in `CoachPromptBuilder` |
| `stuck-unblocking` | `App\Agent` | `## TINY STEP — when the user is stuck` playbook |
| `onboarding-guide` | `App\Agent` | Onboarding examples and phased interview rules (registered only while user is in onboarding state) |
| `computer-operator` | `App\Agent` (ADR 0011) | Safe shell/workspace conventions (registered only when the user has an enabled `UserComputer`) |

*(Skill files live under `app/Agent/resources/skills/<name>/SKILL.md`
for Agent-owned skills and `app/Domains/<Pack>/resources/skills/<name>/SKILL.md`
for Pack-owned skills, loaded via `Skill::fromDirectory(...)` or dynamic
`new Skill(...)` when locale templates need interpolation.)*

### 4. Guardrails on Skill Loading

- **One-line descriptions are the routing contract**: each skill's
  `description` MUST explicitly state *when* the agent must call
  `LoadSkill` (e.g., *"REQUIRED before quoting any monetary amount,
  reading or updating a budget, or analyzing a credit-card invoice or
  bank statement."*).
- **UI streaming UX**: `CoachInteraction` maps `LoadSkill` in
  `lang/{pt_BR,en}/coach.php` (`tool_labels.LoadSkill`) to a discreet,
  user-friendly status label (e.g., *"Consultando guia…"* / *"Loading
  guide…"*) so users never see raw internal tool names.
- **Prompt size regression test**: add a test asserting that the
  baseline `CoachPromptBuilder::build()` output stays below an explicit
  character ceiling (e.g., < 12 KB), preventing gradual prompt re-bloat.

## Consequences

- Baseline per-turn system prompt shrinks by ~50–65%, cutting input
  token cost and latency across all BYOK providers (ADR 0008).
- The last conceptual Finance → Agent prose leak leaves
  `CoachPromptBuilder` and moves cleanly inside `app/Domains/Finance/`.
- Future Domain Packs (Health, Career, Study) gain a clean place to ship
  rich domain coaching guidance without inflating prompts for users who
  aren't talking about that domain.
- Tradeoff: loading a skill adds one fast local tool round-trip on the
  first turn of a specialized task (cached in the conversation's `steps`
  for subsequent turns in the same thread). For the very few rules that
  must NEVER be missed even before a tool call (like "never invent
  numbers — check tools first"), keep a 2-line invariant in the always-on
  kernel and put the detailed procedure in the skill.

## Alternatives considered

- **Keep everything in `CoachPromptBuilder` and rely purely on prompt
  caching.** Caching helps Anthropic/OpenRouter, but still sends a giant
  context window that degrades tool accuracy on smaller/faster BYOK
  models and keeps Finance prose stuck inside `app/Agent/`.
- **Goal-conditional prompt sections (`if ($goal->label === 'finance')`).**
  Breaks Coach's holistic stance (ADR 0002): a user talking inside a
  Health goal who suddenly asks "can I afford a personal trainer?" still
  needs the agent to load `finance-budget` on demand.
- **Separate specialized sub-agents per pack.** Violates ADR 0003 ("The
  Agent is singular") and splits conversation memory across agents.

## Implementation slices

- **Slice 3a (PR 1)**: Introduce `SkillRegistry`, wire `HasSkills` onto
  `CoachAgent`, add localized `LoadSkill` label in `lang/{pt_BR,en}/`,
  and migrate `finance-budget` out of `CoachPromptBuilder` into
  `FinanceServiceProvider` + tests (including pack-disabled isolation).
- **Slice 3b (PR 2)**: Extract `document-analysis`, `plan-and-actions`,
  `stuck-unblocking`, and `onboarding-guide` into Agent skills and add
  the baseline prompt-size regression test.
