# ADR 0011 — Agent Computer: Isolated Per-User Execution Runtime (Coach Cloud & Own VPS)

- **Status:** Proposed (UI delivery refined by [ADR 0013](./0013-headless-multi-surface-coach-brain.md))
- **Date:** 2026-12-23

> **Note (2026-12-24, ADR 0013):** Computer setup, autonomy controls,
> audit logs, and Browser Handoff (`noVNC`) sessions ship via the Coach
> Brain HTTP/SSE API (`/api/v1/computer/*`) for Trusted Visual Surfaces
> rather than a new Filament settings page.

## Context

Coach's Agent currently operates solely through narrow, pre-built
Laravel tools (Actions, Goals, Memories, Budget, Email, WebSearch,
WebFetch). Many real personal-coaching workflows require a general
computational and browser workspace:

- Parsing messy bank CSVs, OFX files, spreadsheets, or multi-page PDFs
  with Python scripts instead of asking the LLM to do arithmetic in
  tokens
- Navigating modern JS-rendered web portals (banks, gov/tax sites,
  health portals, airlines, appointments), taking visual snapshots, and
  preparing forms — with safe user takeover for logins, 2FA, and CAPTCHAs
- Generating polished reports, spreadsheets, charts, or trackers
- Organizing persistent files, notes, or scripts across sessions
- Running user-approved automations or CLI workflows

At the same time, **never executing agent code on the Coach web server**
is a hard security boundary: Coach is multi-tenant, handles sensitive
financial/personal records, and holds database + mail + BYOK keys.

Coach also serves two audiences with the same open-source codebase:

1. **Hosted / Commercial (Coach Cloud)**: users who want a 1-click
   managed sandbox they pay for as a cloud add-on without managing
   infrastructure.
2. **Self-hosted / Privacy-first (Own VPS)**: users who want to attach
   their own isolated VPS so their files and execution never touch a
   third-party cloud sandbox.

## Decision

### 1. Concept & Ownership: One Isolated `Computer` per User

Introduce **Computer** (defined in [CONTEXT.md](../../CONTEXT.md)) as an
optional Agent capability living under `app/Agent/Computer/` (respecting
[ADR 0003](./0003-agent-is-its-own-layer.md): removing `app/Agent/`
removes the Computer layer cleanly).

- **Scope: one isolated `UserComputer` per `User`** (not per Goal).
  - Rationale: a single user's life areas overlap (e.g., exporting a
    spreadsheet from Finance and referencing it in a Career/Legal goal),
    and provisioning one container/microVM per Goal would multiply cost,
    idle overhead, and VPS setup friction.
  - Files inside the container are organized conventionally by Goal
    under `/workspace/<goal-slug>/` plus `/workspace/shared/`.
- **Strictly multi-tenant isolated**: every `UserComputer` row carries
  `user_id` with Coach's mandatory `owner` global scope. Two users NEVER
  share a container, filesystem volume, SSH keypair, or process namespace.

### 2. Pluggable `ComputerDriver` Contract

All Agent Computer tools talk exclusively to a driver contract — they
never know whether execution runs on the user's VPS or Coach Cloud:

```php
interface ComputerDriver
{
    public function exec(
        UserComputer $computer,
        string $command,
        ?string $cwd = '/workspace',
        int $timeoutSeconds = 30,
    ): ExecResult;

    public function readFile(UserComputer $computer, string $path, int $maxBytes = 65536): string;

    public function writeFile(UserComputer $computer, string $path, string $contents): void;

    /** @return list<FileEntry> */
    public function listFiles(UserComputer $computer, string $path = '/workspace'): array;

    public function openBrowserHandoff(UserComputer $computer, int $ttlSeconds = 600): HandoffSession;

    public function closeBrowserHandoff(UserComputer $computer, string $sessionId): void;

    public function healthCheck(UserComputer $computer): HealthStatus;

    public function provision(UserComputer $computer): void;

    public function destroy(UserComputer $computer): void;
}
```

### 3. Canonical Docker Image & Hybrid Linux Browser Architecture

Both `SshDockerDriver` (Own VPS) and `CloudSandboxDriver` (Coach Cloud)
run the **same canonical Linux Docker image** (`allurco/coach-computer`),
preventing behavior drift between self-hosted and cloud deployments. On
Coach Cloud, the container image runs inside a microVM isolation boundary
(e.g., Firecracker via Fly Machines / Sprites / E2B / Kata) for
hardware-level multi-tenant separation.

**Hybrid display model (headless by default + on-demand headed handoff):**

- **Normal operation — Headless Chromium via Playwright**:
  - Agent browser tasks run against headless Chromium inside the
    container (lower memory, fast startup, no always-open VNC server).
  - Persistent per-user browser profile lives at
    `/workspace/.browser-profile` so authenticated sessions survive
    container restarts without storing passwords in Coach.
- **Interactive takeover — On-demand `Xvfb` + `fluxbox` + `x11vnc` / `noVNC`**:
  - Whenever the Agent encounters a login form, 2FA prompt, CAPTCHA /
    anti-bot challenge, or payment/confirmation screen, it **never**
    asks the user to paste credentials in chat and **never** attempts to
    bypass anti-bot challenges.
  - Instead, it triggers a **Browser Handoff** (reusing ADR 0010's
    pause/resume UI): the container launches an ephemeral virtual display
    (`Xvfb` + `fluxbox` + `noVNC`) attached to the same persistent
    browser profile, exposes it only over a short-lived authenticated
    tunnel (SSH port-forward for Own-VPS; signed single-use WebSocket
    proxy for Coach Cloud), and renders the live viewport inside the
    Coach Workspace.
  - The user logs in / completes 2FA / solves the CAPTCHA directly in
    the embedded viewport, then clicks **Hand back to Coach**. Coach
    tears down `Xvfb`/`noVNC` immediately and resumes the paused turn
    against the authenticated browser profile.

**Container hardening for Chromium + shell:**

- Non-root container user (`uid 1000`)
- `--cap-drop=ALL` and `--security-opt=no-new-privileges`
- `--read-only` root filesystem with a single writable persistent volume
  at `/workspace` (including `/workspace/.browser-profile`), a
  size-capped `/tmp` tmpfs, and `--shm-size=512m` (required by Chromium
  shared memory)
- Chromium launched with `--no-sandbox` inside the already-isolated
  unprivileged container (or dedicated seccomp profile where supported),
  never granting `--privileged` or `SYS_ADMIN`
- Resource limits: `--cpus=2`, `--memory=2g`, `--pids-limit=256`
  (sized for Chromium's multi-process renderer/utility tree)
- Preinstalled toolkit: Python 3 (`pandas`, `pypdf`, `openpyxl`), Node,
  Playwright + Chromium, `Xvfb`, `fluxbox`, `x11vnc`/`noVNC`, `jq`,
  `curl`, `git`, `sqlite3` — and NEVER mounting the host Docker socket.

### 4. Data Model (`user_computers` + `computer_audit_logs`)

`App\Agent\Computer\Models\UserComputer` (with `owner` global scope):

| Column | Type | Notes |
| --- | --- | --- |
| `id` | `bigIncrements` | Primary key |
| `user_id` | `foreignId` (unique) | 1:1 owner tenant (cascade delete) |
| `driver` | `string(40)` | `ssh_docker` (Own VPS) or `cloud` (Coach Cloud) |
| `status` | `string(30)` | `pending`, `ready`, `sleeping`, `error`, `disabled` |
| `autonomy_mode` | `string(30)` | `strict` (default), `workspace_auto`, `autonomous` |
| `config` | `text` (`encrypted:array` cast) | Driver-specific settings & secrets (host, port, username, container name, Ed25519 private key, pinned SSH host fingerprint, or cloud sandbox ID) |
| `public_key` | `text` (nullable) | Ed25519 public key shown in UI for user to paste onto their VPS |
| `last_health_check_at` | `timestamp` (nullable) | Last successful probe |
| `last_error` | `text` (nullable) | Sanitized user-facing error from last check |
| `timestamps` | — | Standard timestamps |

`App\Agent\Computer\Models\ComputerAuditLog` (with `owner` global
scope): records every `exec` and `writeFile` call (`user_id`,
`conversation_id`, `tool_name`, `command_or_path`, `approval_status`,
`exit_code`, `duration_ms`, `created_at`) so the user has full
visibility into everything the Agent did on their Computer.

### 5. Driver 1 (Ships First) — `SshDockerDriver` (User's Own VPS)

Connects from Coach to the hardened `allurco/coach-computer` **Docker
container** on the user's VPS over SSH — never granting the Agent direct
access to the VPS host:

1. **Per-user Ed25519 keypair**: Coach generates a unique Ed25519
   keypair when the user initializes Own-VPS setup. The private key is
   encrypted at rest inside `config` and never displayed; the UI shows
   only the public key + an auditable setup script / `docker-compose.yml`.
2. **Hardened VPS host isolation**:
   - Dedicated unprivileged SSH user (`coach-runner`) with key-only
     authentication and an SSH `ForceCommand` wrapper that **only**
     forwards commands into the single `coach-sandbox` Docker container
     (`docker exec -i coach-sandbox ...`). Even if the container or SSH
     session is probed, the key cannot execute commands on the VPS host.
   - For on-demand browser handoff (`noVNC`), the container binds `noVNC`
     exclusively to `127.0.0.1` inside the VPS/container network (never
     exposed publicly to the internet) and Coach tunnels it ephemerally
     over the authenticated SSH connection for the duration of the
     handoff TTL.
3. **Pinned SSH host fingerprint**: on first connection (or explicitly
   entered by the user), Coach records the server's SSH host key
   fingerprint (`SHA256:...`) and verifies it on every subsequent
   connection. Connections fail closed on mismatch (never disabling
   host-key verification).
4. **Workspace path jail**: `readFile`, `writeFile`, and `listFiles`
   canonicalize paths inside the container and reject any path escaping
   `/workspace` (including symlink escapes).

### 6. Driver 2 (Commercial Tier) — `CloudSandboxDriver` (Coach Cloud)

Implements the exact same `ComputerDriver` contract against a managed
microVM / container sandbox provider (e.g., Fly Machines, Sprites, E2B,
or Daytona — vendor choice stays encapsulated inside this driver) running
the same `allurco/coach-computer` Docker image:

- Provisioned on demand when a user enables Coach Cloud Computer (gated
  by an entitlement/subscription check hook so open-source forks can
  disable or plug in their own billing).
- Auto-sleeps after inactivity and wakes transparently on the next tool
  call (`status: sleeping → ready`), preserving `/workspace` (and
  `/workspace/.browser-profile`) on a per-user persistent volume.
- On-demand `noVNC` handoff routes through a short-lived, tenant-bound
  signed WebSocket URL — never exposing an unauthenticated VNC port.
- Identical security posture: no Coach secrets inside the sandbox,
  strict resource caps, and full audit logging.

### 7. Agent Tools & Approval Integration (Builds on ADR 0010)

When a user has an enabled, healthy `UserComputer`,
`ComputerServiceProvider` (inside `app/Agent/Computer/`) registers
Computer Agent Tools via `AgentToolRegistry` plus the
`computer-operator` skill via `SkillRegistry` (ADR 0009):

**Shell & Filesystem tools:**
- `ComputerListFiles` — read-only, auto-allowed inside `/workspace`.
- `ComputerReadFile` — read-only, auto-allowed inside `/workspace`
  (capped at 64 KB per read).
- `ComputerWriteFile` — implements `Approvable` (ADR 0010).
- `ComputerRunCommand` — implements `Approvable` (ADR 0010).

**Browser tools (Playwright/Chromium inside the container):**
- `ComputerBrowserNavigate` / `ComputerBrowserSnapshot` /
  `ComputerBrowserScreenshot` — read-only page inspection (blocks
  private/metadata IPs via SSRF policy; optional per-user domain
  allowlist/denylist).
- `ComputerBrowserAct` — mutating actions (click, fill, submit, download)
  implementing `Approvable` (ADR 0010) for state-changing / form-submit
  actions.
- `ComputerBrowserRequestHandoff` — pauses the turn and opens the
  ephemeral `noVNC` viewport in the Workspace whenever login, 2FA,
  CAPTCHA, or payment confirmation is encountered.

`shouldRequestApproval()` honors the user's `autonomy_mode`:

- **`strict` (default)**: every `ComputerWriteFile`,
  `ComputerRunCommand`, and mutating `ComputerBrowserAct` pauses and
  shows the exact path/command/action in the Workspace Approval Card
  before running.
- **`workspace_auto`**: `ComputerWriteFile` inside `/workspace` and
  non-submit browser navigation/reads run automatically; shell commands
  and form submissions still require approval.
- **`autonomous` (explicit opt-in with UI warning)**: commands and
  browser actions inside the isolated container run automatically within
  hard timeout (30s) and output caps (32 KB), still requiring explicit
  handoff for logins/2FA/CAPTCHAs/payments and logged in
  `computer_audit_logs`.

In non-interactive contexts (cron/email webhook), mutating Computer
tools follow ADR 0010's safety policy (auto-denied in cron; paused with
Workspace link on email reply unless the user opted into `autonomous`).

### 8. Non-Negotiable Security Invariants

1. **Zero host execution on the Coach app server**: no `LocalDriver` may
   exist in production code (only `FakeComputerDriver` in `tests/`).
2. **Zero Coach secrets inside the Computer**: the sandbox NEVER
   receives Coach's `.env`, DB credentials, `APP_KEY`, mail keys, or the
   user's BYOK LLM keys (ADR 0008). User credentials stored for
   approved browser or CLI tasks use **Secure Cards**
   ([ADR 0012](./0012-secure-credential-cards-and-secret-vault.md)) —
   domain-pinned, injected server-side only after approval, scrubbed
   from stdout/stderr before returning to the LLM, and never persisted
   inside `/workspace` or chat history. Likewise, passwords entered
   during interactive `noVNC` handoff stay inside the isolated browser
   session and never enter chat logs, `CoachMemory`, or LLM prompts.
3. **Never expose VNC publicly**: `noVNC` binds loopback-only and is
   started only for the TTL of an active authenticated handoff session.
4. **Bounded outputs & timeouts**: `exec()` caps stdout + stderr (32 KB)
   and wall-clock runtime (30s default, 120s hard max) so neither the
   container nor the LLM context window can be DoS'd.
5. **Prompt-injection blast-radius containment**: untrusted files or web
   pages inspected inside the Computer can only affect that single
   user's isolated container — and under `strict`/`workspace_auto`, any
   follow-up command, form submit, or external email still hits a
   deterministic human Approval Card (ADR 0010).
6. **Transport safety**: SSH private keys encrypted at rest; host key
   fingerprints pinned; SSRF check blocks connecting an Own-VPS Computer
   (or navigating its browser) to Coach's own private network / cloud
   metadata IPs (`169.254.169.254`, RFC1918, loopback) unless explicitly
   allowed for local dev via `COACH_ALLOW_PRIVATE_VPS_HOSTS=true`.

## Consequences

- Coach gains a true general-purpose agentic execution environment
  without turning the Laravel web server into an RCE surface.
- Clear commercial-vs-open-source boundary: the open-source repo ships
  the `ComputerDriver` contract, `SshDockerDriver` (Own VPS), and full
  approval/audit UX; Coach Cloud plugs in `CloudSandboxDriver` cleanly
  behind the same interface.
- Because `UserComputer` is optional, users who never enable a Computer
  never see Computer tools in `CoachAgent::tools()` (zero extra token
  overhead).
- Tradeoff: `SshDockerDriver` requires either PHP's `phpseclib/phpseclib`
  (pure PHP, zero native extension hassle, clean keygen + fingerprint
  verification + SFTP) or shelling out to `ssh`. **Preference**:
  `phpseclib/phpseclib` v3 — avoids spawning local `ssh` subprocesses on
  the web server, gives typed fingerprint verification, clean timeouts,
  and works identically across Herd, Docker, and Laravel Cloud.
  (Dependency addition will be approved explicitly when starting Slice 5b.)

## Alternatives considered

- **Pure headless Linux (no `Xvfb`/`noVNC`).** Simpler image and ~500 MB
  less peak RAM, but hits a hard wall the moment a user's workflow
  touches a login screen, 2FA prompt, or CAPTCHA (common in banking,
  tax/gov, health, and travel portals) — forcing the user to either give
  up or paste secrets into chat.
- **Always-on headed Linux desktop (`Xvfb` + VNC running continuously).**
  Allows constant screen peeking and slightly fewer headless anti-bot
  signals, but burns baseline RAM/CPU even when idle and keeps an X11 +
  VNC stack running continuously when most turns don't need visual
  handoff. The hybrid model starts `Xvfb`/`noVNC` only on demand and
  stays lean otherwise.
- **Run a lightweight custom Coach runner daemon on the user's VPS over
  HTTPS.** Avoids SSH, but forces users to manage TLS certificates,
  reverse proxies, open inbound HTTPS ports, and daemon upgrades. SSH +
  Docker uses tooling every VPS already has, needs no TLS setup, and can
  be audited in ~40 lines of shell + `docker-compose.yml`. (A future
  `DaemonDriver` can still implement `ComputerDriver` without changing
  anything else.)
- **One Computer per Goal instead of per User.** Stronger intra-user
  separation, but multiplies VPS containers / cloud VM billing by every
  Goal a user creates and breaks cross-goal file workflows.
- **Execute Python/shell/browser directly on the Coach app server via
  `Process`.** Rejected unconditionally — violates multi-tenant
  isolation and turns any prompt injection into full server compromise.

## Implementation slices

- **Slice 5a (PR 1)**: `UserComputer` + `ComputerAuditLog` models &
  migrations, `ComputerDriver` contract + `FakeComputerDriver`,
  shell/file Agent Tools (`ComputerListFiles`, `ComputerReadFile`,
  `ComputerWriteFile`, `ComputerRunCommand`) with `Approvable` +
  `autonomy_mode`, `computer-operator` skill, and multi-tenant +
  approval Pest tests.
- **Slice 5b (PR 2)**: Canonical `allurco/coach-computer` Dockerfile
  (Python/Node/Playwright/Chromium + on-demand `Xvfb`/`noVNC`),
  `SshDockerDriver` (via `phpseclib`), hardened VPS setup script +
  guide, and Filament **My Computer** settings UI (Ed25519 keygen, host
  fingerprint pinning, health check, autonomy mode, audit log viewer) in
  `pt_BR` + `en`.
- **Slice 5c (PR 3)**: Browser Agent Tools (`ComputerBrowserNavigate`,
  `ComputerBrowserSnapshot`, `ComputerBrowserScreenshot`,
  `ComputerBrowserAct`, `ComputerBrowserRequestHandoff`) + embedded
  on-demand `noVNC` handoff viewport in the Workspace.
- **Slice 5d (PR 4)**: `CloudSandboxDriver` running the same Docker
  image inside a managed microVM sandbox, idle sleep/wake lifecycle, and
  entitlement hook for Coach Cloud.
