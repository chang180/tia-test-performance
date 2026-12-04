# Development guide

- This project is a reusable Composer dev dependency. Keep source and test fixtures independent of consumer-specific business logic, environment files and databases.
- Do not edit Pest vendor internals. Preserve the explicit supported Pest version and validate changes to its experimental cache contract.
- Use `composer test`, `composer lint`, and `npm test`. For runner or cache changes, also run `composer test:full`, `composer test:fast`, and a warm run. Verify affected versus replayed counts separately.
- Test both PHP-only and Vue/Vite scenarios. Unknown frontend graphs must fail safely or fall back to full tests.
- Do not publish private local caches, environment files, actual application data, or credentials.
- Keep README and example settings synchronized with any CLI/configuration changes.
