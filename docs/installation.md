# Installation and configuration

For the complete first-time workflow, including model discovery, profile setup, preview, generation, and cleanup, start with the **[Getting Started guide](getting-started.md)**.

## Requirements

- PHP 8.2+
- Laravel 12 or 13
- A configured database connection
- Eloquent models with Laravel factories for the models you want to generate

## Install from GitHub

The package is currently distributed from GitHub; it is not yet published on Packagist.

Run from the root of your Laravel application:

~~~bash
composer config repositories.laravel-ai-demo-data vcs https://github.com/4gu14r/laravel-ai-demo-data.git
composer require --dev 4gu14r/laravel-ai-demo-data:dev-develop
~~~

The `--dev` flag is recommended because demo-data generation is intended for local/testing development workflows. Laravel automatically discovers the service provider; no manual registration is required.

## Configure the provider

Run the interactive installer:

~~~bash
php artisan demo-data:install
~~~

Choose one of:

- `gemini`: uses your own Google Gemini API key to generate domain-aware values.
- `faker`: generates local, generic values without an API key or network requests.

For Gemini, create a key at [Google AI Studio](https://aistudio.google.com/apikey). The interactive installer asks for the key using a hidden prompt and writes it to the consuming application's `.env`. It does not display the secret.

After choosing Gemini, test the connection:

~~~bash
php artisan demo-data:test-connection
~~~

Select a model currently supported by your Google project and the `generateContent` method. See Google's [Gemini model list](https://ai.google.dev/gemini-api/docs/models). Model availability and free-tier quotas can change.

For non-interactive setup, configure the following variables in the application's `.env` before running `demo-data:install --provider=gemini`:

~~~dotenv
DEMO_DATA_AI_PROVIDER=gemini
GEMINI_API_KEY=your-own-key
DEMO_DATA_GEMINI_MODEL=your-supported-model
~~~

Never commit `.env` or share the API key. If you edit `.env` manually while Laravel configuration is cached, run:

~~~bash
php artisan config:clear
~~~

Faker setup does not need any key:

~~~bash
php artisan demo-data:install --provider=faker
~~~

## Configuration reference

Publish the package configuration only when you want to customise it:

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
| `DEMO_DATA_BATCH_SIZE` | Records per provider request | `10` |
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

Gemini free-tier availability and quotas depend on Google's current account eligibility, model access, region, and policies. Usage is not unlimited. This package does not enable billing or silently switch to paid usage.
