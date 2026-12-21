# Consumer application integration fixture

This fixture is copied into a fresh Laravel application by
`.github/workflows/consumer-integration.yml`. It verifies the package through
Laravel's public Artisan commands and Eloquent models, rather than booting the
package through Orchestra Testbench.

The workflow installs the package from the checked-out repository using a
Composer path repository and uses SQLite. Gemini requests are faked in the
integration tests, so no real API key, paid API, or external database is
required.

To reproduce the same validation locally from the package repository root:

~~~bash
composer create-project "laravel/laravel:^12.0" consumer-app --no-interaction --prefer-dist
cd consumer-app
composer config repositories.laravel-ai-demo-data path ../
composer require 4gu14r/laravel-ai-demo-data:@dev --no-interaction --prefer-dist
cd ..

cp -R tests/ConsumerApp/app/. consumer-app/app/
cp -R tests/ConsumerApp/database/. consumer-app/database/
cp -R tests/ConsumerApp/tests/. consumer-app/tests/

cd consumer-app
touch database/database.sqlite
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/database.sqlite" php artisan key:generate --force
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/database.sqlite" GEMINI_API_KEY=consumer-test-key php artisan demo-data:install --no-interaction
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/database.sqlite" php artisan migrate --force
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/database.sqlite" php artisan test tests/Feature/PackageConsumerIntegrationTest.php
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/database.sqlite" php artisan test tests/Feature/SeederLifecycleIntegrationTest.php
~~~

The package consumer test checks model discovery, factory inspection, profile
validation, dry-run generation, Gemini-backed persistence, duplicate
protection, and safe cleanup.

The optional domain workflow integration test explicitly enables DEMO_DATA_DOMAIN_WORKFLOWS and exercises two independent application domains without a package-specific DemoDataWorkflow: a sales-order service creates a factory-free order item and an observer updates a pre-existing inventory balance; a reservation service creates and confirms a reservation while observers write a lifecycle timeline. Both scenarios run through configure, dry-run, persistence, and cleanup. The test also verifies rollback when the second reservation operation throws and confirms that cleanup restores pre-existing inventory values and is safe to repeat.

A separate regression test confirms that the default factory-first path ignores a legacy Controller/FormRequest scenario and persists through Factories instead.

The seeder lifecycle test verifies the complete
`php artisan migrate:fresh --seed` path in a clean Laravel application. It
also verifies that disabling the integration results in no Gemini request and
no generated records.
