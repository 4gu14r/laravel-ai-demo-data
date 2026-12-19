# Consumer application integration fixture

This fixture is copied into a fresh Laravel application by
`.github/workflows/consumer-integration.yml`. It verifies the package through
Laravel's public Artisan commands and Eloquent models, rather than booting the
package through Orchestra Testbench.

The workflow installs the package from the checked-out repository using a
Composer path repository, configures Faker, and uses SQLite. No Gemini key,
paid API, or external database is required.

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
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/database.sqlite" php artisan demo-data:install --provider=faker
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/database.sqlite" php artisan migrate --force
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/database.sqlite" php artisan test tests/Feature/PackageConsumerIntegrationTest.php
~~~

The test discovers the fixture models, writes and validates a profile, generates
related records, checks duplicate protection, and verifies that cleanup refuses
to remove a generated category while an untracked product or self-referencing
category still points to it. It then confirms that cleanup removes only the
selected run and preserves pre-existing data and records belonging to another
run.
