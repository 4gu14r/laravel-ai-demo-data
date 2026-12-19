# Getting started

This guide takes you from a fresh Laravel installation to your first generated demo records.

The shortest safe workflow is:

1. Install the package.
2. Choose Gemini or Faker.
3. Prepare the database and discover your models.
4. Configure the profile.
5. Validate, preview, and generate.
6. Review or clean up the run.

You do not need to configure every model discovered by the package. Start with a small set of models and add more after the first successful run.

## Before you start

Your application must have:

- PHP 8.2 or newer.
- Laravel 12 or 13.
- A working database connection.
- Eloquent models with Laravel factories for every model you want to generate.

**Use a local or disposable testing database.** Do not run demo-data generation against production or a database containing important records. The package is intended for local/testing use by default.

## 1. Install the package

Run these commands from the root directory of your Laravel application:

~~~bash
composer config repositories.laravel-ai-demo-data vcs https://github.com/4gu14r/laravel-ai-demo-data.git
composer require --dev 4gu14r/laravel-ai-demo-data:dev-develop
~~~

The `--dev` flag keeps this development tool out of normal production installs that use `composer install --no-dev`.

Laravel automatically discovers the package. You do not need to register a service provider manually.

## 2. Choose Gemini or Faker

Run the interactive installer:

~~~bash
php artisan demo-data:install
~~~

Choose one provider:

### Gemini (AI-generated values)

1. Create an API key in [Google AI Studio](https://aistudio.google.com/apikey).
2. Choose `gemini` in the installer.
3. Paste the key when prompted. The prompt is hidden; the characters will not appear on screen.
4. Choose a Gemini model that is currently available to your Google project and supports `generateContent`. Check Google's [model list](https://ai.google.dev/gemini-api/docs/models) when choosing the model.

The installer saves the provider, key, and model in your Laravel application's `.env`. It does not print the key.

Test the connection:

~~~bash
php artisan demo-data:test-connection
~~~

Continue only after you see **Gemini connection successful**.

Google controls model availability, free-tier eligibility, and quotas. Free usage is not unlimited and can change. This package does not enable billing.

### Faker (no API key)

Choose `faker` in the installer. Faker works locally, makes no AI requests, and does not need an API key.

You can switch providers later by running `php artisan demo-data:install` again.

**Never commit your `.env` file or share your Gemini API key.**

## 3. Prepare the database and discover models

### Run the package migrations

Run the normal Laravel migration command:

~~~bash
php artisan migrate
~~~

This applies pending application migrations and the package's three run-tracking migrations. The tracking tables record which records belong to each generation run.

Do not use `migrate:fresh` for this setup. It deletes all tables and data in the selected database.

### Discover your models

Run:

~~~bash
php artisan demo-data:discover
~~~

By default, discovery creates:

~~~text
config/demo-data-profile.php
~~~

Discovery is read-only for your application data. It inspects models, columns, foreign keys, and common Eloquent relationships. It does **not** generate or insert records.

### Important: discovery is not generation

The new profile intentionally starts with:

- `count = 0`: no records will be created for that model.
- `fields = []`: no provider-generated fields are enabled.
- `suggested_fields`: suggestions for you to review, not active fields.
- `discovered_relationships`: detected relationships, not active relationship rules.

You must edit `config/demo-data-profile.php` before generating anything.

For the normal workflow, do not pass `--output`. That option writes the starter profile to a custom path. If you discover to `storage/app/demo-data-discovery.php`, the generator will not automatically use that file.

**Do not run discovery again after manually configuring the profile unless you intend to replace it.** Use `--force` only when you deliberately want to overwrite the existing profile.

## 4. Configure the profile

Open `config/demo-data-profile.php` and configure only the models and fields you want.

Here is a small example with categories and products:

~~~php
<?php

declare(strict_types=1);

return [
    'name' => 'catalog-demo',
    'context' => 'A small Brazilian retail catalog. All generated data is fictitious.',

    'models' => [
        App\Models\Category::class => [
            'count' => 5,
            'fields' => [
                'name' => [
                    'type' => 'string',
                    'description' => 'A short, realistic category name for a Brazilian retail catalog.',
                    'max_length' => 80,
                ],
            ],
            'fixed' => [],
            'factory_states' => [],
            'relationships' => [],
        ],

        App\Models\Product::class => [
            'count' => 20,
            'fields' => [
                'name' => [
                    'type' => 'string',
                    'description' => 'A realistic fictitious product name suitable for a Brazilian retail catalog.',
                    'max_length' => 120,
                ],
                'sale_price' => [
                    'type' => 'number',
                    'description' => 'A plausible fictitious sale price in Brazilian reais. Return a number only.',
                    'minimum' => 2,
                    'maximum' => 250,
                ],
            ],
            'fixed' => [],
            'factory_states' => [],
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

Adapt the example to your actual model names, table columns, and relationship methods. Do not copy a field into the profile unless that column exists in your database.

### What the profile settings mean

| Setting | Meaning |
|---|---|
| `count` | Number of records to create for the model. Use `0` to skip it. |
| `fields` | Fields whose values Gemini or Faker should generate. |
| `fixed` | Values that must be the same for every generated record of that model. |
| `factory_states` | Optional Laravel factory states to apply. |
| `relationships` | Relationships the package should connect to records generated in this run or existing records. |

Supported field types are `string`, `integer`, `number`, `boolean`, `date`, and `date-time`. You can add descriptions, numeric limits, string length limits, and allowed values.

### How Gemini and Laravel factories work together

This is the most important rule:

- Gemini (or Faker) generates values only for fields listed under `fields`.
- Those generated values are passed to the model's Laravel factory as attribute overrides.
- Values not listed under `fields` or `fixed` continue to come from the factory's `definition()`, including any `fake()` defaults.
- The package persists the model with Laravel's `Factory::create()`.

As a result, the normal factory lifecycle runs, including `afterMaking`, `afterCreating`, Eloquent model events, observers, casts, and mutators.

Every model you generate must have a working Laravel factory (usually through the `HasFactory` trait).

**Important business-logic boundary:** the package calls model factories. It does not automatically call your controllers, form requests, or application services. If your application normally uses a service or builder to perform additional business rules, those rules are not invoked just because a factory is used. Keep factory/observer side effects in mind when designing the profile.

For more examples, relationship strategies, and field options, see [Profile configuration](profiles.md).

## 5. Validate, preview, and generate

First validate the profile:

~~~bash
php artisan demo-data:validate-profile
~~~

This checks model classes, tables, fields, factories' related model configuration, and relationship hints. It does not call Gemini or create business records.

Then preview the generated data:

~~~bash
php artisan demo-data:generate --dry-run
~~~

A successful dry run reports how many records were generated and validated for each model.

**A dry run does not write business records or create a completed generation run.** With Gemini, it still sends requests to Google and may use API quota. Generated provider responses may also be cached according to your package configuration.

If validation or preview fails, fix the profile before continuing. Do not skip this step on your first run.

### Generate the records

When the profile is valid and the preview looks right, run:

~~~bash
php artisan demo-data:generate
~~~

The package will:

1. Generate and validate the configured values.
2. Create models through their Laravel factories.
3. Apply configured relationships.
4. Record the created model IDs in a demo-data run.
5. Mark the run as completed.

The command prints a run ID, for example:

~~~text
Demo-data run #1 completed.
Category: 5 record(s)
Product: 20 record(s)
~~~

Save that run ID. You will need it if you later want to clean up the records created by that run.

## 6. Review or remove a run

List recent runs:

~~~bash
php artisan demo-data:runs
~~~

To remove one completed run, use its ID:

~~~bash
php artisan demo-data:clear --run=1
~~~

Replace `1` with the ID shown by your own command. Cleanup removes only records and many-to-many links tracked for that run. It checks for external foreign-key references and stops rather than deleting records that are still referenced.

**Cleanup limitation:** extra records created indirectly inside a factory callback or model observer are not automatically added to the run tracker. Review those side effects before relying on cleanup, and test the full create-and-cleanup flow on disposable data first.

## Useful options

| Command | When to use it |
|---|---|
| `php artisan demo-data:generate --dry-run` | Generate and validate without saving business records. |
| `php artisan demo-data:generate --refresh-ai` | Ignore cached provider output and ask for fresh values. |
| `php artisan demo-data:generate --new-run` | Intentionally create another copy of the same completed profile. |
| `php artisan demo-data:generate --only="App\Models\\Category,App\Models\\Product"` | Generate only selected models. Include any generated relationship dependencies they require. |
| `php artisan demo-data:runs --limit=50` | Show more generation history. |

The package blocks a second completed run with the same profile and provider by default. Use `--new-run` only when you really intend to create another copy.

## Common problems

**The profile file was not found**

Run `php artisan demo-data:discover` without `--output`. The default location is `config/demo-data-profile.php`. If you changed `DEMO_DATA_PROFILE_PATH`, use that configured location instead.

**The discovery command says no fields are enabled**

That is expected. Discovery only suggests fields. Set a positive `count` and explicitly add the fields you want under `fields`.

**The validator says a factory is missing**

Add Laravel's `HasFactory` trait and a working factory for that model. Also check that the factory returns the correct model class.

**A relationship cannot be resolved**

Check that the relationship name exactly matches an Eloquent method, its type and related model are correct, and any `strategy = generated` dependency is also included in the profile with a positive count. All models in one run must use the same database connection.

**Gemini returns 401 or 403**

Check that the API key is correct, active, and allowed to use the selected model. Do not paste the key into an issue or support message.

**Gemini returns 404**

The model identifier may not exist or may not support `generateContent` with the configured API version. Choose a model from Google's current [model list](https://ai.google.dev/gemini-api/docs/models), then rerun `php artisan demo-data:install`.

**Gemini returns 429**

The project or model may have reached a rate limit or quota. Check the current quota and eligibility in Google AI Studio. The package does not silently switch to paid usage.

**Gemini returns `MAX_TOKENS` or invalid data**

Try a clearer field description, a smaller model batch, or less complicated output. The package validates every response and will not persist a response that fails validation.

## More documentation

- [Installation and configuration](installation.md)
- [Gemini, Faker, and response cache](providers.md)
- [Profile fields and relationships](profiles.md)
- [Run history, safety, and cleanup](safety-and-cleanup.md)

For issues, include the command and error message, but never include your `.env`, API key, database password, or real customer data.
