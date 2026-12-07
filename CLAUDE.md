# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Overview

Laravel 13 / PHP 8.4+ integration and reference application for two
first-party Composer packages (`tsitsishvili/documentator` and
`tsitsishvili/elastic-audit`). The application exercises Sanctum
authentication, product APIs in two versions, order workflows, an HTTP
`QUERY` operation, upload and webhook fixtures, queued audit capture, and a
scheduled product-statistics aggregation pipeline. It is a package test bed,
not a production-ready application template.

Start with `README.md`, `docs/SETUP.md`, `docs/DOCUMENTATOR.md`, and
`docs/ELASTIC_AUDIT.md` for the maintained repository documentation.

## Commands

```bash
composer run dev      # run server + queue worker + log tailer (pail) + vite concurrently
composer test         # clears config, then runs the full test suite
composer run setup    # first-time bootstrap: install, .env, key, migrate, npm build

php artisan test --filter test_it_aggregates_add_to_cart_statistics   # single test
php artisan test tests/Feature/StatisticsAggregationTest.php          # single file

php artisan migrate
php artisan product:aggregate-statistics      # the core aggregation command (also scheduled)
php artisan schedule:work                     # run the local scheduler

./vendor/bin/pint     # format / lint (Laravel preset, no custom config)

npm run dev           # vite dev server only
npm run build
```

Package-provided Artisan commands worth knowing:
`documentator:generate`, `documentator:export`, `documentator:postman`,
`documentator:typescript`, `documentator:explain`, and
`documentator:check`; plus `elastic-audit:lifecycle-policy`,
`elastic-audit:health`, `http-logs:create-index`,
`activity-logs:create-index`, and each subsystem's rollover/prune commands.

## Database

- **Dev/prod run on MySQL** (`.env` default). **Tests run on in-memory SQLite** (`phpunit.xml`).
- This split matters: `ProductStatisticsRepository::upsert()` uses MySQL-specific `column + VALUES(column)` raw SQL for incremental counts, and `product_statistics` uses `ON UPDATE CURRENT_TIMESTAMP`. The test suite does **not** exercise the repository (tests call the service directly), so this MySQL-only code is unverified by CI — be careful changing it.
- Queue and cache both use the `database` driver in dev; tests force `sync` queue and `array` cache.

## Architecture: statistics pipeline

The flow is event-collection → periodic aggregation → incremental upsert.

1. **Raw events** land in three append-only temp tables: `temp_product_view_events`, `temp_product_appearance_events`, `temp_product_add_to_cart_events` (models `App\Models\TempProduct*Events`, `$timestamps = false`). Each row is `(product_id, user_id?)`.

2. **`product:aggregate-statistics`** (`app/Console/Commands/AggregateProductStatistics.php`) is scheduled `everyMinute()->withoutOverlapping()` in `routes/console.php`. It calls `StatisticAggregationService`, stamps each row with today's `event_date`, and hands off to `ProductStatisticsRepository::upsert()`.

3. **`StatisticAggregationService`** (`app/Services/Statistics/`) fans out over a list of **`MetricAggregator`** implementations and merges their output into one row per `product_id`, defaulting any metric a product lacks to `0`. The aggregator list is **injected**, not auto-discovered.

4. **Counters** (`app/Services/Statistics/Counters/*`) are the `MetricAggregator` implementations — one per metric group (`ViewsCounter`, `AppearanceCounter`, `AddToCartCounter`). Each runs a `GROUP BY product_id` query over its temp table and declares its output column names via `metrics()`.

5. **`ProductStatisticsRepository::upsert()`** chunks (1000 rows) and incrementally adds counts onto the existing `(product_id, event_date)` row.

### Adding a new metric

This is the most common change. To add one:
1. Create a `Counter` in `app/Services/Statistics/Counters/` implementing `MetricAggregator` (`calculate()` returns a Collection keyed by `product_id`; `metrics()` lists the column names).
2. Register it in the `StatisticAggregationService` binding in **`app/Providers/AppServiceProvider::register()`** — the list there is the single source of truth for which aggregators run.
3. Add matching columns to `product_statistics` (migration) and `ProductStatistic::$fillable`.

> Note: `App\Jobs\TrackProductEvent` and `Product::events()` reference an `App\Models\ProductEvent` / `product_events` table that **does not exist** (no model, no migration). This is dead/legacy code — events are actually written straight to the temp tables. Don't rely on it.

## First-party packages

Both packages have local checkouts under `../../packages/<name>` (sibling `Desktop/packages/` dir). To develop against a checkout instead of the published release, add a Composer `path` repository (`symlink: true`) for it and require the branch's dev version, then `composer update <pkg>`. Gotcha: git branch `v1.x` normalizes to Composer version **`1.x-dev`** (not `dev-v1.x`), and you must require that exact dev version — a stable constraint like `^1.6` re-selects the published release from git/Packagist over the symlinked path. Verify with `ls -la vendor/tsitsishvili/<name>` (should be a symlink).

- **`tsitsishvili/documentator`** — generates interactive OpenAPI docs from routes/FormRequests/Resources for `api/*` routes (config: `config/documentator.php`). The `/docs` surface is disabled by default; when `DOCUMENTATOR_ENABLED=true`, access is gated by `Documentator::auth()`, currently wired open (`fn () => true`) in `AppServiceProvider::boot()` — tighten before enabling it outside local development.
- **`tsitsishvili/elastic-audit`** — logs outgoing/incoming HTTP traffic and actor/model activity to a separate Elasticsearch cluster, with redaction, sampling, and dashboards at `/logger/*` (configs: `config/http_logs.php`, `config/activity_logs.php`, `config/log_elasticsearch.php`). The app must supply backed enums in `app/Enums/ElasticAudit/` implementing the package's `Provider`/`EventType`/`EntityType` contracts; these are referenced from `config/http_logs.php` under `enums`. Adding a `Provider` case requires bumping `HttpLogData::SCHEMA_VERSION` (noted in that enum).

### elastic-audit wiring in this app

- Every audit document carries a **source**: `service.{name,environment}` (straight from `app.name` / `app.env` — `elastic-audit:health` flags an unchanged `Laravel` default) and `execution.{type,name,action}`, resolved automatically as `http` / `queue` / `console`, or pinned explicitly with `ExecutionOrigin::manual()` on the log context.
- After any package upgrade that bumps `HttpLogData`/`ActivityLogData::SCHEMA_VERSION`, re-run `http-logs:create-index` + `activity-logs:create-index` (rolls the write alias onto the new strict mapping) and confirm with `elastic-audit:health --all`. Health reports stale mappings field by field.
- **Retention is permanent for both subsystems**: `HTTP_LOGS_RETAIN_FOREVER=true`, `ACTIVITY_LOGS_RETAIN_FOREVER=true`, and `LOG_ELASTICSEARCH_LIFECYCLE_DELETE_ENABLED=false` (the third is required by the first two — ILM deletes whole indexes on its own schedule and would take permanent documents with them). New documents index with `retention_days: null`, so `http-logs:prune` / `activity-logs:prune` skip them; the ILM policy keeps only its hot/rollover phase. Storage grows without bound by design. Run `elastic-audit:lifecycle-policy` after changing any lifecycle env var — the policy in the cluster is not re-derived on its own.
- Health validates lifecycle *config*, not that the ILM policy exists in the cluster. Install the policy **before** `create-index`, or the indexes reference a missing policy and sit in ILM `step: ERROR` while health still reads green (`GET _ilm/explain` is the check).
- Automatic model activity comes from `ActivityLoggable` on `Product`/`Order`. Explicit `ActivityLog::record()` calls live in `AggregateProductStatistics` (query-builder write — no Eloquent event fires — pinned to the manual origin `product.statistics_aggregation`) and `OrderService::cancel()` (domain event alongside the raw `order.updated` diff).
- `App\Listeners\ReportAuditOperationFailure` mirrors the package's `AuditOperationFailed` event onto the dedicated `audit` log channel (`config/logging.php`). It is registered by **listener auto-discovery** — do not also register it in `AppServiceProvider`, or it fires twice.
- Testing gotchas: Laravel suppresses `CommandStarting`/`CommandFinished` under tests, so a test that needs the `console` origin must call `$this->app->make(Kernel::class)->rerouteSymfonyCommandEvents()` first; and under the `sync` queue an indexing failure is reported twice (indexing stage, then the logger's capture guard).

### Application performance monitoring (v5)

- A third subsystem alongside the two loggers: transactions/spans in `app_metrics`, sampled PHP call stacks in `app_profiles`, dashboard at `/logger/metrics`. Config is `config/elastic_audit_metrics.php`; both index families use the same cluster as the loggers.
- **Profiles need `ext-excimer`** (installed here via `pecl install excimer`). With `profiles.enabled=true` and no profiler extension, `elastic-audit:health` *fails* — and this app schedules health hourly.
- Unlike HTTP/activity logs, metrics and profiles have **no retain-forever mode**. `LOG_ELASTICSEARCH_LIFECYCLE_DELETE_ENABLED=false` means ILM never deletes, so `elastic-audit:metrics:prune` / `:profiles:prune` (scheduled daily in `routes/console.php`) are the only thing reclaiming APM storage.
- `ELASTIC_AUDIT_*_SAMPLE_RATE=1.0` here is a test-bed choice so every span type is reproducible; production wants the package defaults (profiles especially, at `0.01`).
- Metrics are **disabled in `phpunit.xml`**. Under the `sync` queue their indexing runs inline through `Tests\Fixtures\RecordingElasticsearchClient`, so `lastIndexedDocument()` returns a metric document instead of the one under test. An app-level metrics test needs that fixture to filter by write alias first.
- Function timing is **automatic** (`ELASTIC_AUDIT_METRICS_FUNCTIONS_AUTOMATIC=true`): this app's own frames are read out of each captured profile as `app.function.profiled` spans with real `Class::method` names. Coverage equals `ELASTIC_AUDIT_PROFILES_SAMPLE_RATE`, and Excimer durations are sampling estimates — the dashboard marks them `est` and ranks them instead of placing them on the trace timeline. `Performance::measure()` remains for exact per-call numbers; nothing in this app uses it.
- **The vendor package is a hand-made symlink** (`vendor/tsitsishvili/elastic-audit` → `../../../../packages/elastic-audit`). `composer.lock` resolves `5.x-dev` from Packagist git, not the path repository, so any `composer install`/`update` replaces the symlink with a git clone and silently pins the app to the last *commit* — uncommitted package work then appears to have no effect. Re-create the symlink after any Composer run and verify with `ls -la vendor/tsitsishvili/`.
- What is *not* measured: the package excludes its own delivery jobs, dashboards, and asset route automatically. `capture.commands.exclude` here additionally drops `elastic-audit:*` / `http-logs:*` / `activity-logs:*`. Add app noise via `capture.http.exclude_paths` and `capture.jobs.exclude` (`fnmatch` + `FNM_NOESCAPE`; paths carry no leading slash).

===

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.4. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain — don't wait until you're stuck.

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

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Follow existing application Enum naming conventions.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.
- Activate the `deploying-to-cloud` skill whenever deploying to Laravel Cloud, configuring Cloud environments or resources, using the Cloud CLI, or troubleshooting Cloud deployments.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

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

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This project uses PHPUnit. Create tests with `php artisan make:test --phpunit {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/phpunit` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

=== tsitsishvili/documentator/core rules ===

## Documentator

This application uses `tsitsishvili/documentator` to infer **OpenAPI 3.2** from
Laravel code. Keep documentation code-first: prefer typed routes, FormRequests,
validation, Resources/Data objects, and return types; use attributes only for
facts inference cannot see.

When changing an API endpoint:

- Inspect `config/documentator.php`, the route/middleware, action, request type,
  response type/expression, and tests.
- Put the first summary paragraph and following description in the method docblock.
- On `GET`/`HEAD`, validation becomes URI query parameters, not a request body.
- For HTTP `QUERY`, use `Route::match(['QUERY'], ...)`; validation remains request
  content and becomes the OpenAPI 3.2 `query.requestBody`.
- Do not confuse HTTP `QUERY` request content with URI query parameters.
- Add `Tsitsishvili\Documentator\Attributes` only for gaps or intentional overrides.
- Use explicit `Callback` / `Webhook` attributes and `Response(stream: true)`
  for out-of-band or sequential contracts; do not infer those semantics.
- Verify with `php artisan documentator:explain METHOD /uri` and
  `php artisan documentator:check`.
- In feature tests, use `->assertMatchesDocumentation()` on changed endpoint
  responses, and `->recordAsDocumentationExample()` only when a real,
  contract-validated example should be published.

Use the **`documentator-api-docs`** skill for the full workflow, inference map,
attribute guidance, troubleshooting, contract checks, and examples.

=== tsitsishvili/elastic-audit/core rules ===

## Elastic Audit

Elastic Audit records third-party HTTP traffic and actor/model activity in a dedicated Elasticsearch cluster. HTTP
logs and activity logs are independent subsystems with separate configuration, queues, indexes, and dashboards.

- Set the package up with `php artisan elastic-audit:install` (`--all` or feature flags such as `--http`, with
  `--no-interaction`).
- Inspect `config/app.php`, `config/http_logs.php`, `config/activity_logs.php`, `config/elastic_audit_metrics.php`, and
  `config/log_elasticsearch.php` before changing an integration. Never edit the package files under `vendor/`.
- Use `HttpLog::make(...)` instead of Laravel's `Http` facade when an outgoing provider request must be audited. It
  returns an `Illuminate\Http\Client\PendingRequest`, so fluent setup and single-request verbs remain available. Do not
  use Laravel `pool()` / `batch()` for audited calls because they create separate requests without this middleware.
- Pass existing backed enum cases implementing `ProviderContract`, `EventTypeContract`, and `EntityTypeContract` to
  HTTP logging APIs. Inspect the consuming application's registered enum classes and never invent enum cases.
- For incoming callbacks, use `IncomingHttpLogMiddleware` and set `third_party_*` request attributes from trusted
  application code. Never derive provider, event, or entity types from user-controlled request input.
- Use `ActivityLog::record(...)` for explicit domain events and `ActivityLoggable` for automatic Eloquent lifecycle
  events. Activity entity and actor types are free string labels.
- Give every application writing to shared aliases a stable, unique `APP_NAME`. Indexed `service.*` and `execution.*`
  fields are snapshotted before queue dispatch.
- Raw SQL/query-builder writes bypass `ActivityLoggable`; call `ActivityLog::record(...)` explicitly with domain
  changes. Do not use `DB::listen()` as a substitute for an activity audit trail.
- Logging dispatches queued jobs. Keep the configured queue worker running and use `Bus::fake()` when asserting job
  dispatch in tests; unit tests should not require a live Elasticsearch cluster.
- Optional performance monitoring is disabled by default. When enabled it records transaction/span documents for HTTP,
  SQL, queue publish/run, commands, scheduled tasks, outbound HTTP, Redis, cache, mail, and notifications. Sampled PHP
  profiles require Excimer (recommended) or modern XHProf and use a separate profiles index. Preserve W3C HTTP/queue
  propagation and execution-local trace state; keep both queues running and tune sampling/thresholds.
- Never add SQL bindings, HTTP bodies/headers/query strings, URL credentials, audit identifiers, or errors to metrics.
  Normalize inline SQL literals and dynamic paths, and do not instrument Elastic Audit's own internals.
- Prefer automatic function timing: `capture.functions.automatic` reads the application's own frames out of each
  captured profile as `app.function.profiled` spans, so nothing is wrapped. Coverage is `profiles.sample_rate` and
  sampling drivers report estimates. Reach for `Performance::measure()` only when a specific block needs exact
  per-call numbers on every request.
- Time application code with `Performance::measure('bounded.label', fn () => ...)`. It records an `app.function` span
  in the current transaction, nests, and passes the return value and exceptions through. Names are indexed as
  `keyword`, so never build one from user input or a record id. Profiles are sampled and answer a different question.
- Elastic Audit's delivery jobs, dashboards, and asset route are excluded automatically; never re-add them. Exclude
  application noise with `capture.http.exclude_paths`, `capture.jobs.exclude`, `capture.commands.exclude`, and
  `capture.outgoing_http.exclude_hosts`. Each suppresses the whole unit of work, so an excluded request or job stops
  producing child spans too. Patterns are `fnmatch()` with `FNM_NOESCAPE`; paths carry no leading slash.
- Complete capture or terminal indexing failures emit a sanitized `AuditOperationFailed` Laravel event. It contains no
  raw exception, headers, payloads, changes, or arbitrary metadata.
- Review redaction before capturing new headers, fields, or metadata. Treat every `redaction.allow` entry as a security
  exception because allowed values are stored in clear text.
- Payment provider bodies are stored only with `HTTP_LOGS_PAYMENT_BODY_MODE=preview`. Queued jobs are encrypted, so
  dispatching processes and workers must share `APP_KEY`. `ActivityLoggable` masks `$hidden` and encrypted-cast
  attributes unless they are listed in `$activityLogOnly`.
- Undecodable bodies default to headers plus a keyed raw-body hash. `HTTP_LOGS_UNDECODABLE_BODY_MODE=preview` stores them in
  clear text and needs explicit security review. Bodies over the 1 MB default capture cap are headers-only.
- Successful incoming callbacks are queued in terminable middleware after the response is sent. Activity jobs dispatch
  after database commit, so rolled-back changes intentionally produce no activity document.
- After infrastructure or configuration changes, run `php artisan elastic-audit:health`; add `--json` for deployment
  automation. Use `--all` only when aliases for disabled subsystems have also been provisioned and should be checked.
  Install the lifecycle policy before creating HTTP, activity, or enabled metrics indexes on a fresh environment.
- The optional MCP server (`laravel/mcp`, `ELASTIC_AUDIT_MCP_ENABLED`) is read-only and gated by
  `ElasticAuditMcp::auth(fn (Request $request, string $source): bool)`, which is separate from `Dashboard::auth`. Without
  a callback only the `local` environment is allowed. Never reuse dashboard access for it, never add write tools, and
  never enable `include_http_bodies` without being asked. See `MCP.md`.
- Finite `retentionDays` values must be `1`–`32767`; use `retainForever: true` for a permanent event and never pass both.
  Permanent documents are ignored by prune commands, but permanent storage also requires
  `log_elasticsearch.lifecycle.delete_enabled=false` because ILM deletes whole indexes independently.

<!-- Outgoing audited request -->
```php
$response = HttpLog::make(
    provider: Provider::Delivery,
    eventType: EventType::DeliveryOrderCreate,
    context: HttpLogContext::forEntity(
        entityType: EntityType::Order,
        entityId: (string) $order->getKey(),
    ),
)->post($url, $payload);
```

</laravel-boost-guidelines>
