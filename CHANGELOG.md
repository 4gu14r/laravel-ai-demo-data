# Changelog

All notable changes to this project will be documented here.

## Unreleased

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
