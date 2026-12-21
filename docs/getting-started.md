# Getting started

Laravel AI Demo Data analyzes an existing Laravel application and uses Gemini to prepare a demo-data profile. The goal is to avoid hand-maintained field lists and relationship configuration: **your existing Laravel Factories and Eloquent relationships describe the application; Gemini interprets the structure and recommends what to generate.**

For the shortest first-use path, follow the [First-time setup guide](first-time-domain-workflow.md). You do not need to create tutorial Models, migrations, Factories, services, or workflow classes.

## Requirements

- PHP 8.2 or newer.
- Laravel 12 or Laravel 13.
- A configured database connection with the application's migrations applied.
- Existing Eloquent models and working Laravel Factories for the models to generate.
- Your own Google Gemini API key.

Use a local or disposable testing database. Generation and cleanup are restricted to local/testing by default.

## 1. Install the package

Run these commands from the root directory of your Laravel application:

~~~bash
composer config repositories.laravel-ai-demo-data vcs https://github.com/4gu14r/laravel-ai-demo-data.git
composer require --dev 4gu14r/laravel-ai-demo-data:dev-develop
~~~

Laravel discovers the service provider automatically. You do not need to register it manually.

## 2. Configure Gemini

Run the installer:

~~~bash
php artisan demo-data:install
~~~

Create your API key in [Google AI Studio](https://aistudio.google.com/apikey). The installer asks for the key using a hidden prompt and stores it in the application's .env file. It does not print the secret.

Test the connection:

~~~bash
php artisan demo-data:test-connection
~~~

Choose a Gemini model available to your Google project and supporting generateContent. Google controls model availability, free-tier eligibility, and quotas. Usage is not unlimited, and this package does not enable billing.

Never commit your .env file or share the API key.

## 3. Apply pending migrations

~~~bash
php artisan migrate
~~~

This applies pending application migrations and the package's run-tracking migrations. Do not use migrate:fresh on a database containing data you need to keep.

## 4. Automatically analyze the project

Run:

~~~bash
php artisan demo-data:configure
~~~

Gemini analyzes the metadata discovered by Laravel and creates:

~~~text
config/demo-data-profile.php
~~~

The command infers:
- the application's general domain and concise generation context;
- which factory-backed business models should be generated;
- conservative record counts;
- useful relationships between discovered models.

The package validates every recommendation against the actual model and relationship allowlists before writing the profile. It does not ask you to copy fields, declare field types, write per-field instructions, or configure ordinary relationships by hand.

The analysis request contains discovered structural metadata and bounded, sanitized source evidence from relevant Laravel layers. It never includes database records, Factory sample values, credentials, excluded personal/contact fields, API keys, or the application's .env contents. Source analysis is read-only; no application operations or records are created or modified during configuration. See [Project-wide source analysis](project-source-analysis.md).

Models without a usable Factory are reported but not enabled. The package does not invent or execute application code to make them appear supported.

To replace an existing profile with a new AI analysis, use --force:

~~~bash
php artisan demo-data:configure --force
~~~

This overwrites the existing profile, so use it only when that is intentional.

## 5. Validate, preview, and generate

Validate the profile:

~~~bash
php artisan demo-data:validate-profile
~~~

Preview generated values without persisting business records:

~~~bash
php artisan demo-data:generate --dry-run
~~~

A dry run still contacts Gemini and may use API quota. Review the model selection and counts in config/demo-data-profile.php. When the preview is acceptable, generate the records:

~~~bash
php artisan demo-data:generate
~~~

The package asks Gemini for schema-constrained fictitious values, validates the response, and persists through Laravel's normal Factory lifecycle. Factory callbacks, Eloquent events, observers, casts, and mutators continue to run.

## 6. Review or remove a run

List recent runs:

~~~bash
php artisan demo-data:runs
~~~

Remove a completed run by its actual ID:

~~~bash
php artisan demo-data:clear --run=1
~~~

Replace 1 with the run ID shown by your application. Cleanup removes only Eloquent records and pivot links tracked for that run. It checks external foreign-key references and stops rather than deleting records that are still referenced.

If an advanced application workflow modifies pre-existing data, its explicit cleanup hook must restore those changes. Bulk SQL, external APIs, and filesystem side effects are not automatically reversible.

## Deterministic discovery and manual profiles

The AI-assisted command is the recommended first-time path. For users who prefer a deterministic starter profile without an AI analysis, the original command is still available:

~~~bash
php artisan demo-data:discover
~~~

It inspects the same Laravel structure and creates a starter profile with factory-backed models enabled at one record each. This is an expert/manual alternative; use demo-data:configure when you want Gemini to infer the application context, counts, and relationships.

## Common problems

**No models were selected**

Check that your models are in the configured discovery directory (by default, app/Models), their database tables exist, and they expose working Laravel Factories.

**Gemini returned an invalid recommendation**

Unknown or duplicate models, missing model entries, invalid counts, unknown relationships, and relationships to disabled models are rejected. No profile is written. Run php artisan demo-data:configure --force to request another analysis.

**A model has no usable Factory**

The model is reported but not enabled. The package does not create a Factory automatically because it cannot safely infer all application-specific setup and callbacks.

**Gemini returns 401, 403, 404, or 429**

Check the API key, selected model, and current model quota in Google AI Studio. The package does not silently switch to paid usage.

## More documentation

- [First-time setup: use your existing Laravel application](first-time-domain-workflow.md)
- [Installation and configuration](installation.md)
- [Gemini generation and response cache](providers.md)
- [Factory-driven profiles and relationships](profiles.md)
- [Project-wide source analysis](project-source-analysis.md)
- [Run history, safety, and cleanup](safety-and-cleanup.md)
- [Application domain workflows and aggregate generation](domain-workflows.md)
- [Laravel database seeding integration](laravel-seeding.md)

For issues, include the command and error message, but never include your .env, API key, database password, database exports, or real customer data.
