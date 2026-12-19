# Getting started

This guide takes you from a fresh Laravel installation to your first demo records. The core idea is simple: **your Laravel factories describe the model attributes; Gemini interprets those attributes and generates their values.** You do not manually copy every database column into a profile.

For a complete first-use example that creates an aggregate through an application service, follow the [First-time domain workflow walkthrough](first-time-domain-workflow.md). This Getting Started guide covers the package's general installation and basic model generation.

The safe workflow is:

1. Install the package.
2. Configure Gemini.
3. Prepare the database and discover models and factories.
4. Choose record counts and optional context.
5. Validate, preview, and generate.
6. Review or clean up the run.

Start with a small set of models and a disposable local database.

## Before you start

Your application must have:

- PHP 8.2 or newer.
- Laravel 12 or 13.
- A working database connection.
- Eloquent models with working Laravel factories for every model you want to generate.
- Your own Google Gemini API key.

**Use a local or disposable testing database.** Do not run demo-data generation against production or a database containing important records. The package is intended for local/testing use by default.

## 1. Install the package

Run these commands from the root directory of your Laravel application:

~~~bash
composer config repositories.laravel-ai-demo-data vcs https://github.com/4gu14r/laravel-ai-demo-data.git
composer require --dev 4gu14r/laravel-ai-demo-data:dev-develop
~~~

The `--dev` flag keeps this development tool out of normal production installs that use `composer install --no-dev`.

Laravel automatically discovers the package. You do not need to register a service provider manually.

## 2. Configure Gemini

Run the installer:

~~~bash
php artisan demo-data:install
~~~

Create your API key in [Google AI Studio](https://aistudio.google.com/apikey). The installer asks for it using a hidden prompt, so the characters will not appear on screen. It stores the key in the Laravel application's `.env` and does not print the secret.

Choose a Gemini model that is available to your Google project and supports `generateContent`. Check Google's [model list](https://ai.google.dev/gemini-api/docs/models) when choosing the model.

Test the connection:

~~~bash
php artisan demo-data:test-connection
~~~

Continue only after you see **Gemini connection successful**.

Google controls model availability, free-tier eligibility, and quotas. Free usage is not unlimited and can change. This package does not enable billing.

**Never commit your `.env` file or share your Gemini API key.**

## 3. Prepare the database and discover models

Run the normal Laravel migration command:

~~~bash
php artisan migrate
~~~

This applies pending application migrations and the package's three run-tracking migrations. Do not use `migrate:fresh` on a database containing data you need to keep. If you intentionally want Laravel to rebuild a disposable development database and generate Demo Data during the standard seed lifecycle, follow the **[Laravel database seeding guide](laravel-seeding.md)**.

Now discover your models:

~~~bash
php artisan demo-data:discover
~~~

By default, discovery creates:

~~~text
config/demo-data-profile.php
~~~

Discovery is read-only for your application data. It inspects Eloquent models, database columns, foreign keys, common relationships, and each model's Laravel factory definition. It does **not** generate or insert records.

The command reports how many models have a usable Laravel factory and enables those entries by default. A model without a usable factory is shown as a commented configuration entry and cannot be activated until a factory or custom supported integration is added.

## 4. Configure the profile

Open `config/demo-data-profile.php`. Factory-backed models are enabled by default with one record each. Adjust the counts and disable anything you do not want to generate.

A small example:

~~~php
<?php

declare(strict_types=1);

return [
    'name' => 'catalog-demo',
    'context' => 'A small Brazilian retail distributor. All generated content is fictitious.',

    'models' => [
        App\Models\Category::class => [
            'count' => 5,
            'context' => 'Categories of drinks sold by a Brazilian distributor.',
        ],

        App\Models\Product::class => [
            'count' => 20,
            'context' => 'Packaged beverages sold in Brazil. Use plausible Brazilian product naming and prices.',
            'field_instructions' => [
                'sku' => 'Generate a fictitious SKU in the format ABC-12345.',
                'sale_price' => 'Use plausible retail prices in Brazilian reais as a numeric value.',
            ],
            'relationships' => [
                'category' => [
                    'type' => 'belongs_to',
                    'model' => App\Models\Category::class,
                    'strategy' => 'generated',
                    'required' => true,
                ],
            ],
        ],
    ],
];
~~~

Notice what is **not** in this profile: there is no `fields` array, no manually declared types, and no need to describe ordinary attributes one by one.

### What Gemini receives from your Laravel factory

For each selected model, the package calls its Laravel `factory()` method and inspects the factory's `definition()`. It matches scalar factory attribute names to actual database columns, and infers types from the database schema (using the factory default's PHP type as a fallback).

For example, a factory may define:

~~~php
public function definition(): array
{
    return [
        'name' => 'Factory default product name',
        'description' => 'Factory default description.',
        'sale_price' => 0.0,
        'sku' => 'DEF-00000',
    ];
}
~~~

The package uses the attribute names and types as context. Gemini interprets that `name` is a product name, `description` is product copy, `sale_price` is a numeric price, and `sku` is a code, then generates realistic fictitious values. The example Faker expressions are **not** sent to Gemini as values; the inspector uses factory defaults only to identify the PHP value types. The generated values override those factory defaults when `Factory::create()` runs.

Attributes that are excluded or are not eligible for AI generation remain under the control of your normal Laravel factory, including nested factory relationships.

### Profile settings

| Setting | Purpose |
|---|---|
| `enabled` | Whether the model participates in this run. Use `false` to keep it configured but skip it. |
| `count` | Number of records to create. Use `0` to skip the model. |
| `context` | Optional project-level or model-level business context for Gemini. |
| `fixed` | Values that must be the same for every record of that model. |
| `exclude` | Otherwise eligible factory attributes to leave under factory control. |
| `field_instructions` | Optional extra guidance for ambiguous attributes, keyed by factory attribute name. |
| `factory_states` | Optional Laravel factory state methods to apply. |
| `relationships` | Explicit relationship strategies for records generated in this run or existing rows. |

The package automatically excludes primary keys, foreign keys, credentials, personal/contact fields, and framework-managed timestamps. Non-scalar factory values such as nested factories and relation objects also stay with Laravel. Do not put secrets or real personal data in model context or field instructions.

Every active model must have a usable Laravel factory. A factory does not need to expose AI-eligible scalar fields: the package can still call it with an empty override array, allowing factory defaults, nested relationships, callbacks, events, and observers to run without a Gemini request. For aggregate inputs that are not database columns, define a structured payload and an application workflow as explained in the [domain workflows guide](domain-workflows.md).

### How factories are used to create records

Gemini produces only the values. Laravel factories still create the model:

- Gemini's values are passed as factory attribute overrides.
- Factory defaults continue to fill attributes not generated by Gemini.
- Laravel's `Factory::create()` lifecycle runs, including `afterMaking`, `afterCreating`, Eloquent events, observers, casts, and mutators.
- The package also applies any explicit relationships configured in the profile.

The package calls model factories and preserves their normal Eloquent lifecycle. It does not guess which controller or service should run. For application business workflows, explicitly connect a factory-declared structured payload to a `DemoDataWorkflow`; the workflow should call your real services, builders, and domain APIs. Eloquent models created by factories, callbacks, observers, and workflows are automatically tracked on the run's database connection. The [domain workflows guide](domain-workflows.md) explains how to restore pre-existing data and clean up an aggregate safely.

## 5. Validate, preview, and generate

Validate the profile:

~~~bash
php artisan demo-data:validate-profile
~~~

This checks model classes, tables, factory availability, eligible factory attributes, fixed values, field instructions, and relationship hints. It does not call Gemini or create business records.

Then preview:

~~~bash
php artisan demo-data:generate --dry-run
~~~

A dry run asks Gemini to generate and validates the values without writing business records. It still sends requests to Google and may use API quota; the response may be cached.

When the preview is correct, generate the records:

~~~bash
php artisan demo-data:generate
~~~

The package will:

1. Ask Gemini for schema-constrained values based on the factory definition and profile context.
2. Validate the response.
3. Create each model using its Laravel factory.
4. Apply configured relationships.
5. Record created model IDs in a demo-data run.

Example command output:

~~~text
Demo-data run #1 completed.
Category: 5 record(s)
Product: 20 record(s)
~~~

Save the run ID so you can clean up exactly that run later.

## 6. Review or remove a run

List recent runs:

~~~bash
php artisan demo-data:runs
~~~

To remove one completed run:

~~~bash
php artisan demo-data:clear --run=1
~~~

Replace `1` with your actual run ID. Cleanup removes only records and many-to-many links tracked for that run. It checks for external foreign-key references and stops instead of deleting records that are still referenced.

**Cleanup safety:** Eloquent records created during the run by factory callbacks, observers, or workflows are automatically tracked on the run's database connection. If a workflow changes records that existed before the run, implement its `cleanup()` method to restore their original values. Raw SQL, bulk inserts, external APIs, and filesystem side effects are not automatically tracked or reversible. Test the complete process on disposable data first.

## Useful options

| Command | When to use it |
|---|---|
| `php artisan demo-data:generate --dry-run` | Generate and validate without saving business records. |
| `php artisan demo-data:generate --refresh-ai` | Ignore cached Gemini output and request fresh values. |
| `php artisan demo-data:generate --new-run` | Intentionally create another copy of the same completed profile. |
| `php artisan demo-data:generate --only="App\Models\Category,App\Models\Product"` | Generate only selected models. Include generated relationship dependencies they require. |
| `php artisan demo-data:runs --limit=50` | Show more generation history. |

The package blocks a second completed run with the same profile by default. Use `--new-run` only when another copy is intentional.

## Common problems

**The profile file was not found**

Run `php artisan demo-data:discover` without `--output`. The default location is `config/demo-data-profile.php`.

**The model has no usable factory**

Add Laravel's `HasFactory` trait or a compatible `factory()` method and define scalar model attributes in the factory's `definition()`. The factory must return an Eloquent model.

**The factory has no eligible AI attributes**

This is allowed. The package can still execute `Factory::create()` with no AI overrides, leaving every value to the Laravel factory. If the model needs a complex aggregate payload, add `ProvidesDemoDataPayload` to the factory and configure an application workflow.

**A relationship cannot be resolved**

Check that the relationship name exactly matches an Eloquent method, its type and related model are correct, and any `strategy = generated` dependency is also included in the profile with a positive count. All models in one run must use the same database connection.

**Gemini returns 401 or 403**

Check that the API key is correct, active, and allowed to use the selected model. Do not paste the key into an issue or support message.

**Gemini returns 404**

The model identifier may not exist or may not support `generateContent` with the configured API version. Choose a model from Google's current [model list](https://ai.google.dev/gemini-api/docs/models), then rerun `php artisan demo-data:install`.

**Gemini returns 429**

The project or model may have reached a rate limit or quota. Check the current quota and eligibility in Google AI Studio. The package does not silently switch to paid usage.

**Gemini returns `MAX_TOKENS` or invalid data**

Try a smaller `DEMO_DATA_BATCH_SIZE`, clearer model-level context, or optional field instructions for ambiguous attributes. The package validates every response and will not persist a response that fails validation.

## More documentation

- [Laravel database seeding: integrate with `migrate:fresh --seed`](laravel-seeding.md)
- [Installation and configuration](installation.md)
- [Gemini generation and response cache](providers.md)
- [Factory-driven profiles and relationships](profiles.md)
- [Run history, safety, and cleanup](safety-and-cleanup.md)
- [First-time walkthrough: from a Laravel app to your first aggregate](first-time-domain-workflow.md)
- [Application domain workflows and aggregate generation](domain-workflows.md)

For issues, include the command and error message, but never include your `.env`, API key, database password, or real customer data.
