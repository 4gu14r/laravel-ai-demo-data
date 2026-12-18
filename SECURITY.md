# Security policy

## Supported versions

Security fixes are applied to the current development line. Before a stable 1.0 release, no long-term support promise is made.

## Reporting a vulnerability

Do not publish API keys, exploit details, or sensitive application data in public Issues.

Use GitHub's private vulnerability reporting feature for this repository when available. If it is unavailable, contact the repository maintainer through a private GitHub channel and include:
- affected package version or commit;
- affected component;
- minimal reproduction steps;
- potential impact.

## Secrets and generated data

- Never include Gemini API keys in Issues, pull requests, logs, fixtures, or commits.
- Use mocked HTTP responses in automated tests.
- Do not attach production database dumps or personal data to bug reports.
- Treat AI-generated content as untrusted input and validate it before persistence.
