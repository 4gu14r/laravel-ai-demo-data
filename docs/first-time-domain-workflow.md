# First-time walkthrough: from a Laravel app to your first aggregate

This guide is for someone who has **never installed Laravel AI Demo Data before**. It starts inside a normal Laravel application and walks through installation, Gemini configuration, migrations, factories, an application workflow, discovery, generation, and cleanup.

You do not need to clone this package repository or make changes to its source code. All commands in this guide are run from the **root directory of the Laravel application that will receive the generated data**.

If the package is already installed and configured, you can use the shorter [domain workflows reference](domain-workflows.md) instead.

## What you will build

The example uses a small order domain:

- \`Order\` is the aggregate root.
- \`OrderItem\` is a child record.
- \`OrderFactory\` describes the attributes and the structured list of items Gemini must generate.
- \`GenerateDemoOrder\` adapts the generated payload to an application service.
- \`OrderCreationService\` represents the same service your application can call from its normal user-facing flow.

The package will **not** insert order items by guessing table relationships. It will pass the Factory-declared payload to your explicit workflow, and that workflow will call the application's service.

The example is intentionally small. In an existing application, use the real service, action, builder, or domain API that already implements your business rules. Do not create a second copy of those rules just for demo data.

## Before starting

You need:

- An existing Laravel 12 or Laravel 13 application.
- PHP 8.2 or newer and Composer.
- A database connection configured for that application.
- A Google Gemini API key.
- At least one Eloquent model with a Laravel factory for every model you intend the package to generate directly.

Use a local or disposable testing database. Do not test generation or cleanup against production or a database containing important information.

Open a terminal and enter your Laravel application's directory:

~~~bash
cd /path/to/your-laravel-app
~~~

Replace the example path with the actual path on your machine. The commands below assume that this directory contains \`artisan\`, \`composer.json\`, and the \`app/\` folder.

Check the application and PHP versions:

~~~bash
php -v
php artisan --version
composer --version
~~~

Confirm the target database in the application's \`.env\` file before continuing. Do not overwrite an existing database configuration just to match this tutorial.

## Step 1. Install the package in your Laravel application

Run these commands from the Laravel application root:

~~~bash
composer config repositories.laravel-ai-demo-data vcs https://github.com/4gu14r/laravel-ai-demo-data.git
composer require --dev 4gu14r/laravel-ai-demo-data:dev-develop
~~~

What these commands do:

1. Register the package's GitHub repository as a Composer VCS repository.
2. Install the package from its \`develop\` branch as a development dependency.
3. Allow Laravel's package auto-discovery to register the service provider.

You do not need to clone \`laravel-ai-demo-data\` separately, edit its files, or manually register its service provider in your application.

Confirm that Artisan sees the package commands:

~~~bash
php artisan list --raw | grep '^demo-data:'
~~~

You should see commands such as \`demo-data:install\`, \`demo-data:discover\`, \`demo-data:validate-profile\`, and \`demo-data:generate\`.

## Step 2. Configure Gemini

Run the package installer:

~~~bash
php artisan demo-data:install
~~~

When prompted, enter your own Gemini API key. The installer stores it in the Laravel application's \`.env\` file. Do not paste the key into source code, commit it, or share it in an issue.

Create or manage your key in [Google AI Studio](https://aistudio.google.com/apikey). The selected Gemini model must be available to your Google project and support the API operation used by the package. Model availability, free-tier eligibility, and quotas are controlled by Google and can change.

Test the connection:

~~~bash
php artisan demo-data:test-connection
~~~

Continue only after the command confirms that the connection succeeded. This test contacts Google's API.

## Step 3. Create the example domain tables

Skip this step for models and tables that already exist in your own application. The example below is only needed to follow the order tutorial in a fresh Laravel application.

Create the aggregate root and its migration and factory:

~~~bash
php artisan make:model Order -mf
~~~

Create the child model and its migration:

~~~bash
php artisan make:model OrderItem -m
~~~

The \`OrderItem\` model intentionally has no factory in this example. It will be created by the application's order service when the workflow runs.

### 3.1 Define the orders table

Open the new migration in \`database/migrations/\` whose name ends with \`create_orders_table.php\`. Use this schema:

~~~php
Schema::create('orders', function (Blueprint $table): void {
    $table->id();
    $table->string('reference')->unique();
    $table->string('status')->default('draft');
    $table->timestamps();
});
~~~

### 3.2 Define the order items table

Open the migration whose name ends with \`create_order_items_table.php\`. Use this schema:

~~~php
Schema::create('order_items', function (Blueprint $table): void {
    $table->id();
    $table->foreignId('order_id')->constrained()->cascadeOnDelete();
    $table->string('sku');
    $table->unsignedInteger('quantity');
    $table->decimal('unit_price', 10, 2);
    $table->timestamps();
});
~~~

The foreign key makes each item belong to an order. The database schema is important because the package uses it when inspecting Factory attributes and validating relationships.

## Step 4. Define the Eloquent models

Open \`app/Models/Order.php\` and make sure it contains the relationship:

~~~php
<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    use HasFactory;

    protected $fillable = [
        'reference',
        'status',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }
}
~~~

Open \`app/Models/OrderItem.php\`:

~~~php
<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    protected $fillable = [
        'order_id',
        'sku',
        'quantity',
        'unit_price',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
~~~

If your application already has these models, keep its current casts, relationships, observers, and other model behavior. Add only what is missing.

## Step 5. Make the Factory declare what Gemini should generate

Open \`database/factories/OrderFactory.php\`, created in Step 3. Replace its contents with:

~~~php
<?php

declare(strict_types=1);

namespace Database\Factories;

use Aguiar\\LaravelAiDemoData\\Contracts\\ProvidesDemoDataPayload;
use App\\Models\\Order;
use App\\Workflows\\GenerateDemoOrder;
use Illuminate\\Database\\Eloquent\\Factories\\Factory;

class OrderFactory extends Factory implements ProvidesDemoDataPayload
{
    protected $model = Order::class;

    public function definition(): array
    {
        return [
            'reference' => fake()->unique()->bothify('ORD-####'),
            'status' => 'draft',
        ];
    }

    public function demoDataPayloadSchema(): array
    {
        return [
            'items' => [
                'type' => 'array',
                'description' => 'The order lines that must be created by the application order service.',
                'min_items' => 1,
                'max_items' => 5,
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'sku' => [
                            'type' => 'string',
                            'description' => 'A fictitious product SKU.',
                        ],
                        'quantity' => [
                            'type' => 'integer',
                            'description' => 'A positive order quantity.',
                        ],
                        'unit_price' => [
                            'type' => 'number',
                            'description' => 'A fictitious unit price in Brazilian reais.',
                        ],
                    ],
                    'required' => ['sku', 'quantity', 'unit_price'],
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

There are two different kinds of information here:

**Real model attributes in \`definition()\`:**

- \`reference\` is an actual column on the \`orders\` table.
- \`status\` is an actual column on the \`orders\` table.

The package inspects those attributes and the database schema. The Faker sample values are not sent to Gemini as the values to copy.

**Structured workflow input in \`demoDataPayloadSchema()\`:**

- \`items\` is not a column on the \`orders\` table.
- It is an array of objects containing \`sku\`, \`quantity\`, and \`unit_price\`.
- It tells Gemini what information the application's order workflow needs.

The Factory also identifies the workflow class through \`demoDataWorkflow()\`. You do not need to write those nested fields in the generated profile.

## Step 6. Create or connect the application's real service

In an existing application, use the service or builder that already creates an order and its items. The service should own the rules for validating quantities, calculating totals, expanding combos, recording audit data, and changing stock.

For this standalone tutorial, create a small example service at \`app/Services/OrderCreationService.php\`:

~~~php
<?php

declare(strict_types=1);

namespace App\\Services;

use App\\Models\\Order;
use Illuminate\\Support\\Facades\\DB;
use InvalidArgumentException;

class OrderCreationService
{
    /**
     * @param array<int, array{sku: string, quantity: int, unit_price: int|float}> $items
     */
    public function create(string $reference, array $items): Order
    {
        return DB::transaction(function () use ($reference, $items): Order {
            $order = Order::query()->create([
                'reference' => $reference,
                'status' => 'draft',
            ]);

            foreach ($items as $item) {
                if ($item['quantity'] <= 0 || $item['unit_price'] < 0) {
                    throw new InvalidArgumentException('Order item quantity and price are invalid.');
                }

                $order->items()->create([
                    'sku' => $item['sku'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                ]);
            }

            return $order->load('items');
        });
    }
}
~~~

This is an illustrative application service, not a service supplied by the package. In a real project, replace this example with the service that already implements your business process. Do not copy simplified business rules into the package or create a parallel demo-only implementation when the application already has a correct domain workflow.

## Step 7. Connect the Factory payload to that service

Create \`app/Workflows/GenerateDemoOrder.php\`:

~~~php
<?php

declare(strict_types=1);

namespace App\\Workflows;

use Aguiar\\LaravelAiDemoData\\Contracts\\DemoDataWorkflow;
use Aguiar\\LaravelAiDemoData\\Generation\\DemoDataRunContext;
use App\\Services\\OrderCreationService;

class GenerateDemoOrder implements DemoDataWorkflow
{
    public function __construct(
        private readonly OrderCreationService $orders,
    ) {}

    public function persist(array $payload, DemoDataRunContext $context): void
    {
        $this->orders->create(
            $payload['reference'],
            $payload['items'],
        );
    }

    public function cleanup(DemoDataRunContext $context): void
    {
        // This example creates only new order and order-item rows.
        // The package automatically tracks and removes those Eloquent models.
        //
        // If your real service changes existing stock or other existing rows,
        // save the minimum original values with $context->remember() before
        // those changes, then restore them here.
    }
}
~~~

The two methods have different responsibilities:

- \`persist()\` receives one payload already generated and validated by the package. It calls the application's real service.
- \`cleanup()\` restores changes to records that existed before the run, if the service made any.

Laravel's service container resolves \`OrderCreationService\` automatically. You do not need to manually instantiate it.

In this example, the service creates both \`Order\` and \`OrderItem\` through Eloquent. The package tracks both models while the run is active, even though \`OrderItem\` has no Factory and does not appear as an active profile entry.

If your business service updates pre-existing records, cleanup must reverse those updates explicitly. See the [tracking and restoration section](domain-workflows.md#5-use-the-run-context-for-tracking-and-restoration) for the snapshot pattern.

## Step 8. Run migrations and discover the application

Apply the application tables and the package's run-tracking tables:

~~~bash
php artisan migrate
~~~

Do not run \`migrate:fresh\` unless the selected database is disposable and you intentionally want to delete all its tables and data.

Now run discovery:

~~~bash
php artisan demo-data:discover
~~~

The package creates:

~~~text
config/demo-data-profile.php
~~~

The discovery command:

1. Finds Eloquent models and existing database tables.
2. Inspects each model's Laravel Factory.
3. Enables models that have a usable Factory, initially with \`count => 1\`.
4. Shows models without a usable Factory as commented entries, including the reason.
5. Detects the workflow declared by a Factory implementing \`ProvidesDemoDataPayload\`.

Discovery does not generate demo records and does not expand nested factories to persist related data.

## Step 9. Review the generated profile

Open \`config/demo-data-profile.php\`.

For this tutorial, the active Order configuration should include the discovered workflow. It will be equivalent to:

~~~php
App\\Models\\Order::class => [
    'enabled' => true,
    'count' => 1,
    'context' => '',
    'fixed' => [],
    'field_instructions' => [],
    'exclude' => ['status'],
    'factory_states' => [],
    'relationships' => [],
    'workflow' => App\\Workflows\\GenerateDemoOrder::class,
    // Additional discovery metadata may also be present.
],
~~~

The \`status\` attribute is excluded from Gemini input so the application service can apply its normal draft default. The \`reference\` attribute and the structured \`items\` payload are generated from the Factory declaration.

Discovery may also find Laravel's default \`User\` model or other factory-backed models in your application. They are enabled with one record by default. Set \`enabled => false\` for Models that you do not want to generate during this run.

The \`OrderItem\` model has no Factory in this example, so it remains outside the active \`models\` configuration. That is expected: the Order workflow creates its rows and the package tracks them automatically.

**Do not replace the whole profile with the small example above.** Edit the generated file, preserve the other settings, and disable unrelated models.

## Step 10. Validate before asking Gemini to generate data

Run:

~~~bash
php artisan demo-data:validate-profile
~~~

This verifies the active Models, their tables, their Factories, and the workflow contract. It does not call Gemini and does not create application records.

Next, run a dry-run:

~~~bash
php artisan demo-data:generate --dry-run
~~~

The dry-run asks Gemini for the values and validates the structured response without persisting the business records. It still sends an API request and can use Gemini quota.

Review the generated values. Confirm that:

- The order reference is fictitious.
- The \`items\` value is an array.
- Each item has a string SKU, positive integer quantity, and numeric price.
- No real customer, payment, credential, or personal data is requested.

If the values or schema are wrong, fix the Factory declaration or the application context and run validation and dry-run again.

## Step 11. Generate the first aggregate

When the preview is correct, run:

~~~bash
php artisan demo-data:generate
~~~

The package performs the following steps:

1. Reads the Order Factory definition and its structured payload schema.
2. Asks Gemini to generate the order reference and nested item data.
3. Validates the response against the Factory-declared schema.
4. Resolves \`GenerateDemoOrder\` from Laravel's container.
5. Calls \`OrderCreationService\` with the generated payload.
6. Tracks Eloquent Models created by the service.
7. Saves the run and its tracked Model identifiers.

The workflow path delegates persistence to the application service. The package does not directly insert the order-item array as columns on the Order model.

## Step 12. Check the generated data

List the runs:

~~~bash
php artisan demo-data:runs
~~~

Use Laravel Tinker to inspect the generated order and its items:

~~~bash
php artisan tinker
~~~

Inside Tinker:

~~~php
$order = App\\Models\\Order::with('items')->latest('id')->first();

$order?->toArray();
~~~

The order and its item rows should be present in the database. The run history should contain both Eloquent models because both were created during the active workflow.

## Step 13. Clean up the test run

Use the run ID printed by the generation command or shown by \`demo-data:runs\`:

~~~bash
php artisan demo-data:clear --run=1
~~~

Replace \`1\` with the actual run ID from your application.

For the tutorial example, cleanup removes the order and its child items. The package deletes tracked records in reverse creation order and checks foreign-key references before deleting them.

In a real application, the Workflow's \`cleanup()\` method must first restore pre-existing records changed by the business process—for example, stock quantities or counters. If the Workflow cannot safely restore its changes, cleanup should stop rather than leave the application in an inconsistent state.

## What to do in an existing application

You do not need to recreate the example's \`Order\`, \`OrderItem\`, or service classes if your application already has equivalent functionality.

Use this mapping:

| Tutorial example | Use in your own application |
|---|---|
| \`OrderFactory\` | The Factory for the aggregate root you want the AI to describe |
| \`demoDataPayloadSchema()\` | The structured input required by your real business operation |
| \`GenerateDemoOrder\` | A thin adapter implementing \`DemoDataWorkflow\` |
| \`OrderCreationService\` | Your existing service, action, builder, or domain workflow |
| \`OrderItem\` | Any child records created by your business operation |

Keep business rules in the application. The package is responsible for generating and validating fictitious input, dispatching the explicit workflow, tracking Eloquent-created records, and coordinating safe cleanup.

## Troubleshooting

**The \`demo-data\` Artisan commands do not appear**

Run Composer installation again and check that the package is present in \`composer show 4gu14r/laravel-ai-demo-data\`. Confirm that you installed it in the Laravel application directory, not in a different repository.

**Discovery does not find my Model**

By default, discovery scans \`app/Models\`. Confirm that the Model file is in the scanned directory, the class is an Eloquent Model, and its migration has already been run.

**Discovery says the Factory is unavailable**

Confirm that the Model uses \`HasFactory\` and that the Factory follows Laravel's expected namespace and naming convention, or that the Model exposes a compatible \`factory()\` method.

**The workflow is not detected**

Check that the Factory implements \`ProvidesDemoDataPayload\`, that \`demoDataWorkflow()\` returns the correct class name, and that the Workflow implements \`DemoDataWorkflow\`.

**The generated payload is rejected**

Compare every payload key and type with \`demoDataPayloadSchema()\`. Object properties, required keys, array item types, and array length constraints must match the response.

**Cleanup cannot remove the generated records**

Check the foreign-key reference reported by the command. Do not manually delete unrelated rows just to force cleanup. If the workflow modified pre-existing records, ensure that its \`cleanup()\` method restores them before tracked records are removed.

## Further reading

- [Getting started: package installation and basic generation](getting-started.md)
- [Application domain workflows and aggregate generation](domain-workflows.md)
- [Factory-driven profiles and relationships](profiles.md)
- [Run history, safety, and cleanup](safety-and-cleanup.md)
- [Laravel database seeding](laravel-seeding.md)

Never share your Gemini API key, database credentials, real customer data, or production database dumps when asking for help.
