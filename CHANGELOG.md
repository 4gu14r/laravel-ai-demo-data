# Changelog

All notable changes to this project will be documented here.

## Unreleased

- Split project configuration into source-grounded project understanding, bounded model-decision batches, and relationship batches after all model choices are known. Added per-analysis retry limits and command metrics while preserving global model and cross-batch relationship validation.

- Improve Gemini temporary server-error diagnostics, respect bounded `Retry-After` hints, and add jittered exponential backoff.

- Discover finite allowed values from PostgreSQL/SQLite CHECK constraints, PostgreSQL native enum types, MySQL/MariaDB CHECK constraints and native ENUM columns, and SQL Server CHECK constraints.
- Statically discover conventional Factory enum selections through `fake()->randomElement(Enum::cases())` and `Enum::selectableValues()` without invoking application enum methods.
- Discover backed enums named after a model and field in conventional sibling `Enums` namespaces, including fields whose Factory contains only a literal default and whose model has no Eloquent enum cast.
- Infer bounded character-column maximum lengths and reject generated or fixed values that exceed them before persistence.
- Intersect database restrictions, Factory-selected values, Eloquent backed-enum casts, and optional Factory field constraints before sending strict enums to Gemini and validating generated or fixed values before persistence. Composite and logical CHECK expressions are ignored rather than guessed.

- Added read-only static discovery of conventional Eloquent observer registrations, lifecycle events, and direct model write effects so profiles can distinguish primary records from observer-derived records.
- Observer-derived models are now excluded from direct generation and protected by profile validation, even when an AI recommendation or manual profile edit attempts to enable them.
- Added aggregate-child discovery for non-factory models reached through factory-backed `hasOne` and `hasMany` relationships, with actionable guidance in generated profile comments.
- Included workflow evidence in Gemini profile analysis while excluding PHP source contents, comments, string literals, credentials, configuration values, and database records.
- Added regression tests proving workflow discovery does not execute observer/provider code and ignores examples in comments and string literals.

- Discovery now enables every model with a usable Laravel factory by default and comments out discovered models without factories, including the reason.
- Added factory-declared structured payloads for nested arrays and objects, with recursive Gemini response validation.
- Added application-owned demo-data workflows so aggregates can be persisted through existing services and business rules.
- Added run-scoped context helpers for tracking created Eloquent models, recording custom pivot links, and restoring snapshots of pre-existing data.
- Automatically track Eloquent models created by factory relationships, callbacks, observers, and workflows on the run's database connection.
- Factory-only models with no AI-eligible scalar fields can still run their normal Laravel factory lifecycle without a Gemini request.
- Added documentation for automatic discovery, aggregate workflows, side-effect tracking, and safe cleanup.

- Added an opt-in `DemoDataSeeder` for Laravel's standard database seeding lifecycle.
- Added a detailed step-by-step guide for generating Demo Data during `php artisan migrate:fresh --seed`.

- Laravel package foundation and Composer auto-discovery.
- Gemini-only structured AI generation; Laravel factories define model attributes and create persisted records.
- Automatic factory, model, and database schema inspection so profiles do not require manually declared fields or types.
- Schema-constrained Gemini prompts with model context, optional field instructions, and fictitious values.
- Safe exclusion of identifiers, foreign keys, credentials, personal/contact fields, timestamps, and nested factory relationships from AI input.
- Factory lifecycle support, including configured factory states, callbacks, Eloquent events, and observers.
- Batched generation, response validation, caching, retries, run tracking, duplicate-run protection, and scoped cleanup.
- Artisan commands for Gemini setup and connection tests, discovery, validation, generation, run listing, and cleanup.
- Beginner-friendly usage guides, safety documentation, and CI compatibility matrix.
