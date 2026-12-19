# Safety, run tracking, and cleanup

For the complete generation workflow, see the [Getting Started guide](getting-started.md).

## Environment guard

Generation and cleanup are restricted to `local` and `testing` by default.

For a deliberate run in another environment, configure:

~~~dotenv
DEMO_DATA_ALLOW_PRODUCTION=true
~~~

and pass `--force` to the command. This is intended for deliberate staging-like test environments. Do not use the package to seed live production data.

## Run tracking

The package migrations create three tables:

- `demo_data_runs`: profile, generation engine (Gemini), environment, status, timestamps, and run metadata.
- `demo_data_run_items`: model class and primary key for every model row created by a run.
- `demo_data_run_relations`: many-to-many pivot links attached by a run.

Apply migrations before generation:

~~~bash
php artisan migrate
~~~

Business records are persisted through each model's Laravel factory using `Factory::create()`. Generated provider values override matching factory defaults; fields not enabled in the profile continue to use the factory definition. The complete factory lifecycle runs, including `afterMaking` and `afterCreating`, as well as Eloquent model events, observers, casts, and mutators.

While a generation transaction is active, the package listens for Eloquent `created` events and records models created by profile factories, nested factories, `afterCreating` callbacks, observers, and application workflows. Automatically tracked models must use the same database connection as the run. The run context can also explicitly register a workflow-created Eloquent model with `track()` or a custom many-to-many association with `trackRelation()`. Only register records created by that run: every tracked row is eligible for deletion during cleanup. Bulk inserts, raw SQL, external APIs, filesystem writes, and other non-Eloquent effects are not automatically tracked.

## Duplicate protection

After a profile completes, the same profile is blocked by default. Use `--new-run` only when another copy is intentional.

## Cleanup

List runs:

~~~bash
php artisan demo-data:runs
~~~

Clean one selected completed run:

~~~bash
php artisan demo-data:clear --run=123
~~~

Cleanup:
1. Invokes each configured workflow's `cleanup()` method in reverse workflow order so the application can restore pre-existing records.
2. Detaches only pivot links recorded for the selected run.
3. Deletes tracked model rows in reverse creation order.
4. Checks foreign-key references before deleting each row.
5. Stops if a reference remains instead of risking a cascade into unrelated or still-used data.
6. Marks the run as cleaned only when the operation completes.

Cleanup uses the exact model IDs recorded by the selected run, not broad filters or generated names. A workflow must explicitly restore any existing rows it changes by storing snapshots with `DemoDataRunContext::remember()` and restoring them in `cleanup()`. All workflow cleanup runs in the same transaction as tracked-row deletion. See [Application domain workflows and aggregate generation](domain-workflows.md) for examples. Back up important local databases before testing cleanup.
