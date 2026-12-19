# Data profiles

For a first-time walkthrough, see the [Getting Started guide](getting-started.md), which includes a complete working profile example.

A profile is a PHP file returning an array. It explicitly tells the package which models, fields, quantities, and relationships may be populated.

The provider (Gemini or Faker) generates attribute values; Laravel factories still construct and persist the models. Values configured under `fields` are passed as factory overrides, so they replace the corresponding `fake()` defaults. Attributes not listed in `fields` or `fixed` continue to use the factory definition. This keeps model-specific factory defaults while allowing Gemini to supply realistic values for the fields you enable.

## Discover models

~~~bash
php artisan demo-data:discover
~~~

Discovery scans `app/Models` by default. It reads Eloquent model classes, existing tables, column metadata, foreign keys, and common Eloquent relationship methods. It does not insert or modify application rows.

The generated profile starts with `count => 0` and `fields => []` for every model. `suggested_fields` and `discovered_relationships` are informational only. Review them and explicitly enable the models and fields you want.

## Model configuration

~~~php
return [
    'name' => 'local-demo',
    'context' => 'A small retail business. All generated records are fictitious.',
    'models' => [
        App\Models\Category::class => [
            'count' => 8,
            'fields' => [
                'name' => [
                    'type' => 'string',
                    'description' => 'A concise category name for a Brazilian retail catalog.',
                    'max_length' => 80,
                ],
            ],
            'fixed' => [],
            'factory_states' => [],
            'relationships' => [],
        ],
    ],
];
~~~

Supported field types: `string`, `integer`, `number`, `boolean`, `date`, and `date-time`.

Field definitions can include:
- `description`: instructions for Gemini or hints for Faker.
- `required`: defaults to true.
- `enum` or `allowed_values`: permitted values.
- `minimum` and `maximum`: numeric boundaries.
- `min_length` and `max_length`: string length boundaries.

## Fixed values

Use `fixed` for authoritative values that must not be invented or changed by AI:

~~~php
'fixed' => [
    'is_active' => true,
],
~~~

Fixed values are applied after generated values. The same fixed values are used for each record of that model. Do not put IDs, foreign keys, timestamps, or credentials in this section.

## Factory states

Each persisted model must use Laravel's `HasFactory` trait and expose its own `factory()` / `newFactory()`.

~~~php
'factory_states' => ['published'],
~~~

State names are called on the model's factory and must return another Laravel factory. The package uses Laravel's `Factory::create()`, so normal factory lifecycle callbacks, including `afterMaking` and `afterCreating`, run along with Eloquent model events and observers.

## Relationships

Relationship hints must match real methods on your Eloquent models.

For a `Product::category()` belongs-to relation:

~~~php
App\Models\Product::class => [
    'count' => 30,
    'fields' => [
        'name' => ['type' => 'string', 'description' => 'A realistic fictitious product name.'],
        'sale_price' => ['type' => 'number', 'minimum' => 1, 'maximum' => 250],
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
~~~

Strategies:
- `generated`: choose from records generated earlier in the same run.
- `existing`: choose an existing database row.
- `auto`: prefer generated rows, otherwise use existing rows.

Supported relation types: `belongs_to`, `has_one`, `has_many`, `belongs_to_many`, `morph_to`, `morph_one`, and `morph_many`. A `morph_to` hint requires an explicit `model`. A `belongs_to_many` hint can include `count` (1–100).

Simple dependencies are ordered automatically. Circular required relations need application-specific handling. All models in one run must use the same database connection.

## Validate

~~~bash
php artisan demo-data:validate-profile
~~~

The validator checks model classes, tables, columns, data types, sensitive fields, relationship methods, strategies, and circular dependencies. Always review your profile; discovery cannot infer all business rules.
