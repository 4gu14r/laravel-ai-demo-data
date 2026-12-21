# Gemini generation

For setup instructions and a complete first-run workflow, see the [Getting Started guide](getting-started.md).

Google Gemini is the package's only value-generation engine. Each consuming Laravel application supplies its own API key. Laravel factories remain the source of model attribute structure and the final model-creation lifecycle; Gemini interprets that structure and generates the values.

## Configure Gemini

~~~dotenv
GEMINI_API_KEY=your-own-key
DEMO_DATA_GEMINI_MODEL=your-supported-model
~~~

Create a key at https://aistudio.google.com/apikey and test the connection:

~~~bash
php artisan demo-data:test-connection
~~~

The package uses Google's Generative Language REST API through Laravel's HTTP client. It requests schema-constrained JSON, then parses and validates the response again before persistence.

## How the model understands factory attributes

The package inspects each configured model's Laravel factory `definition()` and matches scalar attribute names to database columns. It supplies Gemini with:

- The Eloquent model and factory class names.
- Eligible factory attribute names.
- Database column types and PHP types of the factory defaults.
- Model-level or project-level context.
- Optional per-field instructions.

Gemini infers the business meaning of attributes from this information. Developers normally do not need to manually list every field, assign types, or write descriptions.

Factory default values are inspected only for their PHP type; actual sample values are not sent to Gemini. Gemini's validated values are passed to `Factory::create()` as overrides. Attributes excluded from AI generation continue to use the application's normal factory defaults, including any nested factories.

## Error handling

- Authentication errors: verify the key and model access.
- Temporary rate limits: bounded retry with backoff.
- Exhausted quota: returned without an automatic paid fallback or retry loop.
- Timeouts and temporary server errors: bounded retry with exponential backoff and jitter. A valid `Retry-After` response header takes precedence, within the configured maximum delay.
- HTTP 503 means the Gemini service is temporarily unavailable or overloaded; it is not, by itself, evidence of an invalid API key or exhausted quota. The final error includes Google's sanitized reason (when provided) and the number of attempts. A successful `demo-data:test-connection` is only a small request check; it does not guarantee that a larger project-analysis request will be accepted.
- Malformed or truncated JSON: rejected and never persisted.
- Missing or unusable model factories: reported during profile validation.

The key is sent in the `x-goog-api-key` header. It is not included in package output.

## Cost and quota

A Google Gemini free tier may be available depending on account, project, model, region, and current policy. Quotas and terms can change. Check Google AI Studio before use. The package does not enable billing or silently switch to paid usage.

## Cache

Generated Gemini payloads use the configured Laravel cache store (file by default). The cache key includes model, prompt, schema, factory metadata, and options.

~~~bash
# Reuse cached Gemini output (default)
php artisan demo-data:generate

# Request fresh AI output
php artisan demo-data:generate --refresh-ai
~~~

The cache stores generated payloads, not database records or credentials. Set `DEMO_DATA_CACHE=false` to disable it.
