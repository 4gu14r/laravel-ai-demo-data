# Laravel AI Demo Data

Generate realistic, fictitious demo records for an existing Laravel application with Google Gemini and Laravel factories.

The package uses the application's existing Eloquent models, database schema, Laravel Factory definitions, Enums, and relationships as its source of truth. During configuration, it also statically maps relevant PHP source and selected project documentation, then asks Gemini for an evidence-referenced identity of the application's business domain. During generation, related catalog records are exposed as fictitious choices and Gemini selects exact opaque references; PHP resolves those references to the matching Eloquent models instead of choosing a random relation. The default path persists through Laravel Factories; it never executes Controllers, FormRequests, Services, or other consumer operations.

> **Status:** Beta / initial development. Review the safety notes and limitations before using this package with important data.

## Getting started

The first-time guide assumes you already have a Laravel application. It does not ask you to create tutorial Models, migrations, Factories, services, or workflow classes.

### 1. Install the package

Run these commands from the Laravel application root:

~~~bash
composer config repositories.laravel-ai-demo-data vcs https://github.com/4gu14r/laravel-ai-demo-data.git
composer require --dev 4gu14r/laravel-ai-demo-data:dev-main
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

This command analyzes the existing Laravel structure and writes config/demo-data-profile.php. It combines discovered models, schema, Enums, Factories, and relationships with bounded project documentation and sanitized static source evidence from app/, routes/, bootstrap/, database/, tests/, and eligible literal config files. Gemini then produces an evidence-referenced understanding of the application's business rules and model-specific generation guidance. Configuration is split into bounded requests: one project-wide source-understanding stage, model-decision batches, and relationship batches after model enablement is known. This keeps source excerpts out of the later model-selection requests and preserves relationships across different model batches. The command reports request and prompt-size metrics. .env files, database records, Factory sample values, credentials, comments, and free-form source string literals are never sent.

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

- **Laravel describes the data structure.** The package discovers Eloquent models, database columns and constraints, Factory attributes, casts, backed Enums, and relationships. A narrow observer scan identifies models created as lifecycle side effects so they are not generated twice.
- **The project source supplies the business context.** A read-only AST map covers relevant PHP in app/, routes/, bootstrap/, database/, tests/, and config/. Bounded sanitized method excerpts, procedural route files, literal-only config arrays, selected Markdown documentation, and existing model metadata are supplied to Gemini with evidence IDs. Gemini returns a structured domain identity (industry, purpose, business model, primary entities, and vocabulary) with confidence and evidence references. That identity is saved in the profile and reused in per-model generation prompts. Evidence-backed rules and guidance are validated before the profile is written; schema and Factory metadata remain authoritative for actual fields and values.
- **Gemini configures and generates.** It uses discovered model and Factory metadata to select useful models, choose conservative counts and relationships, and generate fictitious values that match the exact fields and allowed values. It cannot invent model classes, columns, enum values, or foreign-key IDs.
- **Database, enum, and Factory rules constrain generated fields.** Finite allowed values from supported database CHECK/ENUM definitions, PHP backed-enum casts, conventional model-field enum names, and Factory `randomElement()` expressions are intersected and passed to Gemini as strict enums. Bounded string-column lengths are also supplied and enforced. Values are validated again before persistence; complex CHECK expressions are not guessed.
- **The package validates the profile.** Unknown models, duplicate or missing model entries, invalid counts, unknown relationships, and relationships to disabled models are rejected before a profile is written. Generated values are checked again against Factory attributes, column constraints, and finite allowed-value sets before persistence.
- **Gemini generates fictitious values.** For each selected model, it interprets eligible attributes from the existing Factory definition and database metadata. For generated belongs-to relationships, Gemini receives only the fictitious related records generated earlier in the same run, chooses an exact opaque reference for each new record, and the package resolves it locally. Unknown references fail validation; generated belongs-to relations do not silently fall back to random selection. Conventional factory-backed aggregates can include nested child lines, related catalog references, derived subtotals, and pre-persistence quantity validation.
- **Laravel executes the Factory lifecycle.** Generated values are passed to each model's existing Factory::create() method. Factory relationships and callbacks, Eloquent casts, mutators, model events, and observers run normally. Complex custom processes can opt into an application-owned DemoDataWorkflow.
- **Source analysis is standard; operation execution remains optional.** The package always reads relevant source statically to understand the project. DEMO_DATA_DOMAIN_WORKFLOWS=true separately enables planning and executing verified application operations. Without that flag, no Controller, Form Request, Service, Action, Job, Command, or other consumer operation is invoked.
- **Runs are tracked and reversible.** Eloquent-created rows and observer side effects are tracked. Existing rows declared as modified are snapshotted before execution (up to `DEMO_DATA_MAX_SNAPSHOT_ROWS` per model) and restored during cleanup without firing application observers a second time.

In the default factory-first mode, the read-only source map and bounded sanitized excerpts are part of profile analysis. The scanner is limited to 2,500 PHP files, 30 MB of source, 512 KB per file, and 12 seconds for AST discovery. Evidence collection is capped at 15,000 methods or 8 seconds. Gemini receives at most the configured evidence budget (32 excerpts, 2,400 characters per excerpt, 36,000 total characters by default). Free-form strings and comments are redacted; enum-like tokens already discovered from model metadata may be retained. Route and bootstrap files are included as bounded file-level evidence. Config files are included only when their entire returned value is a static literal array; files containing env(), config(), closures, function calls, or computed expressions are skipped. Sensitive configuration keys and suspicious values are omitted. The local source root is never sent. The project profile stores evidence IDs, file/line references, and source hashes—not raw excerpts. Environment files, database records, Factory sample values, credentials, and excluded personal/contact fields are not sent.

This is static analysis, not a guarantee that arbitrary dynamic PHP behavior can be fully understood. Unresolved dynamic dispatch, runtime-generated rules, unsupported syntax, or ambiguous behavior must remain explicit uncertainties. Such findings are guidance for generation, not executable validators. The package continues to enforce schema, Factory, Enum, relationship, and locally provable constraints before persistence; it must not claim an ambiguous rule was verified.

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
- [Project-wide source analysis and safety limits](docs/project-source-analysis.md)
- [Advanced application domain workflows](docs/domain-workflows.md)
- [Laravel database seeding integration](docs/laravel-seeding.md)
- [Release process](docs/release-process.md)

## Safety

Generation and cleanup are restricted to local and testing environments by default. Do not use this package to seed live production data. Use a disposable database for first runs and never commit API keys, .env files, real personal data, or database exports.

Gemini free-tier availability and quotas depend on Google's current account, project, region, and model eligibility. Usage is not unlimited. The package does not enable billing or silently switch to paid usage.

## Limitations

- Every enabled model needs a working Laravel Factory. Models without one are reported and excluded rather than receiving generated executable PHP.
- Every enabled model needs a working Laravel Factory. Models without one are excluded rather than receiving generated executable PHP.
- Ordinary generation statically interprets relevant application source but does not execute Controllers, FormRequests, Services, Actions, Jobs, or Commands. For a process that cannot be represented by Factories and Eloquent relationships, use an explicit application-owned DemoDataWorkflow or opt into the advanced verified domain-workflow mode.
- The advanced automatic domain-workflow mode is opt-in through DEMO_DATA_DOMAIN_WORKFLOWS=true. Its static analysis is conservative and may reject dynamic calls or unsupported input shapes; it is not a prerequisite for factory-first generation.
- One run currently supports models on the same database connection.
- Circular required relationships need application-specific handling.
- Eloquent-created side effects are tracked only when they use the run's database connection. Bulk inserts, raw SQL, external APIs, and filesystem changes require explicit application cleanup.
- AI output is fictitious and is not a source of truth for real prices, inventory, tax, or financial data.
- The package is not yet a stable 1.0 release.

## Development

See CONTRIBUTING.md for setup and checks.

Licensed under MIT; see LICENSE.
