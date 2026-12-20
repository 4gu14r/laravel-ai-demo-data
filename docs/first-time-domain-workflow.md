# First-time setup: use your existing Laravel application

This guide starts from an existing Laravel application. You do **not** need to create tutorial Models, migrations, Factories, services, or workflow classes just to try Laravel AI Demo Data.

The package inspects the application structure that already exists and asks Gemini to create a ready-to-review demo-data profile.

## Requirements

- Laravel 12 or Laravel 13.
- PHP 8.2 or newer and Composer.
- A configured database connection.
- Existing Eloquent models with working Laravel Factories for the models you want to generate.
- A Google Gemini API key.

Use a local or disposable testing database. The package is intended for local/testing use by default.

Open a terminal in the root of the Laravel application that will receive the demo data. It must contain \`artisan\` and \`composer.json\`.

## 1. Install the package

Run these commands from the Laravel application root:

~~~bash
composer config repositories.laravel-ai-demo-data vcs https://github.com/4gu14r/laravel-ai-demo-data.git
composer require --dev 4gu14r/laravel-ai-demo-data:dev-develop
~~~

Composer installs the package as a development dependency. Laravel discovers its service provider automatically; do not register it manually.

## 2. Configure Gemini

Run the installer:

~~~bash
php artisan demo-data:install
~~~

Enter your own Gemini API key when prompted. The installer stores it in the Laravel application's \`.env\` file without displaying the key.

Create or manage the key in [Google AI Studio](https://aistudio.google.com/apikey), then test the connection:

~~~bash
php artisan demo-data:test-connection
~~~

The configured Gemini model must be available to your Google project. Model access, free-tier eligibility, and quotas are controlled by Google and can change. Usage is not unlimited.

## 3. Apply pending migrations

~~~bash
php artisan migrate
~~~

This applies pending application migrations and the package's run-tracking migrations. It does not drop or rebuild existing tables. Never use \`migrate:fresh\` on a database containing data you need.

## 4. Let Gemini configure the existing project

Run one command:

~~~bash
php artisan demo-data:configure
~~~

The command:

1. Discovers existing Eloquent models and their database tables.
2. Inspects Laravel Factory definitions without creating records or expanding nested factories.
3. Reads safe column metadata and existing Eloquent relationships, including allowed values from backed-enum casts and Factory field constraints.
4. Statically scans application source for conventional Eloquent observer registrations and direct model write operations, without executing application code.
5. Detects non-factory models that are children of factory-backed models through hasOne or hasMany relationships.
6. Sends structural and workflow metadata to Gemini so it can infer the application domain and choose useful direct-generation models.
7. The package forcibly excludes observer-derived models from direct generation, regardless of the AI recommendation. It repeats the static observer scan before each generation run, so older saved profiles receive the same protection.
8. Validates every model and relationship against the discovered allowlists.
9. Writes the profile to config/demo-data-profile.php.

You do not need to list fields, choose their types, write field instructions, declare relationship hints, or create a custom Factory schema for ordinary model generation.

### What is sent to Gemini
Finite allowed values discovered from supported database CHECK constraints and native enum columns are included in the structured schema. The package also recognizes conventionally named model-field backed enums (for example, `ModelNameFieldNameEnum` in a sibling `Enums` namespace) and Factory expressions such as `fake()->randomElement(Enum::cases())` or `fake()->randomElement(Enum::selectableValues())`. Enum cases are read without invoking application-defined enum methods. These lists are intersected with PHP backed-enum casts and explicit Factory field constraints. Bounded character-column lengths are sent as generation limits and validated in PHP. Gemini must choose from the allowed values; generated and fixed values are checked again before persistence. Composite, logical, or otherwise non-finite CHECK expressions are not guessed.



The analysis request contains structural metadata such as model class names, table names, safe column names and types, Factory class names, safe Factory attribute names and types, and discovered relationship names and targets.

The package does **not** send database records, Factory sample values, credentials, contact/personal fields excluded by its safety rules, API keys, or the application's \`.env\` contents. The command does not create, update, or delete application records.

The generated PHP profile is configuration, not executable AI-generated application code. The package does not generate arbitrary services or modify your business logic.

### How workflow-aware selection works

The package recognizes three different roles:

- **Direct model:** the package creates it through its existing Laravel Factory.
- **Observer-derived model:** an application observer creates or changes it when another model is persisted. It is marked with generation_mode = derived, enabled = false, and count = 0. The validator rejects attempts to generate it directly. The normal observer still runs when the source model is actually generated.
- **Aggregate child without a Factory:** a model discovered as the target of a parent's hasOne or hasMany relationship is reported as a child, not as an independent record type. It remains outside the active generation profile until the application provides a suitable Factory or an explicit DemoDataWorkflow.

For example, when a movement-item observer calls Stock::firstOrCreate() and updates its quantity, Stock is derived from the movement item and should not be seeded separately. A model such as ProductComponent, reached through Product::components(), is an aggregate child; its own creation rules still belong to the application's combo workflow.

The scanner sends only class names, observer event names, relationship metadata, and recognized write-operation names to Gemini. It does not send PHP source text, string literals, credentials, configuration values, or database records.

### What if a model has no Factory?

Models without a usable Laravel Factory are not enabled. The command reports them instead of creating or guessing executable Factory code. No tutorial-only Factory or Model is required.

## 5. Validate and preview

Validate the generated profile:

~~~bash
php artisan demo-data:validate-profile
~~~

Then request a preview:

~~~bash
php artisan demo-data:generate --dry-run
~~~

The dry run asks Gemini to generate values and validates the response without saving business records. It still contacts Google and may consume API quota.

Open \`config/demo-data-profile.php\` to review the inferred model selection and counts. The profile is intentionally conservative, but check that it matches the purpose of your local dataset before writing records.

If you want Gemini to analyze the project structure again and replace the profile:

~~~bash
php artisan demo-data:configure --force
~~~

Do not use \`--force\` unless you intend to replace the existing profile.

## 6. Generate the demo data

When the preview is acceptable:

~~~bash
php artisan demo-data:generate
~~~

The package asks Gemini for fictitious values, validates them, and persists records through the application's existing Laravel Factories. Factory callbacks, Eloquent events, and observers continue to run.

## 7. Review or remove a run

List generation history:

~~~bash
php artisan demo-data:runs
~~~

Remove one completed run by its actual ID:

~~~bash
php artisan demo-data:clear --run=1
~~~

Replace \`1\` with the run ID reported by your application. Cleanup removes only records and pivot links tracked for that run. It checks for external foreign-key references and stops rather than deleting records that are still referenced.

## Advanced application workflows

The automatic profile works with existing Laravel Factories and relationships. Some business operations cannot safely be inferred from database structure alone—for example, checkout flows, stock reservation, accounting entries, or services that update pre-existing records.

For those cases, the application can explicitly provide a \`DemoDataWorkflow\` that calls its existing services and implements safe cleanup. This is an advanced integration, not a prerequisite for ordinary first-time use. See [Application domain workflows](domain-workflows.md).

## Troubleshooting

**No models were selected**

Check that your models are in the configured discovery directory (by default, \`app/Models\`), their tables exist in the selected database, and they expose working Laravel Factories.

**Gemini returned an invalid recommendation**

The package rejects unknown models, unknown relationships, duplicate entries, missing models, invalid counts, or relationships to disabled models. No profile is written when the response fails validation. Run \`php artisan demo-data:configure --force\` to request a new analysis.

**The profile already exists**

Review the current file first. Use \`php artisan demo-data:configure --force\` only when you want Gemini to replace it.

**Generation reports a relationship error**

The selected relationship may depend on a model that was disabled or has no generated records. Review the generated profile and disable only relationships that are not needed.

**Gemini returns an authentication, quota, or model error**

Check the API key and configured model in Google AI Studio. The package does not enable billing or silently switch to paid usage.

Never share your \`.env\`, API key, database password, database export, or real customer data in an issue.
