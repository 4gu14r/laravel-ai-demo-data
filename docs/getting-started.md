# Getting started

This guide takes you from a fresh Laravel installation to your first demo records. The core idea is simple: **your Laravel factories describe the model attributes; Gemini interprets those attributes and generates their values.** You do not manually copy every database column into a profile.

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

The --dev flag keeps this development tool out of normal production installs that use composer install --no-dev.

Laravel automatically discovers the package. You do not need to register a service provider manually.

## 2. Configure Gemini

Run the installer:

~~~bash
php artisan demo-data:install
~~~

Create your API key in [Google AI Studio](https://aistudio.google.com/apikey). The installer asks for it using a hidden prompt, so the characters will not appear on screen. It stores the key in the Laravel application's .env and does not print the secret.

Choose a Gemini model that is available to your Google project and supports generateContent. Check Google's [model list](https://ai.google.dev/gemini-api/docs/models) when choosing the model.

Test the connection:

~~~bash
php artisan demo-data:test-connection
~~~

Continue only after you see **Gemini connection successful**.

Google controls model availability, free-tier eligibility, and quotas. Free usage is not unlimited and can change.

**Never commit your .env file or share your Gemini API key.**

## 3. Prepare the database and discover models

Run the normal Laravel migration command:

~~~bash
php artisan migrate
~~~

This applies pending application migrations and the package's three run-tracking migrations.

Do not use migrate:fresh on a database containing data you need to keep. If you intentionally want Laravel to rebuild a disposable development database and generate Demo Data during the standard seed lifecycle, follow the **[Laravel database seeding guide](laravel-seeding.md)**.

Now discover your models:

~~~bash
php artisan demo-data:discover
~~~

By default, discovery creates:

~~~text
config/demo-data-profile.php
~~~

Discovery is read-only for your application data. It inspects Eloquent models, database columns, foreign keys, common relationships, and each model's Laravel factory definition. It does **not** generate or insert records.

The command reports how many models have a usable Laravel factory. A model without a usable factory cannot be generated.
