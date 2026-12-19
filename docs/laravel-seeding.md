# Generate Demo Data with Laravel Database Seeders

This guide explains, one step at a time, how to make Laravel AI Demo Data run as part of Laravel's normal database seeding process.

When everything is configured, this command can rebuild a disposable development database, run all migrations, and then generate demo records with Gemini:

~~~bash
php artisan migrate:fresh --seed
~~~

The package does **not** run this destructive command for you. It only provides a seeder that your application can explicitly include in its own DatabaseSeeder.

## Before you begin

You need:

- A Laravel 12 or 13 application.
- Laravel AI Demo Data installed as a development dependency.
- A working database connection.
- A Gemini API key configured for the application.
- Working Laravel factories for the models in your demo-data profile.
- A local or disposable testing database.

> **Warning:** migrate:fresh drops every table on the selected database connection before running the migrations again. All existing records in that database are lost. Never run it against production or a database containing information you need to keep. Double-check APP_ENV, DB_CONNECTION, and DB_DATABASE before continuing.

## Step 1. Confirm that the application is using a disposable database

Open the Laravel application's .env file.

For a local development setup, the relevant values may look similar to these:

~~~dotenv
APP_ENV=local
DB_CONNECTION=mysql
DB_DATABASE=my_application_local
~~~

Use the actual connection and database name configured on your machine. Do not copy these example values blindly.

If you are unsure which database Laravel will use, inspect the .env file and the active configuration before running migrate:fresh.

## Step 2. Install and configure Laravel AI Demo Data

If the package is not installed yet, follow the [installation guide](installation.md).

From the Laravel application root, run:

~~~bash
php artisan demo-data:install
~~~

Enter your own Gemini API key when the installer asks for it. The key is stored in the application's .env; do not commit that file.

Test the connection:

~~~bash
php artisan demo-data:test-connection
~~~

Continue only after the connection test succeeds.

## Step 3. Create the demo-data profile

First, make sure the database schema exists:

~~~bash
php artisan migrate
~~~

Then ask the package to discover your models and their Laravel factories:

~~~bash
php artisan demo-data:discover
~~~

The command creates this file by default:

~~~text
config/demo-data-profile.php
~~~

Open that profile and review every model with a Laravel factory. Discovery enables these entries with `enabled = true` and `count = 1` by default. Adjust counts or set `enabled = false` for models you want to skip. Models without a usable factory are shown only as commented entries with the discovery reason.

For example:

~~~php
<?php

declare(strict_types=1);

return [
    'name' => 'local-demo-catalog',
    'context' => 'A fictitious catalog for local development.',

    'models' => [
        App\Models\Category::class => [
            'count' => 5,
            'context' => 'Fictitious product categories.',
        ],

        App\Models\Product::class => [
            'count' => 20,
            'context' => 'Fictitious products sold by the application.',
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

Use the model names and relationship methods that actually exist in your application. The example is illustrative; it is not a ready-made profile for every project.

Read the [profile guide](profiles.md) to understand counts, factory fields, relationships, and model context.

## Step 4. Validate the profile before using it in a seeder

Run:

~~~bash
php artisan demo-data:validate-profile
~~~

This checks the profile without creating application records.

Then request a preview:

~~~bash
php artisan demo-data:generate --dry-run
~~~

The preview asks Gemini to generate and validate the values, but it does not persist the generated business records. It still sends an API request and can use Gemini quota.

Resolve any validation or API errors before moving on.

## Step 5. Add the package seeder to your application's DatabaseSeeder

Open the application's existing file:

~~~text
database/seeders/DatabaseSeeder.php
~~~

Do not replace your current seeder or remove its existing calls. Add the import near the top:

~~~php
use Aguiar\LaravelAiDemoData\Database\Seeders\DemoDataSeeder;
~~~

Then add the package seeder to the run method:

~~~php
public function run(): void
{
    // Keep your application's existing seeders.
    $this->call([
        // RolesAndPermissionsSeeder::class,
        // OtherApplicationSeeder::class,

        DemoDataSeeder::class,
    ]);
}
~~~

If your application already calls other seeders, keep them. Place DemoDataSeeder after any seeders that create prerequisite records required by your demo-data profile.

At this point, the class is wired into Laravel, but generation is still disabled by default.

## Step 6. Explicitly enable Demo Data seeding

Open the application's .env file and add:

~~~dotenv
DEMO_DATA_SEEDING_ENABLED=true
~~~

The default is false. This is intentional: installing the package or adding its seeder to DatabaseSeeder must not unexpectedly call Gemini.

To turn the integration off again, change the value to:

~~~dotenv
DEMO_DATA_SEEDING_ENABLED=false
~~~

If the application caches its configuration, clear that cache after changing the value:

~~~bash
php artisan config:clear
~~~

## Step 7. Re-check the database target

Before the destructive command, check these three values one more time:

- APP_ENV should identify your local/testing environment.
- DB_CONNECTION should be the database connection you intend to rebuild.
- DB_DATABASE should identify a disposable database.

The package allows local and testing by default. It preserves its normal environment checks when called from a seeder. Laravel's --force option does not bypass the package's own safety rules.

## Step 8. Rebuild the database and generate the demo records

Only after completing the previous steps, run:

~~~bash
php artisan migrate:fresh --seed
~~~

Laravel performs the following sequence:

1. Drops the existing tables on the selected database connection.
2. Runs the application's migrations and the package's tracking-table migrations.
3. Calls the application's DatabaseSeeder.
4. Your DatabaseSeeder calls DemoDataSeeder.
5. If DEMO_DATA_SEEDING_ENABLED=true, the package loads the configured profile and uses the existing generation and persistence services.
6. Generated records are created through the models' Laravel factories and stored in a tracked Demo Data run.

If DEMO_DATA_SEEDING_ENABLED=false, the package seeder prints a message and returns without calling Gemini or creating demo records.

## Step 9. Confirm that the data was generated

The terminal should show a completed Demo Data run and the number of records generated for each model.

You can also list the tracked runs:

~~~bash
php artisan demo-data:runs
~~~

The package stores the run history and generated model IDs in its tracking tables. Use the run ID shown by the command when reviewing or cleaning up a run.

## Step 10. Understand what happens when you run the seeder again

The package prevents accidental duplicate generation for the same completed profile.

- migrate:fresh --seed starts with newly created tracking tables, so the fresh database can receive a new run.
- Running php artisan db:seed again against the same database and unchanged profile is rejected as a duplicate by default.
- To intentionally generate another copy, use the package's explicit demo-data:generate --new-run command after reviewing the consequences.
- To remove a tracked run, use php artisan demo-data:clear --run=RUN_ID, replacing RUN_ID with the real run ID.

Do not use migrate:fresh as a shortcut for clearing Demo Data when you need to preserve other records. Use the run-specific cleanup command instead.

## Troubleshooting

### No demo records were generated

Check that:

1. DemoDataSeeder::class is included in the application's DatabaseSeeder.
2. DEMO_DATA_SEEDING_ENABLED=true is present in .env.
3. You ran php artisan config:clear after changing the setting when configuration is cached.
4. At least one model in config/demo-data-profile.php is enabled and has a positive count.
5. The profile passes php artisan demo-data:validate-profile.

### The seeder says it is disabled

The feature is disabled by default. Set DEMO_DATA_SEEDING_ENABLED=true in the consuming application's .env, clear cached configuration, and run the seed command again.

### The profile file cannot be found

Run:

~~~bash
php artisan demo-data:discover
~~~

Then review config/demo-data-profile.php and confirm that DEMO_DATA_PROFILE_PATH, if configured, points to the correct file.

### The profile was already generated

The duplicate-run safeguard is working as intended. Review the existing run with php artisan demo-data:runs. Clean the previous run or use the explicit --new-run generation command when another copy is intentional.

### Generation is blocked by the environment safety check

The package allows local and testing by default. Do not disable this protection just to make a production seed pass. Use a disposable development/testing database for generated demo content.

## Important distinction

Laravel owns the migration and seeding sequence. This package only contributes a seeder that you opt into from your application's DatabaseSeeder.

**The package never runs migrate:fresh itself, never chooses your database, and never drops application tables.**
