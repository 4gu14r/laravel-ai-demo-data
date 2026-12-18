# Contributing

Thanks for helping improve Laravel AI Demo Data.

## Local setup

~~~bash
git clone https://github.com/4gu14r/laravel-ai-demo-data.git
cd laravel-ai-demo-data
composer install
~~~

The package tests use Orchestra Testbench and SQLite. CI uses mocked HTTP responses and does not require a real Gemini API key.

## Run checks

~~~bash
composer validate --strict
composer format:check
composer lint
composer test
~~~

To apply formatting locally:

~~~bash
composer format
~~~

## Pull requests

- Create feature branches from `develop`.
- Keep pull requests focused and link the relevant Issue.
- Add tests for new behavior and bug fixes.
- Never commit API keys, `.env` files, real personal data, or database exports.
- Do not merge feature work directly into `main`.
- Wait for GitHub Actions checks to pass before merging to `develop`.
- Delete the feature branch after a successful merge.
