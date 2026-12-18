# Safety, run tracking, and cleanup

## Environment guard

Generation and cleanup are restricted to `local` and `testing` by default.

For a deliberate run in another environment, configure:

~~~dotenv
DEMO_DATA_ALLOW_PRODUCTION=true
~~~

and pass `--force` to the command. This is intended for deliberate staging-like test environments. Do not use the package to seed live production data.

## Run tracking

The package migrations create three tables:

- `demo_data_runs`: profile, provider, environment, status, timestamps, and run metadata.
- `demo_data_run_items`: model class and primary key for every model row created by a run.
- `demo_data_run_relations`: many-to-many pivot links attached by a run.

Apply migrations before generation:

~~~bash
php artisan migrate
~~~

Business records are created through Eloquent factories, so model events, observers, casts, and mutators run. The package does not use raw SQL to insert business records.

## Duplicate protection

After a profile/provider combination completes, the same profile is blocked by default. Use `--new-run` only when another copy is intentional.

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
1. Detaches only pivot links recorded for the selected run.
2. Deletes tracked model rows in reverse creation order.
3. Checks foreign-key references before deleting each row.
4. Stops if a reference remains instead of risking a cascade into unrelated or still-used data.
5. Marks the run as cleaned when the operation completes.

Cleanup uses the exact model IDs recorded by the selected run, not broad filters or generated names. Back up important local databases before testing cleanup.
