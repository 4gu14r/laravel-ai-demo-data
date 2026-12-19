# Laravel AI Demo Data

Generate realistic, fictitious demo records for Laravel applications with Google Gemini or Faker.

The package discovers your Eloquent models, lets you review a data profile, generates and validates attribute values, and persists records through your application's Laravel factories.

> **Status:** Beta / initial development. Review the safety notes and limitations before using this package with important data.

## Getting started

New to the package? Follow the **[step-by-step Getting Started guide](docs/getting-started.md)**. It covers installation, Gemini/Faker setup, model discovery, profile configuration, preview, generation, and cleanup.

The basic workflow is:

1. Install the package as a development dependency.
2. Run `php artisan demo-data:install` and choose Gemini or Faker.
3. Run `php artisan migrate` and `php artisan demo-data:discover`.
4. Edit `config/demo-data-profile.php` to choose models, fields, counts, and relationships.
5. Run `php artisan demo-data:validate-profile`, then `php artisan demo-data:generate --dry-run`.
6. When the preview is correct, run `php artisan demo-data:generate`.

For Gemini, also create an API key in [Google AI Studio](https://aistudio.google.com/apikey) and verify the connection with `php artisan demo-data:test-connection`.

## How it works

- **Gemini or Faker generates attribute values.** Only fields explicitly enabled in the profile are sent to the provider.
- **Laravel factories create the models.** Generated values override matching factory defaults. Fields not configured for generation continue to use the factory's `definition()`.
- **Laravel's factory and Eloquent lifecycle runs.** This includes factory callbacks, model events, observers, casts, and mutators.
- **The package tracks generated model IDs and run metadata.** You can inspect runs and request cleanup by run ID.

The package calls model factories; it does not automatically execute your application's controllers or service-layer workflows. Read the [Getting Started guide](docs/getting-started.md#how-gemini-and-laravel-factories-work-together) before generating models that have additional business rules or observer side effects.

## Requirements

- PHP 8.2+
- Laravel 12 or 13
- A configured database connection
- A Laravel factory for every model you want to generate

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

Replace `123` with the run ID displayed by your own command. Cleanup only removes records and pivot links tracked for that run, and stops when it detects external foreign-key references. Side-effect records created by custom factory callbacks or observers are not automatically tracked.

## Documentation

- [Getting started: complete step-by-step guide](docs/getting-started.md)
- [Installation and configuration reference](docs/installation.md)
- [Gemini, Faker, and response cache](docs/providers.md)
- [Profile fields and relationships](docs/profiles.md)
- [Run history, safety, and cleanup](docs/safety-and-cleanup.md)
- [Release process](docs/release-process.md)

## Safety

Generation and cleanup are restricted to `local` and `testing` by default. Do not use this package to seed live production data. Use a disposable database for first runs and never commit API keys, `.env` files, real personal data, or database exports.

Gemini free-tier availability and quotas depend on Google's current account, project, region, and model eligibility. Usage is not unlimited. The package does not enable billing or silently switch to paid usage.

## Limitations

- Discovery suggests configuration; it does not infer every business rule.
- Profiles must explicitly enable models, counts, fields, and relationships.
- Every generated model needs a Laravel factory.
- Relationship hints must match real Eloquent relationship methods.
- One run currently supports models on the same database connection.
- Circular required relationships need application-specific handling.
- Records created indirectly by factory callbacks or observers are not automatically tracked as run items.
- AI output is fictitious and is not a source of truth for real prices, inventory, tax, or financial data.
- The package is not yet a stable 1.0 release.

## Development

See [CONTRIBUTING.md](CONTRIBUTING.md) for setup and checks.

Licensed under MIT; see [LICENSE](LICENSE).
