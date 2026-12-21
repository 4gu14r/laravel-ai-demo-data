# Installation and configuration

For the first-time workflow, start with the **[existing-app setup guide](first-time-domain-workflow.md)** or the [Getting Started guide](getting-started.md). Both use `php artisan demo-data:configure` to let Gemini prepare the initial profile from the application's existing structure.

To connect Demo Data to Laravel's `migrate:fresh --seed` workflow, follow the **[Laravel database seeding guide](laravel-seeding.md)**.

## Requirements

- PHP 8.2+
- Laravel 12 or 13
- A configured database connection
- Eloquent models with Laravel factories for the models you want to generate
- A Google Gemini API key

## Install from GitHub

The package is currently distributed from GitHub; it is not yet published on Packagist.

Run from the root of your Laravel application:

~~~bash
composer config repositories.laravel-ai-demo-data vcs https://github.com/4gu14r/laravel-ai-demo-data.git
composer require --dev 4gu14r/laravel-ai-demo-data:dev-develop
~~~

The `--dev` flag is recommended because demo-data generation is intended for local/testing development workflows. Laravel automatically discovers the service provider; no manual registration is required.

## Configure Gemini

Run the interactive installer:

~~~bash
php artisan demo-data:install
~~~

Create an API key at [Google AI Studio](https://aistudio.google.com/apikey). The installer asks for the key using a hidden prompt and writes it to the consuming application's `.env`. It does not display the secret.

After installation, test the connection:

~~~bash
php artisan demo-data:test-connection
~~~

Select a model currently supported by your Google project and the `generateContent` method. See Google's [Gemini model list](https://ai.google.dev/gemini-api/docs/models). Model availability and free-tier quotas can change.

For non-interactive setup, configure the following variables in the application's `.env`:

~~~dotenv
GEMINI_API_KEY=your-own-key
DEMO_DATA_GEMINI_MODEL=your-supported-model
~~~

Never commit `.env` or share the API key. If you edit `.env` manually while Laravel configuration is cached, run:

~~~bash
php artisan config:clear
~~~

## Configuration reference

Publish the package configuration only when you want to customise it:

~~~bash
php artisan vendor:publish --tag=demo-data-config
~~~

| Variable | Purpose | Default |
|---|---|---|
| `GEMINI_API_KEY` | Key owned by the consuming application | unset |
| `DEMO_DATA_GEMINI_MODEL` | Gemini model identifier | Package config default |
| `DEMO_DATA_GEMINI_BASE_URL` | Gemini API base URL | Google API |
| `DEMO_DATA_GEMINI_TIMEOUT` | Request timeout in seconds | `60` |
| `DEMO_DATA_BATCH_SIZE` | Records per Gemini request | `10` |
| `DEMO_DATA_MAX_RETRIES` | Retries for temporary errors | `2` |
| `DEMO_DATA_ANALYSIS_MODEL_BATCH_SIZE` | Factory-backed models analyzed in each configuration batch | `4` |
| `DEMO_DATA_ANALYSIS_MAX_RETRIES` | Retries for each bounded configuration-analysis request (0–5) | `1` |
| `DEMO_DATA_RETRY_DELAY_MS` | Initial retry delay | `250` |
| `DEMO_DATA_AGGREGATE_BALANCE_RETRIES` | Correction attempts for aggregate scenarios rejected by the per-product inventory-balance validator (maximum `3`) | `1` |
| `DEMO_DATA_MAX_RETRY_DELAY_MS` | Maximum retry delay | `2000` |
| `DEMO_DATA_CACHE` | Cache generated Gemini payloads | `true` |
| `DEMO_DATA_CACHE_STORE` | Laravel cache store | `file` |
| `DEMO_DATA_CACHE_TTL` | Cache lifetime in seconds | `86400` |
| `DEMO_DATA_MODEL_PATH` | Model scan directory | `app/Models` |
| `DEMO_DATA_MODEL_NAMESPACE` | Model namespace | `App\\Models` |
| `DEMO_DATA_MAX_EVIDENCE_METHODS` | Maximum sanitized app methods included in one analysis request | `32` |
| `DEMO_DATA_MAX_METHOD_CHARS` | Maximum excerpt characters per method | `2400` |
| `DEMO_DATA_MAX_TOTAL_EVIDENCE_CHARS` | Maximum total sanitized source-evidence characters sent during normal profile analysis | `36000` |
| `DEMO_DATA_DOMAIN_WORKFLOWS` | Enable optional planning and execution of verified application operations; read-only source analysis is always enabled | `false` |
| `DEMO_DATA_PROFILE_PATH` | Default profile path | `config/demo-data-profile.php` |
| `DEMO_DATA_SEEDING_ENABLED` | Allow the package seeder to generate data when called from `DatabaseSeeder` | `false` |
| `DEMO_DATA_ALLOW_PRODUCTION` | Explicitly allow non-local execution | `false` |

Gemini profile configuration is split into a project-understanding request, bounded model-decision batches, and relationship batches that run only after all model enablement decisions are known. The default model batch size is four. `DEMO_DATA_ANALYSIS_MAX_RETRIES` applies to these configuration-analysis requests; `DEMO_DATA_MAX_RETRIES` continues to control generation requests. A successful `demo-data:test-connection` confirms only that a small request works; it does not guarantee that Gemini is currently available for larger project analysis. When Google reports HTTP 503 due to high demand, the package now uses smaller stages and bounded retries, but temporary provider capacity remains outside the package's control.

Gemini free-tier availability and quotas depend on Google's current account eligibility, model access, region, and policies. Usage is not unlimited. This package does not enable billing or silently switch to paid usage.
