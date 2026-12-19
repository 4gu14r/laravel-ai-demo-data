# Laravel AI Demo Data

Generate realistic, fictitious demo records for Laravel applications with Google Gemini and Laravel factories.

The package inspects your Eloquent models and factory definitions. Gemini interprets the model and factory attribute metadata, generates the values, and Laravel factories create and persist the records through the normal factory lifecycle.

> **Status:** Beta / initial development. Review the safety notes and limitations before using this package with important data.

## Getting started

New to the package? Follow the **[step-by-step Getting Started guide](docs/getting-started.md)**. To build your first Factory-driven aggregate from an ordinary Laravel app, follow the **[first-time domain workflow walkthrough](docs/first-time-domain-workflow.md)**. To generate demo records during Laravel's standard seed lifecycle, see the **[Laravel database seeding guide](docs/laravel-seeding.md)**.

The basic workflow is:

1. Install the package as a development dependency.
2. Run `php artisan demo-data:install` and configure your own Gemini API key.
3. Run `php artisan migrate` and `php artisan demo-data:discover`.
4. Review the generated `config/demo-data-profile.php`: factory-backed models are enabled with one record by default, while models without factories are shown as commented entries. Adjust counts or disable models as needed.
5. Run `php artisan demo-data:validate-profile`, then `php artisan demo-data:generate --dry-run`.
6. When the preview is correct, run `php artisan demo-data:generate`.

## How it works

- **Laravel factories define the model structure.** The package inspects scalar attribute names and types from each factory's `definition()` and matches them to database columns.
- **Gemini interprets the attributes and generates the values.** The model name, factory class, attribute names, database types, PHP types, and optional context help Gemini infer the business meaning.
- **The default path preserves the Factory lifecycle.** Generated database attributes override factory defaults through Laravel's `Factory::create()`, so callbacks, Eloquent events, observers, casts, and mutators run normally. Complex aggregates can instead delegate persistence to an explicit application workflow.
- **Sensitive and system-managed fields are excluded by default.** IDs, foreign keys, credentials, personal/contact details, and framework-managed timestamps are not sent to Gemini.
- **Application workflows are supported explicitly.** Factories can declare nested structured payloads and the application workflow that calls its real services, builders, calculations, and domain rules.
- **Creation side effects are tracked.** Eloquent models created by factories, callbacks, observers, and workflows are automatically added to the run history on the run's database connection.
- **Generation runs are tracked.** You can inspect and clean up records by run ID.

Factory defaults are inspected only for attribute names and PHP types; sample values are not sent to Gemini. Attributes excluded from AI generation continue to use the application's normal factory defaults. The package never guesses which controller or service to execute. Complex application flows are connected explicitly through the `ProvidesDemoDataPayload` and `DemoDataWorkflow` contracts.

## Requirements

- PHP 8.2+
- Laravel 12 or 13
- A configured database connection
- A working Laravel factory for every model you want to generate
- A Google Gemini API key

The package is currently installed from GitHub and is not yet published on Packagist:

~~~bash
composer config repositories.laravel-ai-demo-data vcs https://github.com/4gu14r/laravel-ai-demo-data.git
composer require --dev 4gu14r/laravel-ai-demo-data:dev-develop
~~~

## Review and clean runs

List generation runs:

~~~bash
php artisan demo-data:runs
~~~

Clean one selected completed run:

~~~bash
php artisan demo-data:clear --run=123
~~~

Replace `123` with the run ID displayed by your own command. Cleanup first runs each configured workflow's restoration hook, then removes Eloquent records and pivot links tracked for that run. It stops when it detects external foreign-key references. See the [workflow guide](docs/domain-workflows.md) for non-Eloquent effects and restoration requirements.

## Documentation

- [Getting started: complete step-by-step guide](docs/getting-started.md)
- [Laravel database seeding: generate data during `migrate:fresh --seed`](docs/laravel-seeding.md)
- [Installation and configuration reference](docs/installation.md)
- [Gemini generation and response cache](docs/providers.md)
- [Factory-driven profiles and relationships](docs/profiles.md)
- [Run history, safety, and cleanup](docs/safety-and-cleanup.md)
- [First-time walkthrough: from a Laravel app to your first aggregate](docs/first-time-domain-workflow.md)
- [Application domain workflows and aggregate generation](docs/domain-workflows.md)
- [Release process](docs/release-process.md)

## Safety

Generation and cleanup are restricted to `local` and `testing` by default. Do not use this package to seed live production data. Use a disposable database for first runs and never commit API keys, `.env` files, real personal data, or database exports.

Gemini free-tier availability and quotas depend on Google's current account, project, region, and model eligibility. Usage is not unlimited. The package does not enable billing or silently switch to paid usage.

## Limitations

- Factory names and types do not encode every business rule; add model context or optional field instructions when Gemini needs more guidance.
- Every active model needs a working Laravel factory. A factory can run with no AI fields and use its own defaults and callbacks.
- Relationship hints must match real Eloquent relationship methods.
- One run currently supports models on the same database connection.
- Circular required relationships need application-specific handling.
- Eloquent-created side effects are tracked only when they use the run's database connection. Bulk inserts, raw SQL, external APIs, and filesystem changes require explicit application cleanup.
- AI output is fictitious and is not a source of truth for real prices, inventory, tax, or financial data.
- The package is not yet a stable 1.0 release.

## Development

See [CONTRIBUTING.md](CONTRIBUTING.md) for setup and checks.

Licensed under MIT; see [LICENSE](LICENSE).
