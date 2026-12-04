# Development guide

- This is a small Composer development dependency for PHP projects deployed on Linux. Development hosts may be macOS, Linux or Windows when the documented dependencies are available. Never add application boot hooks or production services.
- PCOV is the only PHP coverage driver. Keep it disabled outside the child test processes; do not add Xdebug fallback or a driver abstraction.
- Keep execution local and invocation-only. No daemon, watcher, telemetry, cloud cache, remote baseline download, or new analytics/JSON-reporting subsystem. Reuse consumer-installed tools; optional Vitest must not add a mandatory npm dependency or download tools.
- Every development machine must run its own complete baseline. A fresh clone or different local machine identity cannot import another machine's pass. Same-machine Git worktrees may share compatible PHP snapshots; frontend success receipts are worktree-local.
- Preserve the default six workers. Only an explicitly active AI agent may assess a developer machine and recommend a measured project override; never add automatic benchmarking or resource detection to every test run. Record and validate any override against a full run.
- Keep source and test fixtures independent of consumer-specific business logic, environment files and databases.
- Do not edit Pest vendor internals. Preserve the explicit supported Pest version and validate changes to its experimental cache contract.
- Use `composer test`, `composer lint`, and `npm test`. For runner or cache changes, also run `composer test:full`, `composer test:baseline`, and a warm `composer test:fast`. Verify affected versus replayed counts separately.
- Test both PHP-only and Vue/Vite scenarios. Unknown frontend graphs must fail safely or fall back to full tests. Keep Vitest results separate from PHP replay and propagate frontend failures.
- Do not replace content comparison with mtimes or Git HEAD alone. Agent commits and restored timestamps must not hide untested changes. Do not persist Vite graphs without accounting for their real inputs.
- Do not publish private local caches, environment files, actual application data, machine identity tokens or credentials.
- Keep README and example settings synchronized with any CLI/configuration changes. Keep the MIT license and notices in distributions.
