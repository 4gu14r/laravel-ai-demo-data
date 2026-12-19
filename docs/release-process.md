# Release process

The repository uses Gitflow:

- `main`: stable releases only.
- `develop`: integration branch.
- `feature/*`: short-lived work branches created from `develop`.

## Pull requests

1. Create a feature branch from `develop`.
2. Link the related Issue in the PR.
3. Run Composer validation, formatting, lint, and tests.
4. Merge into `develop` only after required CI checks pass.
5. The `Cleanup merged feature branches` workflow automatically deletes merged `feature/*` branches after a push to `develop`. Keep `main` and `develop` as the only long-lived branches.

Never merge a feature directly into `main`.

## Stable release checklist

A stable release requires a separate owner decision:

- Review open Issues and PRs.
- Ensure CI passes on the supported PHP/Laravel matrix.
- Update the changelog.
- Verify Composer metadata, documentation, secret handling, and cleanup safeguards.
- Choose a Semantic Versioning number.
- Prepare a release PR from `develop` to `main`.
- Merge only after owner approval.
- Create and push the matching Git tag.
- Submit the package to Packagist and verify installation from the published version.

Feature workflows must not create release tags or submit to Packagist.

## Recommended GitHub settings

- Protect `main` and `develop`.
- Require CI checks to pass before merging.
- Keep the license and security reporting instructions visible.
