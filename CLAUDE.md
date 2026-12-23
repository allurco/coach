<laravel-boost-guidelines>
=== .ai/coach rules ===

# Coach. — Project rules

These are project-specific rules that take precedence over the Laravel
Boost guidelines below. They reflect choices already made and are not
up for re-debate per task.

## Architecture & Domain Glossary

- Read `CONTEXT.md` before naming or designing features — its terms
  (`Domain Pack`, `Goal`, `Action`, `Signal`, `Agent`, `Tool` vs
  `Agent Tool`, `Workspace`, `Core`) are canonical.
- Architectural decisions live in `docs/adr/` (0001–0007). Respect layer
  boundaries: Domain Packs (`app/Domains/<Pack>/`) never import each
  other directly; Packs publish Signals and self-register Tools, Agent
  Tools, Tips, and Placeholders into Core/Agent catalogs; the Agent
  lives in `app/Agent/`; Core stays in idiomatic Laravel paths.

## Branching

- Every new feature starts from a freshly pulled `main` branch:
  `git checkout main && git pull && git checkout -b feature/<name>`.
- Never branch from another open feature branch unless the dependency
  is unavoidable and the user explicitly asks for it. If multi-branch
  dependency is the case, surface it upfront.

## TDD is mandatory for new features

- Write tests first, watch them fail, then implement until green.
- Use **Pest** (this project uses Pest 4, not raw PHPUnit).
- Cover happy path + at least one failure path + edge cases that
  matter to the feature (multi-tenant isolation, locale, time zones,
  network failures, etc.).
- Before opening a PR or pushing, run the **full** suite locally
  (`./vendor/bin/pest --compact`) and confirm green.
- Do NOT remove existing tests without explicit user approval.
- Tests must work in **both locales** (`pt_BR` and `en`). Never assert
  literal Portuguese strings — assert against `__('namespace.key')`
  or use locale-agnostic regex. CI runs with `APP_LOCALE=en`; local
  dev runs `pt_BR`. Tests that pass locally but fail in CI for this
  reason waste a deploy cycle.

## Localization

- Every user-facing string lives in `lang/{pt_BR,en}/<namespace>.php`
  and is rendered via `__()` or `trans()`. No hardcoded copy in
  Blade, Filament resources, mail templates, or the agent's
  user-visible responses.
- The agent's **system prompts** are intentionally NOT translated —
  they're instructions to the model, not output to the user. Keep
  prompt content in the agent class, but ensure user-facing strings
  the agent emits via fallback messages (e.g. "Pronto." in
  `summarizeToolActivity`) come from the lang files.
- When adding a new feature with new copy, add the keys to BOTH
  `pt_BR` and `en` files in the same commit. CI catches missing
  translations only sometimes — don't rely on that.

## Multi-tenancy

- This app is multi-tenant via row-level scoping on user-owned models
  (`Action`, `Goal`, `Contact`, `CoachMemory`, `AgentConversation`,
  `Domains\Finance\Models\Budget` — global scope `owner` filters by
  `auth()->id()`).
- Any new model that holds user-specific data MUST add the same
  global scope and `user_id` foreign key.
- Console commands and webhook controllers must call
  `auth()->login($user)` before invoking the agent so the global
  scopes activate for the right user.
- Never assume `auth()->id()` is set inside a tool — the agent runs
  in different contexts (Filament, console, webhook). Tests should
  exercise the unauthenticated path too.

## Pre-commit checklist

1. `vendor/bin/pint --dirty --format agent` — format only what changed.
2. `./vendor/bin/pest --compact` — entire suite green (and verify with
   `APP_LOCALE=en ./vendor/bin/pest --compact` when touching copy/tests).
3. If you added/changed user-facing copy: confirm both `lang/pt_BR/`
   and `lang/en/` files were updated.
4. If you added a new model with user data: confirm global scope is
   in place and isolation tests exist.

=== foundation rules ===

# Laravel Boost Guidelines

The Laravel Boost guidelines are specifically curated by Laravel maintainers for this application. These guidelines should be followed closely to ensure the best experience when building Laravel applications.

## Foundational Context

This application is a Laravel application and its main Laravel ecosystems package & versions are below. You are an expert with them all. Ensure you abide by these specific packages & versions.

- php - 8.4
- filament/filament (FILAMENT) - v5
- laravel/ai (AI) - v0
- laravel/framework (LARAVEL) - v13
- laravel/prompts (PROMPTS) - v0
- livewire/flux (FLUXUI_FREE) - v2
- livewire/livewire (LIVEWIRE) - v4
- laravel/boost (BOOST) - v2
- laravel/mcp (MCP) - v0
- laravel/pail (PAIL) - v1
- laravel/pint (PINT) - v1
- laravel/sail (SAIL) - v1
- pestphp/pest (PEST) - v4
- phpunit/phpunit (PHPUNIT) - v12
- tailwindcss (TAILWINDCSS) - v4

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If the user doesn't see a frontend change reflected in the UI, it could mean they need to run `npm run build`, `npm run dev`, or `composer run dev`. Ask them.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

## Replies

- Be concise in your explanations - focus on what's important rather than explaining obvious details.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Always use `search-docs` before making code changes. Do not skip this step. It returns version-specific docs based on installed packages automatically.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.
- To check environment variables, read the `.env` file directly.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== tests rules ===

# Test Enforcement

- Every change must be programmatically tested. Write a new test or update an existing test, then run the affected tests to make sure they pass.
- Run the minimum number of tests needed to ensure code quality and speed. Use `php artisan test --compact` with a specific filename or filter.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

## Vite Error

- If you receive an "Illuminate\Foundation\ViteException: Unable to locate file in Vite manifest" error, you can run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

=== livewire/core rules ===

# Livewire

- Livewire allow to build dynamic, reactive interfaces in PHP without writing JavaScript.
- You can use Alpine.js for client-side interactions instead of JavaScript frameworks.
- Keep state server-side so the UI reflects it. Validate and authorize in actions as you would in HTTP requests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

## Pest

- This project uses Pest for testing. Create tests: `php artisan make:test --pest {name}`.
- The `{name}` argument should not include the test suite directory. Use `php artisan make:test --pest SomeFeatureTest` instead of `php artisan make:test --pest Feature/SomeFeatureTest`.
- Run tests: `php artisan test --compact` or filter: `php artisan test --compact --filter=testName`.
- Do NOT delete tests without approval.

</laravel-boost-guidelines>
