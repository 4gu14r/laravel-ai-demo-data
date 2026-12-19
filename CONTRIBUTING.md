# Contributing

Thanks for helping improve Laravel AI Demo Data.

## Local setup

~~~bash
git clone https://github.com/4gu14r/laravel-ai-demo-data.git
cd laravel-ai-demo-data
composer install
~~~

Tests use Orchestra Testbench and SQLite. CI uses mocked HTTP responses and does not require a real Gemini API key.

## Run checks

~~~
composer validate --strict
composer format:check
composer test
~~~

Apply formatting locally with:

~~~
composer format
~~~

## Pull requests

- Create feature branches from `develop`.
- Keep pull requests focused and link the relevant Issue.
- Add tests for new behavior and bug fixes.
- Never commit API keys, `.env` files, real personal data, or database exports.
- Do not merge feature work directly into `main`.
- Wait for GitHub Actions to pass before merging into `develop`.
- The cleanup workflow deletes merged `feature/*` branches after the merge push; maintain only `main` and `develop` as long-lived branches.
