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
