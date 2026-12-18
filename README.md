# Laravel AI Demo Data

Generate realistic, fictitious demo records for Laravel applications with Google Gemini or Faker. The package discovers Eloquent models and database structure, creates a reviewable profile, validates generated values, and persists records through your application's factories.

> **Status:** Beta / initial development. Review the limitations below before using this package with important data.

## Features

- Composer package with Laravel auto-discovery.
- Interactive setup for Gemini or Faker.
- Each application uses its own Gemini API key; no shared key is shipped.
- Read-only Eloquent model, column, foreign-key, and relationship discovery.
- Reviewable PHP profiles with explicit fields and relationship hints.
- Structured JSON generation in batches.
- Faker mode without an AI key.
- Type, length, range, required-field, and allowed-value validation.
- Fixed/source-of-truth values are applied after AI output.
- Cache of generated payloads.
- Eloquent factory persistence, run history, and scoped cleanup.
- Local/testing-only safety defaults.

## Requirements

- PHP 8.2+
- Laravel 11, 12, or 13
- A configured database connection
- For AI generation: your own Gemini API key. Faker requires no external API key.

## Install

The package is currently installed from GitHub; it is not yet published on Packagist.

~~~bash
composer config repositories.laravel-ai-demo-data vcs https://github.com/4gu14r/laravel-ai-demo-data.git
composer require 4gu14r/laravel-ai-demo-data:dev-develop
~~~

## Configure

~~~bash
php artisan demo-data:install
~~~

Choose **Gemini** to enter your own key through a hidden prompt, or **Faker** to work without an AI service. For Gemini, create a key at https://aistudio.google.com/apikey.

The consuming application's `.env` contains:

~~~dotenv
DEMO_DATA_AI_PROVIDER=gemini
GEMINI_API_KEY=your-own-key
DEMO_DATA_GEMINI_MODEL=your-supported-model
~~~

Test the connection:

~~~bash
php artisan demo-data:test-connection
~~~

Google controls Gemini model availability, free-tier eligibility, and quotas. They can change; free usage is not unlimited. The package does not enable billing.

## Discover and configure models

~~~bash
php artisan demo-data:discover
php artisan demo-data:validate-profile
~~~

Discovery writes `config/demo-data-profile.php` and does not change application business data. The generated profile deliberately starts with `count = 0` and `fields = []`. Review the suggestions, enable only the models/fields you need, and configure relationships explicitly.

See:
- [Installation and configuration](docs/installation.md)
- [Profile reference and relationships](docs/profiles.md)
- [Gemini, Faker, and cache](docs/providers.md)
- [Run tracking and cleanup safety](docs/safety-and-cleanup.md)
- [Example profile](examples/demo-data-profile.php)

## Generate

Apply database migrations first (including the package's tracking migrations), then run:

~~~bash
php artisan migrate
php artisan demo-data:generate
~~~

Useful options:

~~~bash
# Generate and validate without writing to the database
php artisan demo-data:generate --dry-run

# Generate only selected model classes
php artisan demo-data:generate --only="App\\Models\\Category,App\\Models\\Product"

# Request fresh AI output instead of reusing cached payloads
php artisan demo-data:generate --refresh-ai

# Intentionally create another copy of a completed profile
php artisan demo-data:generate --new-run
~~~

The same completed profile/provider is blocked by default to prevent accidental duplicates.

## Review and clean a run

~~~bash
php artisan demo-data:runs
php artisan demo-data:clear --run=123
~~~

Cleanup is limited to records and pivot links tracked by the selected run. It refuses to delete a record while another database row still references it.

## Safety

Generation and cleanup are restricted to `local` and `testing` by default. Deliberate use elsewhere requires both `DEMO_DATA_ALLOW_PRODUCTION=true` and `--force`. Do not use this package to seed live production data. Back up important databases before testing cleanup.

## Limitations

- Discovery suggests configuration; it does not infer every business rule.
- Each profile must be reviewed and explicitly enable models and fields.
- Each persisted model needs a Laravel factory.
- Relationship hints must match the application's actual Eloquent methods.
- One run currently supports models on the same database connection.
- Circular required relationships need application-specific handling.
- Faker creates generic values; Gemini is better suited to domain-specific names/descriptions.
- AI output is fictitious and is not a source of truth for real prices, inventory, tax, or financial data.
- The package is not yet a stable 1.0 release.

## Development

See [CONTRIBUTING.md](CONTRIBUTING.md) for setup and checks. See [docs/release-process.md](docs/release-process.md) for Gitflow and release steps.

## Security and license

Never commit API keys, `.env` files, real personal data, or database exports. See [SECURITY.md](SECURITY.md). Licensed under MIT; see [LICENSE](LICENSE).
