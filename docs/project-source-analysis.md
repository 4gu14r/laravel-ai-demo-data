# Project-wide source analysis

The default `demo-data:configure` flow includes a read-only static map of relevant PHP source. It is not limited to Models and Factories, and it does not execute application code.

## Sources inspected

The scanner covers PHP files under:

- `app/`: Models, Controllers, Form Requests, Services, Actions, Policies, Observers, Events, Listeners, Jobs, and other application classes.
- `routes/` and `bootstrap/`: procedural entry points and registration.
- `database/`: migrations, factories, and seeders.
- `tests/`: automated examples of expected behavior.
- `config/`: source structure plus a separate literal-only configuration reader.

Existing model discovery still supplies the actual database schema, Factory fields, casts, Enum values, and Eloquent relationships. Selected Markdown project documentation is gathered separately and included as evidence with stable IDs, allowing the domain interpretation to cite the README or business documentation directly.

## What Gemini receives

The AST scanner builds a symbol and call graph without autoloading consumer classes. A separate collector selects a bounded set of methods and route/bootstrap files, removes comments and free-form string literals, redacts long numeric literals, and labels each excerpt with a stable evidence ID, source layer, relative file path, and line range.

Configuration files are accepted only when they contain one static returned array with literal keys and scalar/array values. Calls such as `env()`, `config()`, closures, object creation, computed keys, and other dynamic expressions cause that file to be skipped. Credential-like configuration keys are removed.

Gemini returns a structured project understanding with a summary, domain identity, business rules, per-model generation guidance, dependencies, and uncertainties. The domain identity describes the industry's domain, application purpose, business model, primary entities, and vocabulary, with a confidence level and evidence IDs. Rules and model guidance must cite evidence IDs; medium/high-confidence domain identities must also cite available evidence. The package verifies those IDs and the referenced model classes before writing the profile. The raw source excerpts are not saved in the profile; only evidence identifiers, relative locations, source hashes, and the validated interpretation are retained.

The validated domain identity and interpretation are provided again to the per-model generation prompts. When a model has a generated belongs-to relationship, the prompt also receives the exact fictitious catalog records generated earlier in the same run. Gemini must return one allowed opaque reference per new record. The package maps that reference to the exact in-memory Eloquent model and writes its foreign key locally; IDs are never invented or supplied by Gemini. Missing or unknown references fail closed instead of selecting a random generated record. This does not replace the Factory/schema/Enum/relationship validators.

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
