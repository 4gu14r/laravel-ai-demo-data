# Project-wide source analysis

The default `demo-data:configure` flow includes a read-only static map of relevant PHP source. It is not limited to Models and Factories, and it does not execute application code.

## Sources inspected

The scanner covers PHP files under:

- `app/`: Models, Controllers, Form Requests, Services, Actions, Policies, Observers, Events, Listeners, Jobs, and other application classes.
- `routes/` and `bootstrap/`: procedural entry points and registration.
- `database/`: migrations, factories, and seeders.
- `tests/`: automated examples of expected behavior.
- `config/`: source structure plus a separate literal-only configuration reader.

Existing model discovery still supplies the actual database schema, Factory fields, casts, Enum values, and Eloquent relationships. Markdown project documentation is gathered separately.

## What Gemini receives

The AST scanner builds a symbol and call graph without autoloading consumer classes. A separate collector selects a bounded set of methods and route/bootstrap files, removes comments and free-form string literals, redacts long numeric literals, and labels each excerpt with a stable evidence ID, source layer, relative file path, and line range.

Configuration files are accepted only when they contain one static returned array with literal keys and scalar/array values. Calls such as `env()`, `config()`, closures, object creation, computed keys, and other dynamic expressions cause that file to be skipped. Credential-like configuration keys are removed.

Gemini returns a structured project understanding with a summary, business rules, per-model generation guidance, dependencies, and uncertainties. Every rule or model-guidance item must cite evidence IDs. The package verifies those IDs and the referenced model classes before writing the profile. The raw source excerpts are not saved in the profile; only evidence identifiers, relative locations, source hashes, and the validated interpretation are retained.

The validated interpretation is provided again to the per-model generation prompts so the generation step can use the discovered business context. This does not replace the Factory/schema/Enum/relationship validators.

## Safety and limits

The scanner:

- reads only explicit project source directories; it never walks `vendor/`, `storage/`, `.env`, or database records;
- does not include, evaluate, autoload, instantiate, or execute consumer PHP during source discovery;
- skips symlinks and invalid/unreadable files;
- is capped at 2,500 PHP files, 512 KB per file, 30 MB total source bytes, and 12 seconds for AST discovery;
- caps evidence collection at 15,000 scanned methods or 8 seconds, then uses the configured Gemini evidence limits (32 excerpts, 2,400 characters per excerpt, 36,000 total characters by default);
- redacts free-form strings, comments, and long numeric literals before code evidence is sent.

Static analysis cannot guarantee understanding of arbitrary dynamic PHP, reflection, dynamically assembled class names, runtime-generated queries, or external side effects. Gemini's natural-language business-rule interpretation is evidence-referenced guidance, not executable proof. Unknown or ambiguous behavior must remain an uncertainty. The package must never claim such a rule is enforced unless a deterministic validator actually verifies it.

The `DEMO_DATA_DOMAIN_WORKFLOWS=true` option is separate: it enables the advanced verified operation-planning/execution path. Static source analysis is enabled regardless of that option; ordinary generation remains Factory-first and does not invoke application operations.
