# Laravel AI Demo Data

Generate realistic, fictitious demo records for an existing Laravel application with Google Gemini and Laravel factories.

The package inspects the application's existing Eloquent models, database schema, Laravel Factory definitions, and relationships. It builds a static PHP AST graph, collects bounded and sanitized method evidence, and asks Gemini to identify source-grounded business operations for a ready-to-review profile. Ordinary model and relationship metadata is discovered automatically.

> **Status:** Beta / initial development. Review the safety notes and limitations before using this package with important data.

## Getting started

The first-time guide assumes you already have a Laravel application. It does not ask you to create tutorial Models, migrations, Factories, services, or workflow classes.

### 1. Install the package

Run these commands from the Laravel application root:

~~~bash
composer config repositories.laravel-ai-demo-data vcs https://github.com/4gu14r/laravel-ai-demo-data.git
composer require --dev 4gu14r/laravel-ai-demo-data:dev-develop
~~~

### 2. Configure Gemini

~~~bash
php artisan demo-data:install
php artisan demo-data:test-connection
~~~

The installer stores your Gemini API key in the consuming application's .env file. Never commit or share it. Gemini model availability and quotas depend on Google's current project and account eligibility; free usage is not unlimited.

### 3. Apply pending migrations

~~~bash
php artisan migrate
~~~

### 4. Let Gemini configure the existing application

~~~bash
php artisan demo-data:configure
~~~

This command analyzes the existing Laravel structure and writes config/demo-data-profile.php. Gemini infers the project context, selects useful factory-backed models, recommends conservative record counts, and chooses valid relationships.

The package validates all AI recommendations against models and relationships discovered in the application. It never asks Gemini to invent PHP classes or execute generated application code.

### 5. Validate and generate

~~~bash
php artisan demo-data:validate-profile
php artisan demo-data:generate --dry-run
php artisan demo-data:generate
~~~

Review the generated profile and dry-run before persisting records.

For the complete first-use instructions, see the **[First-time setup guide](docs/first-time-domain-workflow.md)**.

## How it works

- **Laravel describes the structure.** The package discovers existing Eloquent models, database tables, safe column metadata, Factory attributes, and relationships.
- **The application analyzer maps code structure.** A PHP AST scan indexes application classes, interfaces, traits, enums, method signatures, constructor dependencies, object construction, and statically resolvable method/static calls across `app/`, `routes/`, and `bootstrap/`. The existing workflow scanner also detects registered Eloquent observers, their lifecycle methods and direct model write operations, plus aggregate child models discovered through relationships. Discovery is read-only: it does not instantiate application classes or execute application methods.
- **Gemini interprets and plans.** It receives bounded method excerpts with comments and free-form string literals removed, plus stable evidence IDs, signatures, and discovered call references. It proposes domain operations and a coherent scenario. The package rejects unsupported references and topologically orders selected operations against verified prerequisites.
- **Database, enum, and Factory rules constrain generated fields.** Finite allowed values from supported database CHECK/ENUM definitions, PHP backed-enum casts, conventional model-field enum names, and Factory `randomElement()` expressions are intersected and passed to Gemini as strict enums. Bounded string-column lengths are also supplied and enforced. Values are validated again before persistence; complex CHECK expressions are not guessed.
- **The package validates the response.** Unknown models, duplicate or missing model entries, invalid counts, unknown relationships, relationships to disabled models, invented operations, missing prerequisites, and circular operation dependencies are rejected before a profile is written. Scenario steps include method input signatures, configured relationship requirements, expected model effects, and source evidence references.
- **Gemini generates fictitious values.** For each selected model, it interprets eligible attributes from the existing Factory definition and database metadata. Conventional factory-backed aggregates can include nested child lines, related catalog references, derived subtotals, and pre-persistence quantity validation.
- **Laravel executes the real business lifecycle.** When a validated scenario has source-grounded and safety-approved operations, the package invokes the discovered application service/action methods in dependency order. Models produced by those operations are not also created directly from Factories. Independent catalog models can still use their normal Factories, and observers/events/mutators run through Laravel as usual. If an operation has unresolved calls, unsupported inputs, or external side effects, automatic execution is blocked and the explicit `DemoDataWorkflow` contract remains available.
- **Runs are tracked and reversible.** Eloquent-created rows and observer side effects are tracked. Existing rows declared as modified are snapshotted before execution (up to `DEMO_DATA_MAX_SNAPSHOT_ROWS` per model) and restored during cleanup without firing application observers a second time.

Profile analysis sends structural metadata and a bounded selection of sanitized method excerpts from the application's `app/` directory. Comments and free-form string literals are removed; only strings matching already-discovered safe enum/Factory/database allowlists are retained. The local source root is never sent. Database records, Factory sample values, `.env` contents, and excluded personal/contact fields are not sent. Source scanning and analysis do not create, update, or delete application records. The sanitizer is a defense-in-depth filter, not a guarantee that an application has no hard-coded sensitive data; review source and provider data policies before enabling analysis.

## Requirements

- PHP 8.2+
- Laravel 12 or 13
- A configured database connection
- Existing Eloquent models and working Laravel Factories for the models to generate
- A Google Gemini API key

The package is currently installed from GitHub and is not yet published on Packagist.

## Review and clean runs

List generation runs:

~~~bash
php artisan demo-data:runs
~~~

Clean one selected run:

~~~bash
php artisan demo-data:clear --run=123
~~~

Replace 123 with the run ID displayed by your own command. Cleanup removes tracked Eloquent records and pivot links, and stops when it detects external foreign-key references.

## Documentation

- [First-time setup: use your existing Laravel application](docs/first-time-domain-workflow.md)
- [Getting started](docs/getting-started.md)
- [Installation and configuration reference](docs/installation.md)
- [Gemini generation and response cache](docs/providers.md)
- [Factory-driven profiles and relationships](docs/profiles.md)
- [Run history, safety, and cleanup](docs/safety-and-cleanup.md)
- [Advanced application domain workflows](docs/domain-workflows.md)
- [Laravel database seeding integration](docs/laravel-seeding.md)
- [Release process](docs/release-process.md)

## Safety

Generation and cleanup are restricted to local and testing environments by default. Do not use this package to seed live production data. Use a disposable database for first runs and never commit API keys, .env files, real personal data, or database exports.

Gemini free-tier availability and quotas depend on Google's current account, project, region, and model eligibility. Usage is not unlimited. The package does not enable billing or silently switch to paid usage.

## Limitations

- Every enabled model needs a working Laravel Factory. Models without one are reported and excluded rather than receiving generated executable PHP.
- The AST and evidence scans are static and bounded. Dynamic dispatch, runtime-resolved calls, container bindings, event/listener registration hidden in packages, queued chains, reflection, and indirect side effects can remain unresolved. Each Gemini operation is a hypothesis tied to source evidence, not proof that all behavior has been discovered.
- A model without a Factory can still be an aggregate child. The package reports that relationship but does not invent how to persist the child; use an application-owned workflow or provide a suitable Factory.
- Domain operations are currently analyzed and stored in `workflow_analysis.domain_understanding`; this stage does not execute them. Until the workflow planner and safe execution engine are complete, complex services/builders still require the existing explicit application-owned workflow contract.
- One run currently supports models on the same database connection.
- Circular required relationships need application-specific handling.
- Eloquent-created side effects are tracked only when they use the run's database connection. Bulk inserts, raw SQL, external APIs, and filesystem changes require explicit application cleanup.
- AI output is fictitious and is not a source of truth for real prices, inventory, tax, or financial data.
- The package is not yet a stable 1.0 release.

## Development

See CONTRIBUTING.md for setup and checks.

Licensed under MIT; see LICENSE.
