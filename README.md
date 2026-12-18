# Laravel AI Demo Data

Generate realistic, schema-aware demo data for Laravel applications using AI or Faker.

> **Project status:** Initial development. The package is not ready for production use yet.

## Goals

- Reusable across independent Laravel applications.
- Bring your own Gemini API key; credentials are never shared or bundled.
- Use Faker without an AI provider.
- Discover application models and database structure to help create a reviewed data profile.
- Generate structured, validated data in batches.
- Persist data through Eloquent factories and application relationships.
- Track generation runs so generated records can be identified and safely cleaned up.
- Default to safe local/testing environments.

## Development targets

The initial compatibility target is PHP 8.2+ and Laravel 11, 12, and 13. The automated compatibility matrix will be refined as implementation progresses.

## Planned workflow

The intended workflow is:

~~~bash
composer require 4gu14r/laravel-ai-demo-data
php artisan demo-data:install
php artisan demo-data:discover
php artisan demo-data:generate
~~~

Commands and features will become available as the package implementation is completed.

## Security principles

- Every consuming application supplies its own provider credentials.
- API keys must never be committed, printed, or included in generated data.
- Discovery is read-only.
- AI output is validated before persistence.
- Existing application records are not overwritten by default.
- Production generation and cleanup are disabled by default.

## Documentation

Full installation, configuration, profile, provider, generation, and cleanup documentation will be added before the first stable release.

## License

This package is open-sourced under the [MIT license](LICENSE).
