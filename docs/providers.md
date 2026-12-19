# AI providers

For setup instructions and a full first-run workflow, see the [Getting Started guide](getting-started.md).

## Faker

Faker is the default provider. It makes no network requests and requires no API key.

~~~dotenv
DEMO_DATA_AI_PROVIDER=faker
DEMO_DATA_FAKER_LOCALE=pt_BR
~~~

Faker produces generic values based on field names and types. It does not understand a complex business domain from natural-language context in the same way an AI model can.

Set `DEMO_DATA_FAKER_SEED` or pass a `seed` option when deterministic output is useful for tests.

## Google Gemini

Gemini uses the Google Generative Language REST API through Laravel's HTTP client. Each consuming application supplies its own key.

~~~dotenv
DEMO_DATA_AI_PROVIDER=gemini
GEMINI_API_KEY=your-own-key
DEMO_DATA_GEMINI_MODEL=your-supported-model
~~~

Create a key at https://aistudio.google.com/apikey and test the connection:

~~~bash
php artisan demo-data:test-connection
~~~

The provider requests schema-constrained JSON. The package parses and validates the returned data again before persistence.

### Error handling

- Authentication errors: verify the key and model access.
- Temporary rate limits: bounded retry with backoff.
- Exhausted quota: returned without an automatic paid fallback or retry loop.
- Timeouts and temporary server errors: bounded retry.
- Malformed or truncated JSON: rejected and never persisted.

The key is sent in the `x-goog-api-key` header. It is not included in package output.

### Cost and quota

A Google Gemini free tier may be available depending on account, project, model, region, and current policy. Quotas and terms can change. Check Google AI Studio before use. The package does not enable billing or silently switch to paid usage.

## Cache

Generated provider payloads use the configured Laravel cache store (file by default). The cache key includes provider, model, model class, prompt, schema, and options.

~~~bash
# Reuse cached payloads (default)
php artisan demo-data:generate

# Request fresh AI output
php artisan demo-data:generate --refresh-ai
~~~

The cache stores generated payloads, not database records or credentials. Set `DEMO_DATA_CACHE=false` to disable it.
