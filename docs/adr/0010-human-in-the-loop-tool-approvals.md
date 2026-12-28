# ADR 0010 — Human-in-the-Loop Tool Approvals via `Approvable`

- **Status:** Proposed (UI delivery refined by [ADR 0013](./0013-headless-multi-surface-coach-brain.md))
- **Date:** 2026-12-23

> **Note (2026-12-24, ADR 0013):** Approval Cards and pause/resume
> workflows ship via the Coach Brain HTTP/SSE API (`/api/v1/*`) and
> cross-Surface escalation for Trusted Visual Surfaces rather than new
> Livewire/Filament components.

## Context

Some Coach Agent Tools trigger external side effects or high-impact
state changes:

- `ShareViaEmail` sends real emails to third parties (accountant,
  partner, lawyer) via Resend.
- `SwitchToGoal` relocates an entire conversation thread to another
  Goal workspace.
- Upcoming **Computer** tools ([ADR 0011](./0011-agent-computer-isolated-execution-runtime.md))
  will execute shell commands and write files on the user's isolated
  container/VPS.

Today, Coach relies purely on **prompt prose** to prevent unconfirmed
execution (`CONFIRM RECIPIENT AND SUBJECT WITH THE USER BEFORE CALLING`
in `ShareViaEmail::description()`, `Use ONLY after asking the user if
they want to switch` in `SwitchToGoal::description()`). Prompt prose is
advisory — any model (especially across diverse BYOK providers from
[ADR 0008](./0008-abstract-model-providers-byok-and-failover.md)) can
skip confirmation and fire the tool immediately.

`laravel/ai` v1.7 provides deterministic, SDK-enforced pause/resume tool
approvals:

- Tools implement `Laravel\Ai\Contracts\Approvable` (or use the SDK's
  approval concern) and return an `Approval` from
  `shouldRequestApproval(Request $request)`.
- When triggered, the SDK halts execution **before** `handle()` runs,
  persists the assistant message in `agent_conversation_messages` with
  `status = 'paused'` and `replay_blocks` intact, and emits a
  `Laravel\Ai\Streaming\Events\ToolApprovalRequest` stream event.
- `DatabaseConversationStore::pendingApprovalsFor(string $conversationId)`
  returns all `PendingApproval` objects still awaiting a decision.
- Passing `Laravel\Ai\Approvals\Decisions` back to `stream()`/`prompt()`
  executes approved calls (with optional user-edited arguments), returns
  denial reasons for denied calls, and seamlessly resumes the model's
  reasoning turn on the same persisted assistant row.

## Decision

### 1. Deterministic `Approvable` Contract for High-Impact Agent Tools

Agent Tools that send external communications, relocate conversations,
or execute mutations on a user's Computer MUST implement
`Laravel\Ai\Contracts\Approvable`.

Initial rollout:

- `ShareViaEmail`: always requires approval (`Approval::required(...)`)
  displaying resolved recipient(s), subject, and body preview before
  sending.
- `SwitchToGoal`: requires approval displaying current Goal → target
  Goal before moving the thread.
- Future Computer tools (`ComputerRunCommand`, `ComputerWriteFile`):
  evaluated dynamically in `shouldRequestApproval()` according to the
  user's Computer autonomy policy (ADR 0011).

Low-impact, reversible internal tools (`ListActions`, `ReadBudget`,
`RecallFacts`, `RememberFact`, `CreateAction`, `UpdateAction`) remain
un-gated so everyday coaching stays fluid.

### 2. Interactive Workspace Pause & Resume Flow (`Coach` Livewire Page)

1. **Streaming pause**:
   - `CoachInteraction::streamOnePass()` captures `ToolApprovalRequest`
     events alongside `TextDelta`, `ToolCall`, and `ToolResult`.
   - `InteractionResult` gains `pendingApprovals: list<PendingApproval>`.
   - When `pendingApprovals` is non-empty, `CoachInteraction` skips its
     broken-response auto-retry (a paused turn is intentional, not
     truncated!) and returns control to the Workspace UI.
2. **Approval Card UI**:
   - The Workspace renders an inline, localized **Approval Card**
     attached to the paused turn with:
     - Human-readable tool title and summary of arguments (e.g., for
       `ShareViaEmail`: To, CC, Subject, rendered Markdown body preview;
       for `SwitchToGoal`: destination Goal name).
     - Actions: **Approve**, **Deny** (with optional note explaining why
       so the model can adjust), and optional **Edit arguments** where
       appropriate (e.g., tweaking email subject/recipient before
       approving via `Decision::approve($id, $editedArguments)`).
   - While approvals are pending on the active conversation, the chat
     composer prompts the user to resolve them first (preventing
     orphaned paused rows).
3. **Reload / multi-tab durability**:
   - `Coach::loadConversation()` queries
     `resolve(ConversationStore::class)->pendingApprovalsFor($id)` and
     rehydrates pending approval cards automatically. Refreshing the
     page or reopening the PWA never loses a pending confirmation.
4. **Authorized resume**:
   - Submitting a decision calls `Coach::resolveToolApproval(...)`,
     which verifies ownership via
     `ConversationStore::conversationBelongsTo($conversationId, $user->getMorphClass(), $user->getKey())`
     before invoking `CoachInteraction::resume($user, $conversationId, $decisions, ...)`!
   - Resumed text streams live into the same chat bubble and updates
     `content_html` on completion.

### 3. Non-Interactive Context Policy (Email Webhook & Scheduled Commands)

Scheduled pings (`CoachMorningPing`, `CoachWeeklyBriefing`,
`CoachStuckCheck`, `CoachMonthlyBudgetReminder`) and inbound email
replies (`CoachReplyProcessor`) run outside a live browser session:

- **Scheduled commands** MUST NOT hold an open paused approval: if an
  `Approvable` tool is invoked during a cron run, `CoachInteraction`
  automatically submits `Decision::deny($id, 'Requires interactive approval in the Coach web app.')` so the turn finishes cleanly without
  leaving stuck `paused` rows.
- **Inbound email replies (`CoachReplyProcessor`)**: when an `Approvable`
  tool pauses during an email reply, Coach keeps the turn in `paused`
  state and appends a localized notice + direct Workspace link to the
  email reply (*"Before I send this email / make this change, confirm it
  here: <workspace URL>"*). Opening the link in the Workspace shows the
  exact pending Approval Card ready to approve in one tap.

### 4. Security & Multi-Tenant Invariants

- Resuming an approval MUST authorize ownership with
  `conversationBelongsTo()` — `laravel/ai` explicitly documents that
  `continue()` and approval resumes do **not** check ownership on their
  own.
- Resuming MUST re-verify that the submitted `callId` exists in
  `pendingApprovalsFor($conversationId)` (rejecting forged call IDs).
- Tool `handle()` STILL re-runs all authorization/tenant checks (e.g.,
  `Goal::find()` with `owner` global scope) after approval — approval
  is an additional user gate, never a bypass of server-side authorization.

## Consequences

- High-impact actions move from "hope the LLM remembered the prompt
  instruction" to **deterministic, SDK-enforced user consent**.
- Works identically across every BYOK model (Gemini, Anthropic, OpenAI,
  OpenRouter, Ollama) because approval gating happens in PHP inside
  `laravel/ai`'s `TextGenerationLoop`, not inside model prompts.
- Lays the exact UX and authorization infrastructure needed for the
  Agent Computer's shell/file execution tools (ADR 0011).
- Tradeoff: adds a small amount of Livewire state (`pendingApprovals`)
  and one new `resume()` method on `CoachInteraction`.

## Alternatives considered

- **Keep prompt-only confirmation.** Free to maintain, but unreliable
  across models and unacceptable once the Agent gains shell/file access
  on a user's Computer.
- **Build a custom confirmation table + custom tool-wrapper state
  machine.** Duplicates what `laravel/ai` v1 already implemented cleanly
  in `DatabaseConversationStore` (including `replay_blocks` persistence
  for reasoning models like Claude/Mistral/OpenRouter).
- **Auto-deny approvals in email replies too.** Simpler, but turning an
  email reply like "send my budget to my accountant" into a 1-tap
  Workspace confirmation link is a much better UX while remaining 100%
  safe.

## Implementation slices

- **Slice 4a (PR 1)**: Add `pendingApprovals` capture + `resume()` to
  `CoachInteraction`, implement `Approvable` on `ShareViaEmail` and
  `SwitchToGoal`, enforce background/cron auto-deny vs. email-hold
  policy, and add comprehensive Pest tests (including cross-tenant
  resume rejection).
- **Slice 4b (PR 2)**: Build the localized Approval Card UI in the
  Workspace (`Coach` Livewire page + Blade partial + reload rehydration
  via `pendingApprovalsFor()`), with Livewire tests in both `pt_BR` and
  `en`.
