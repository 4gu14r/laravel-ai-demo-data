# Application domain workflows and aggregate generation

The default generation path is factory-first: the package reads the application's Models, database schema, Enums, Factory definitions, and Eloquent relationships, and also performs bounded, read-only source analysis across relevant Laravel layers so Gemini can understand business rules. It persists through Laravel's normal Factory lifecycle. Controllers, FormRequests, Services, and other consumer operations are never invoked in this mode.

Advanced automatic domain-workflow analysis is optional and disabled by default. To enable it deliberately, set this value in the consuming application's .env:

~~~dotenv
DEMO_DATA_DOMAIN_WORKFLOWS=true
~~~

Static source analysis and sanitized evidence collection happen in both modes. With this option enabled, the package additionally asks Gemini to identify source-grounded operations, plans a coherent scenario, validates dependencies, and may invoke the selected application methods after safety checks. This mode is intended only for applications that genuinely need to create records through business services rather than ordinary Factories. It remains conservative and can reject dynamic dispatch, unsupported parameters, or unresolved dependencies. Turning it off makes generation use the Factory path and ignore any previously saved automatic scenario plan.

An explicit DemoDataWorkflow attached to a Factory remains a separate opt-in extension for custom persistence and cleanup that cannot be represented by the Factory itself.

**First time using the package?** Start with the [first-time setup guide](first-time-domain-workflow.md). It uses the application's existing Models and Factories and does not require application service/controller integration.

## Source-grounded operation planning (optional)

Project-wide static source analysis is always part of demo-data:configure; its scanning scope, redaction, limits, and uncertainty behavior are documented in [Project-wide source analysis](project-source-analysis.md). This optional section concerns only the extra operation-planning/execution feature when DEMO_DATA_DOMAIN_WORKFLOWS=true. The response must cite discovered evidence IDs and known application/model classes; invented references are rejected. The package stores source references rather than raw excerpts in the profile, validates operation dependencies, and builds a topologically ordered scenario. During a real generation run, each selected operation is rechecked against the current source graph and invoked only after the safety inspector accepts its call chain and prepared inputs.

Keep this mode disabled for ordinary Factory-based data generation. The default path may inspect sanitized application source to understand the domain, but it does not request synthetic HTTP inputs or execute discovered business operations.

## 1. Default Factory lifecycle

A model with a working Laravel factory can use the default path. The package inspects the factory's real `definition()`, asks Gemini to generate eligible scalar values, and calls:

~~~php
$factory->create($generatedAttributes);
~~~

Laravel remains responsible for creating the model. Factory states and callbacks, Eloquent model events, observers, casts, and mutators run through the normal lifecycle.

The package also listens for Eloquent `created` events while a generation run is active. Newly created models from factory relationships, `afterCreating` callbacks, observers, and services are added to the same run history when they use the run's database connection.

A model does not need AI-generated fields to use this path. If every factory attribute is excluded, non-scalar, or otherwise ineligible, the package calls the factory with an empty override array. The factory's defaults and callbacks still run; Gemini is not called for that model.

## 2. Automatically generated Eloquent aggregates

The package can also create a conventional aggregate without an application-owned workflow when the existing Laravel structure provides enough deterministic evidence.

This path is deliberately conservative. It requires:

- A factory-backed parent model with a discovered `hasMany` relationship.
- A child model with its own usable Factory that is identified as an aggregate child by the relationship or class naming convention (for example, `items()`, `lines()`, `details()`, or a child class ending in `Item` or `Line`).
- Any non-parent `belongsTo` reference on the child must point to an enabled, factory-backed model with a stable string field such as `sku`, `code`, `reference`, `slug`, `name`, or `title`.

The package adds the child Factory's eligible attributes as nested structured data in the parent's Gemini schema. It supplies the already generated catalog choices as an allowlist, then resolves the selected natural key to the real Eloquent foreign key during persistence. The child is created through its own Laravel Factory and the actual parent relationship, so normal callbacks, events, and observers still execute.

For example, an `Order` model with `lines(): HasMany` and an `OrderLine` model with `product(): BelongsTo` can be generated as one parent payload with nested lines. The package does not generate the lines as separate top-level rows and does not ask Gemini to invent numeric database IDs.

### Derived subtotals

When there is exactly one discovered aggregate line collection and its Factory exposes numeric `quantity` and `unit_price` attributes, a conventional parent field named `subtotal` or `sub_total` is calculated by the package:

`subtotal = sum(quantity × unit_price)`

The value is calculated in integer cents after validating the nested items; it is not requested from Gemini and does not come from an unrelated Factory random value. Other totals, taxes, discounts, shipping, commissions, fees, and application-specific pricing formulas are not guessed. Use an application-owned workflow when those rules are involved.

### Purchase, sale, and stock direction

When the parent Factory exposes an unambiguous movement type/direction backed enum or allowed values, the package recognizes conventional purchase/inbound and sale/outbound meanings. It validates that line quantities are positive, checks that a generated unit price is not wildly disconnected from the related catalog price, and simulates the generated movement sequence before persistence. Incoming quantities are considered before outgoing quantities so generated sales cannot consume more than the quantity available in that generated scenario.

When the child Factory exposes a conventional backed enum for `direction` with values such as `IN` and `OUT`, that line direction can also describe adjustments whose parent type alone does not say whether stock is added or removed. Observer-derived stock models remain excluded from direct generation; the application observer updates them through the normal Eloquent lifecycle when the aggregate is persisted.

The balance simulation starts from zero for the generated scenario. It does not infer arbitrary pre-existing inventory balances or business-specific adjustment semantics. When a project has starting inventory, reservations, transfers, returns with special rules, bundles, weighted units, or other domain behavior that cannot be established from the inspected structure, use an application-owned workflow rather than relying on a guessed rule.

The default nested line range is one to five items. These limits and the price sanity threshold can be adjusted in the consuming application's `config/demo-data.php`:

~~~php
'generation' => [
    'aggregate_min_items' => 1,
    'aggregate_max_items' => 5,
    'aggregate_price_sanity_ratio' => 10,
],
~~~

Equivalent environment variables are `DEMO_DATA_AGGREGATE_MIN_ITEMS`, `DEMO_DATA_AGGREGATE_MAX_ITEMS`, and `DEMO_DATA_AGGREGATE_PRICE_SANITY_RATIO`.

Catalog string keys used to link generated aggregate children must be non-empty and unique across the complete catalog generation. The generator validates these keys before creating aggregate records and retries an invalid catalog response with local validation feedback. The retry budget is bounded by `aggregate_reference_retries` (default `2`), configurable with `DEMO_DATA_AGGREGATE_REFERENCE_RETRIES`.

The aggregate validator runs before the persistence transaction. A failed reference, invalid subtotal input, incoherent price, or impossible generated stock sequence stops the run before domain records are written. The same validation is used by the dry-run generation path.

## 3. When a Factory is not enough

Some data is not a single model row. Consider an order:

- The order header is persisted.
- Each line is created through an item builder.
- Combos may expand into component lines.
- Prices and subtotals are recalculated using application rules.
- Stock is adjusted through observers or domain services.
- Audit rows may be written.

Those rules may live in services and builders rather than in a factory. Creating `Order` and `OrderItem` directly would bypass the behavior that makes the application correct.

For this case, the factory implements `ProvidesDemoDataPayload`. It declares the additional structured values Gemini must provide and identifies an application-owned `DemoDataWorkflow`.

## 4. Declare structured inputs on the factory

Example factory:

~~~php
<?php

declare(strict_types=1);

namespace App\Database\Factories;

use Aguiar\LaravelAiDemoData\Contracts\ProvidesDemoDataPayload;
use App\Models\Order;
use App\Workflows\GenerateDemoOrder;
use Illuminate\Database\Eloquent\Factories\Factory;

class OrderFactory extends Factory implements ProvidesDemoDataPayload
{
    protected $model = Order::class;

    public function definition(): array
    {
        return [
            'reference' => fake()->bothify('ORD-####'),
            'status' => 'draft',
        ];
    }

    public function demoDataPayloadSchema(): array
    {
        return [
            'items' => [
                'type' => 'array',
                'description' => 'Order lines to submit to the application's order workflow.',
                'min_items' => 1,
                'max_items' => 20,
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'product_description' => [
                            'type' => 'string',
                            'description' => 'A fictitious product description used to find a suitable product.',
                        ],
                        'quantity' => [
                            'type' => 'integer',
                            'description' => 'A positive item quantity.',
                        ],
                        'unit_price' => [
                            'type' => 'number',
                            'description' => 'A plausible fictitious unit price in BRL.',
                        ],
                    ],
                    'required' => ['product_description', 'quantity', 'unit_price'],
                ],
            ],
        ];
    }

    public function demoDataWorkflow(): string
    {
        return GenerateDemoOrder::class;
    }
}
~~~

The normal `definition()` remains the source of truth for real model columns such as `reference` and `status`.

A backed-enum Eloquent cast is discovered automatically and becomes an exact `enum` in Gemini's structured response schema. The generated value is checked against the same allowlist before persistence.

Factories can also implement `ProvidesDemoDataFieldConstraints` to narrow enum values or keep calculated fields out of AI generation:

~~~php
public function demoDataFieldConstraints(): array
{
    return [
        'type' => ['allowed_values' => ['PURCHASE', 'SALE']],
        'subtotal' => ['generated' => false],
    ];
}
~~~

Explicit values are intersected with a PHP backed enum's cases; a factory cannot widen the enum. Fields marked `generated => false` remain Factory/application-owned and are never included in the AI response schema.

The package also supports a convention-based form for applications that install it only as a development dependency. A factory may expose the same public methods without implementing or importing package interfaces:

~~~php
class OrderFactory extends Factory
{
    public function demoDataPayloadSchema(): array
    {
        return [
            'items' => [
                'type' => 'array',
                'min_items' => 1,
                'max_items' => 20,
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'quantity' => ['type' => 'integer'],
                    ],
                    'required' => ['quantity'],
                ],
            ],
        ];
    }

    public function demoDataWorkflow(): string
    {
        return GenerateDemoOrder::class;
    }

    public function demoDataFieldConstraints(): array
    {
        return [
            'status' => ['allowed_values' => ['draft', 'confirmed']],
            'subtotal' => ['generated' => false],
        ];
    }
}
~~~

The workflow can be a normal application class. Use `object` for the context parameter so the application source does not need to reference the package's `DemoDataRunContext` class:

~~~php
class GenerateDemoOrder
{
    public function persist(array $payload, object $context): void
    {
        // Call the real application order creation service.
    }

    public function cleanup(object $context): void
    {
        // Restore pre-existing data changed by persist().
    }
}
~~~

The package validates that a workflow is instantiable and exposes public `persist` and `cleanup` methods. The original interface-based contracts remain supported.

The extra `items` payload is different: it is not a database column on the order header. It is structured input for the application's workflow. Supported payload types are:

| Type | Meaning |
|---|---|
| `string`, `integer`, `number`, `boolean` | Scalar JSON values |
| `date`, `date-time` | Valid date or date-time strings |
| `object` | Named nested properties with optional `required` list |
| `array` | A list of values described by an `items` schema |

Array definitions can use `min_items` and `max_items`. An object requires a `properties` map and can define its required property names. Top-level payload entries are required by default; set `required => false` for an optional entry.

The package converts the factory-owned schema to Gemini's structured response schema and recursively validates the generated payload before persisting anything. Unknown keys, missing required values, wrong value types, and invalid array lengths are rejected.

The schema describes fictitious demo inputs. Never request real credentials, payment data, personal details, or other sensitive values.

## 5. Implement the application workflow

The workflow belongs to the Laravel application, not to this package. Its job is to call the same services, builders, actions, and domain APIs the application uses during normal operation.

~~~php
<?php

declare(strict_types=1);

namespace App\Workflows;

use Aguiar\LaravelAiDemoData\Contracts\DemoDataWorkflow;
use Aguiar\LaravelAiDemoData\Generation\DemoDataRunContext;
use App\Services\OrderCreationService;

class GenerateDemoOrder implements DemoDataWorkflow
{
    public function __construct(
        private readonly OrderCreationService $orders,
    ) {}

    public function persist(array $payload, DemoDataRunContext $context): void
    {
        // Delegate to the real application workflow. Do not duplicate its
        // pricing, combo expansion, stock, or audit rules in this package.
        $this->orders->create([
            'reference' => $payload['reference'],
            'items' => $payload['items'],
        ]);

        // If the application workflow changed pre-existing records, remember
        // the original state before making the change. In a real workflow,
        // capture this immediately before the application's service updates it.
        // $context->remember('inventory_snapshot', [...]);
    }

    public function cleanup(DemoDataRunContext $context): void
    {
        // Restore changes made to records that existed before this demo run.
        // Records created by the workflow are deleted automatically from the
        // run tracker after this method returns.
        // $snapshot = $context->recalled('inventory_snapshot');
    }
}
~~~

The method signature is deliberately small:

- `persist(array $payload, DemoDataRunContext $context)` receives one validated generated payload and the current run context.
- `cleanup(DemoDataRunContext $context)` reverses changes made to pre-existing records.

Laravel's container resolves the workflow, so constructor dependencies can use normal dependency injection.

## 6. Use the run context for tracking and restoration

All Eloquent models created during `persist()` are automatically tracked while the run is active, including records created indirectly by callbacks, observers, and services. The models must use the same database connection as the run.

For rows inserted through a lower-level persistence API, load the exact model and explicitly register it:

~~~php
$createdRow = OrderAudit::query()->findOrFail($insertedId);
$context->track($createdRow);
~~~

Only register rows that were created by the current run. Every model passed to `track()` becomes eligible for deletion during cleanup.

### Remember changes to existing records

The tracker cannot infer how to reverse business updates. Store the original values before the application changes them:

~~~php
$snapshots = $context->recalled('stock_snapshots', []);

$snapshots[(string) $stock->getKey()] = [
    'id' => $stock->getKey(),
    'quantity' => $stock->quantity,
];

$context->remember('stock_snapshots', $snapshots);
~~~

Then restore those values in the workflow's `cleanup()` method:

~~~php
$snapshots = $context->recalled('stock_snapshots', []);

foreach ($snapshots as $snapshot) {
    Stock::query()
        ->whereKey($snapshot['id'])
        ->update(['quantity' => $snapshot['quantity']]);
}
~~~

The context is scoped by the configured model/workflow, so each workflow reads its own remembered values. Store only the minimum values required for restoration; do not put credentials, payment secrets, or unnecessary personal data into run metadata.

### Track custom many-to-many links

If a workflow attaches a pivot association itself, record it after attaching:

~~~php
$order->tags()->attach($tag->getKey());
$context->trackRelation($order, 'tags', $tag);
~~~

The owner must be a model created and tracked by the current run. The related model may be an existing row. Cleanup detaches only that recorded link.

## 7. How cleanup works

When you run:

~~~bash
php artisan demo-data:clear --run=123
~~~

The package:

1. Invokes each workflow's `cleanup()` method in reverse workflow order.
2. Detaches the many-to-many pivot links recorded for the run.
3. Deletes every tracked Eloquent model in reverse creation order.
4. Checks foreign-key references and stops rather than deleting data still referenced elsewhere.
5. Marks the run as cleaned only after all steps succeed.

Workflow cleanup runs inside the same database transaction as the tracked-row deletion. If a workflow cannot restore its previous state or a foreign-key safety check fails, the transaction is rolled back.

## 8. Configure discovery and generation

Run:

~~~bash
php artisan demo-data:discover
~~~

The generated profile automatically includes every discovered model with a usable factory:

- `enabled => true`
- `count => 1`
- A discovered workflow class, when the factory implements `ProvidesDemoDataPayload`

Models without a usable factory are omitted from the active configuration and shown as commented entries with the discovery reason.

Review the counts before generating. Set `enabled => false` or `count => 0` to skip a model without deleting its configuration. Run `php artisan demo-data:validate-profile` before generation.

## 9. Boundaries and safety

The profile configurator now performs a limited static scan of conventional Laravel observer registrations and direct Eloquent model write calls. This helps identify records that are created or updated as side effects, and reports models reached through aggregate hasOne/hasMany relationships, even when the child also has its own Factory. It never invokes those observers or executes the application's services during discovery. This scan is evidence for safer profile selection, not a complete reconstruction of every business workflow.

A factory-backed aggregate child is always excluded from direct generation. It remains owned by the parent aggregate workflow, preventing rows such as movement items from being created twice or without their required parent and business side effects. Dynamic observer registration, custom event/listener chains, queued jobs, and indirect service side effects may not be recognizable statically. Keep those operations in an explicit DemoDataWorkflow. A discovered aggregate child without a Factory is also reported, but the package will not guess how to populate its business-specific fields or associations.

The package intentionally does not:

- Guess which controller, service, or builder should be executed.
- Reflect over every application method and invoke methods by their names.
- Reimplement inventory, pricing, accounting, order, or other domain rules.
- Automatically reverse arbitrary changes made to pre-existing records.

The application workflow must use the real application services and implement explicit restoration for any existing data it changes. Eloquent-created models are tracked automatically only on the run's database connection. Bulk inserts, raw SQL, external APIs, filesystem changes, messages, and other non-Eloquent effects are not automatically tracked or reversible; explicitly handle their cleanup in your workflow.

Test generation and cleanup on a disposable local/testing database first. Keep the package's environment guard enabled and do not use it to seed live production data.


## Automatic execution safety

Before a business method is called, the package re-parses the current application source and verifies that the entry point still matches the saved source fingerprint. It checks the statically visible call chain, constructor dependencies, conventional model observers, and discovered relationship calls. Dynamic/unresolved calls and known external side effects (payments, HTTP clients, mail, notifications, queues, shell/processes, and filesystem writes) fail closed. The package does not ask Gemini to choose an arbitrary class/method at runtime; the entry point must already exist in the validated scenario.

All AI-dependent input payloads are prepared before the database transaction. Independent catalog records are created first. The package then invokes the approved application operations in dependency order. Eloquent-created rows and observer side effects are tracked. Before execution, existing records for models declared as modified are snapshotted (default maximum 5,000 rows per model; configurable with `DEMO_DATA_MAX_SNAPSHOT_ROWS`). Cleanup restores those values through the query builder without replaying observers, then deletes only records created by the demo run. Sensitive fields are excluded from automatic snapshots; attempts to change sensitive fields through Eloquent update events stop the transaction. Unsupported/bulk/external effects require an explicit `DemoDataWorkflow` with its own cleanup.
