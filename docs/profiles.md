# Data profiles

A profile decides **which models** to generate, **how many records** to create, and which relationships should connect them. The recommended path is to let Gemini create this profile from the Laravel application that already exists.

## Generate a profile automatically

Run:

~~~bash
php artisan demo-data:configure
~~~

The command inspects existing Eloquent models, database tables, Laravel Factory definitions, safe column metadata, and Eloquent relationships. It also statically scans conventional observer registrations and direct model write operations, and identifies non-factory aggregate children. Gemini uses this workflow map and the structural details to infer the application domain, select useful direct-generation models, choose conservative record counts, and recommend relationships.

The command writes config/demo-data-profile.php. It validates every model and relationship against the metadata discovered by Laravel before writing the file. If validation fails, the existing profile is left untouched.

The analysis does not read database records, expand Factory values, create models, or modify application data. It does not send Factory sample values, API keys, .env contents, credentials, or fields excluded by the package's safety rules to Gemini.

To regenerate an existing profile:

~~~bash
php artisan demo-data:configure --force
~~~

This replaces the current profile, so inspect it before using --force.

## What Gemini decides

For every factory-backed model, Gemini returns:
- whether the model should participate in the demo-data run;
- a conservative record count (between 1 and 20 for enabled models);
- a concise project/model context to guide fictitious values;
- useful relationships to other enabled factory-backed models.

The package rejects unknown models, duplicate or missing model entries, invalid counts, unknown relationships, and relationships whose target model is disabled. It also omits a relationship if adding it would create a circular generation dependency. Models that the workflow scanner identifies as observer-derived are forcibly disabled with generation_mode = derived; validation rejects profiles that try to generate them directly.

Sensitive and framework-managed fields remain excluded deterministically by the package. Gemini cannot override those exclusions.

## Example generated profile

A generated profile has this general shape:

~~~php
return [
    'name' => 'ai-configured-demo-data',
    'context' => 'A fictitious retail application.',

    'models' => [
        App\Models\Category::class => [
            'enabled' => true,
            'count' => 4,
            'context' => 'Fictitious product categories.',
            'fixed' => [],
            'field_instructions' => [],
            'exclude' => [],
            'factory_states' => [],
            'relationships' => [],
        ],

        App\Models\Product::class => [
            'enabled' => true,
            'count' => 12,
            'context' => 'Fictitious products with plausible retail prices.',
            'fixed' => [],
            'field_instructions' => [],
            'exclude' => [],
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

The actual classes, counts, context, and relationships come from Gemini's analysis of the consuming application. This example illustrates the format only; do not copy it over your generated profile.

## Workflow roles in a generated profile

The generated profile differentiates between:

- generation_mode = direct: the model is eligible for ordinary Factory-based generation. Its enabled and count settings decide whether it participates.
- generation_mode = derived: a registered observer writes to this model while another model is created or updated. It must remain enabled = false and count = 0.
- Aggregate child models without a Factory are listed in the commented discovered-model section with the parent relationship that revealed them. They are not generated independently.

The profile also stores a workflow_analysis summary containing observer registrations, derived model evidence, and aggregate child relationships. This is structural metadata for review; it does not execute or recreate application business logic.

## How model attributes are generated
## Database constraints and strict allowed values

Before asking Gemini to generate field values, the package inspects finite allowed-value restrictions exposed by the active database schema. It supports recognizable CHECK constraints on PostgreSQL, SQLite, MySQL/MariaDB, and SQL Server, plus native enum columns on PostgreSQL and MySQL/MariaDB.

When a field has a finite allowed-value list, those values are sent to Gemini as a strict structured-output enum and are validated again in PHP before any records can be persisted. The package intersects database restrictions with PHP backed-enum casts, conventionally named model-field enums (for example, `ModelNameFieldNameEnum` in a sibling `Enums` namespace), statically recognized Factory expressions such as `fake()->randomElement(Enum::cases())` and `fake()->randomElement(Enum::selectableValues())`, and optional Factory `ProvidesDemoDataFieldConstraints` values. Enum cases are read without invoking application-defined enum methods. If these sources contradict one another, generation stops with a clear validation error rather than guessing.

Finite maximum lengths from bounded character columns (`CHAR`, `VARCHAR`, `NCHAR`, and `NVARCHAR`) are included in the generation instructions and validated again in PHP. Generated and fixed strings that exceed the database limit are rejected before persistence.

Only standalone finite lists are converted into enums. Composite or logical CHECK expressions (including `AND`/`OR` rules and multi-column checks), ranges, and dynamically computed Factory value sets are not guessed. Convention-based model-field enum discovery applies only when a matching backed-enum class follows the documented model/field naming pattern; ambiguous or unrelated enums are not guessed. Keep other constraints in the Factory's `ProvidesDemoDataFieldConstraints` contract or an application-owned workflow. Database constraints remain the final source of truth.



The package reads scalar attribute names and types from each real Factory's definition() and matches them to database columns. Factory sample values are inspected only for PHP types and are never sent to Gemini or copied into the output.

The package asks Gemini to infer the business meaning of eligible attributes from the model, Factory class, database column type, Eloquent casts, column comments, and profile context. Generated values override Factory defaults through Laravel's Factory::create() lifecycle.

The package excludes identifiers, foreign keys, credentials, personal/contact information, and framework-managed timestamps by default. These safety exclusions are enforced by code and cannot be removed by an AI recommendation.

## Optional manual adjustments

The generated profile is ordinary PHP configuration. You may adjust it after generation when your application has requirements that cannot be inferred from names and schema metadata.

- Set enabled=false and count=0 to skip a model.
- Change count to control the number of records.
- Add fixed values only for safe, non-sensitive fields that must be identical.
- Add field_instructions only when an attribute name is genuinely ambiguous.
- Use exclude to leave an otherwise eligible field under Factory control.
- Use factory_states to select an existing Factory state.
- Adjust relationships only when the automatic selection is not appropriate.

These settings are optional refinements, not prerequisites for first-time use.

## Deterministic discovery

For a profile without Gemini analysis:

~~~bash
php artisan demo-data:discover
~~~

This creates a deterministic starter profile with every factory-backed discovered model enabled at one record. It does not infer the domain, choose model counts, or recommend relationships. Use demo-data:configure for the recommended AI-assisted setup.

## Validate

~~~bash
php artisan demo-data:validate-profile
~~~

Validation checks model classes, tables, Factory availability, eligible Factory attributes, workflow contracts, fixed values, field instructions, relationship methods and strategies, and circular dependencies.

For application services and aggregate operations that cannot be represented by normal Factories and Eloquent relationships, see [Application domain workflows](domain-workflows.md).
