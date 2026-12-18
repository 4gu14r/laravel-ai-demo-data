# Installation and configuration

## Requirements

- PHP 8.2+
- Laravel 11, 12, or 13
- A configured database connection
- Eloquent models autoloaded by Composer

## Install from GitHub

The package is currently distributed from GitHub and is not yet published on Packagist.

~~~bash
composer config repositories.laravel-ai-demo-data vcs https://github.com/4gu14r/laravel-ai-demo-data.git
composer require 4gu14r/laravel-ai-demo-data:dev-develop
~~~

Composer auto-discovers the service provider.

## Configure

Run the interactive installer:

~~~bash
php artisan demo-data:install
~~~

Choose `gemini` to use your own Google Gemini API key, or `faker` to generate values without an AI service.

Create a Gemini key at https://aistudio.google.com/apikey. The installer accepts it through a hidden prompt and writes it to the host application's `.env` as `GEMINI_API_KEY`. Never commit this file.

Non-interactive setup must configure the key first:

~~~dotenv
DEMO_DATA_AI_PROVIDER=gemini
GEMINI_API_KEY=your-own-key
DEMO_DATA_GEMINI_MODEL=your-supported-model
~~~

Then run:

~~~bash
php artisan demo-data:install --provider=gemini
php artisan demo-data:test-connection
~~~

Faker does not require an API key:

~~~bash
php artisan demo-data:install --provider=faker
~~~

## Configuration reference

Publish the configuration only when you want to customise it:

~~~bash
php artisan vendor:publish --tag=demo-data-config
~~~

| Variable | Purpose | Default |
|---|---|---|
| `DEMO_DATA_AI_PROVIDER` | `gemini` or `faker` | `faker` |
| `GEMINI_API_KEY` | Key owned by the consuming application | unset |
| `DEMO_DATA_GEMINI_MODEL` | Gemini model identifier | Package config default |
| `DEMO_DATA_GEMINI_BASE_URL` | Gemini API base URL | Google API |
| `DEMO_DATA_GEMINI_TIMEOUT` | Request timeout in seconds | `60` |
| `DEMO_DATA_FAKER_LOCALE` | Faker locale | `pt_BR` |
| `DEMO_DATA_FAKER_SEED` | Optional deterministic seed | unset |
| `DEMO_DATA_BATCH_SIZE` | Records per batch | `10` |
| `DEMO_DATA_MAX_RETRIES` | Retries for temporary errors | `2` |
| `DEMO_DATA_RETRY_DELAY_MS` | Initial retry delay | `250` |
| `DEMO_DATA_MAX_RETRY_DELAY_MS` | Maximum retry delay | `2000` |
| `DEMO_DATA_CACHE` | Cache generated provider payloads | `true` |
| `DEMO_DATA_CACHE_STORE` | Laravel cache store | `file` |
| `DEMO_DATA_CACHE_TTL` | Cache lifetime in seconds | `86400` |
| `DEMO_DATA_MODEL_PATH` | Model scan directory | `app/Models` |
| `DEMO_DATA_MODEL_NAMESPACE` | Model namespace | `App\\Models` |
| `DEMO_DATA_PROFILE_PATH` | Default profile path | `config/demo-data-profile.php` |
| `DEMO_DATA_ALLOW_PRODUCTION` | Explicitly allow non-local execution | `false` |

Gemini free-tier availability and quotas depend on Google's current account eligibility, model access, region, and policies. It is not unlimited and can change. This package does not enable billing.
