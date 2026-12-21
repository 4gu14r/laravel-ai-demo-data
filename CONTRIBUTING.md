# Contributing

Thanks for helping improve Laravel AI Demo Data.

## Local setup

Use a current Composer 2.x release. Check the installed version first:

~~~bash
composer --version
~~~

When Composer was installed as a PHAR, update it to the latest stable 2.x release with:

~~~bash
composer self-update --2
composer --version
~~~

If `self-update` is unavailable because Composer was installed through your operating system's package manager, update it through that same package manager instead.

Clone the repository and install dependencies:

~~~bash
git clone https://github.com/4gu14r/laravel-ai-demo-data.git
cd laravel-ai-demo-data
composer install
~~~

This repository is a Composer library, so its root `composer.lock` is intentionally ignored. A fresh clone resolves development dependencies from `composer.json` when you run `composer install`.

When dependencies change in `composer.json`, an existing local clone can still have an older ignored `composer.lock`. If Composer warns that a required package is missing from the lock file or that the lock is out of date, refresh the local resolution with:

~~~bash
composer update --with-all-dependencies
~~~

This generates or refreshes your local ignored lock file and installs the current dependencies. You do not need to commit `composer.lock` for this library.

The repository enforces LF line endings for text files through `.gitattributes`. Keep the existing `.editorconfig` enabled in your editor so newly created files follow the same convention.

Tests use Orchestra Testbench and SQLite. CI uses mocked HTTP responses and does not require a real Gemini API key.

## Run checks

~~~bash
composer validate --strict
composer format:check
composer test
~~~

Apply formatting locally with:

~~~bash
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
