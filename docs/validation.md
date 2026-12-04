# Initial validation

Environment: macOS ARM64, PHP 8.4, PCOV 1.0.12, Pest 5.3.7, Node 26, Vite+ 1.9.0/core 8.4.0, Vue 3.5.47, TypeScript 6.0.3.

| Check | Result |
| --- | --- |
| PHP unit suite | 57 passed, 139 assertions |
| Vue/Vite resolver fixtures | 11 passed |
| Pint | Pass |
| Package full regression | 57 passed, 3.80 s wall time |
| Initial PCOV baseline | 57 passed, 3.93 s wall time |
| Warm baseline | 57 replayed, 0.49 s wall time |
| Independent Composer consumer installation | Passed |
| Consumer full suite and first baseline | 2 passed each |
| Consumer warm run | 2 replayed |
| Consumer change to one application class | 1 affected, 1 replayed |

The consumer test used a temporary unrelated PHP repository with two separate application classes and two Pest tests, installed the package via Composer path repository (mirrored, not symlinked), called PestIntegration::configure, and invoked the actual Composer binary proxy. The fixture was cleaned afterward.

These are local observations, not a universal performance guarantee. The standalone extraction has not been tested on Windows/Linux or against every Laravel/Vite configuration. Keep a full regression gate and verify your own project.

## v0.2.0: PCOV/local baselines and optional Vitest

Verified on the same macOS ARM64 environment, now including the installed Vitest 5.1.2. Windows and Linux execution are still unverified; the intended deployment target is Linux. No Xdebug coverage path is supported or tested.

| Check | Observed result |
| --- | --- |
| PHP unit suite | 63 passed, 164 assertions |
| Node resolver + Vitest adapter suite | 31 passed (11 resolver, 20 adapter) |
| Pint and Composer validation | Pass; deliberate exact Pest pin produces Composer's advisory warning |
| Package real full PHP regression | 63 passed, 3.98 s wall time |
| Package forced PCOV baseline | 63 passed, 4.41 s wall time |
| Package warm PHP run | 63 replayed, 1.05 s wall time |
| Missing PCOV | Baseline exits 2; fast explain reports full/coverage none |
| Explicit Xdebug driver | Rejected with exit 2 |
| Independent Composer consumer | Package mirrored from path repository, actual Composer binary proxy exercised |
| Consumer full run | 2 PHP + 2 Vitest tests passed |
| Consumer PCOV/frontend baseline | 2 PHP + 2 Vitest tests passed, 0.91 s wall time |
| Consumer warm run | 2 PHP results replayed; Vitest explicitly not run, 0.54 s wall time |
| Committed frontend defect | PHP replayed; 1 affected Vitest test failed; combined command exited 1 |
| Repeat after frontend failure | Full frontend suite executed again, still exited 1 |
| Repaired frontend | Full frontend run passed; next invocation skipped unchanged frontend inputs |
| Separate local machine identity | Same checkout rebuilt both PHP and frontend baselines |
| Vitest disabled with node_modules removed | PHP full suite passed; no frontend dependency needed |

The independent consumer was a temporary unrelated repository with two application classes, two Pest tests and two Vitest tests. Its filesystem path contained spaces. It used the actual installed package rather than a symlink; node_modules was shared to exercise the cache-isolation boundary. Temporary consumers and machine-state directories were removed after verification.

The Vitest adapter regressions use real Vitest for Vue SFCs, executed variable dynamic imports, committed edits with restored mtimes, absent dependency records, process termination, shared node_modules across distinct projects, and a custom Vitest root. An unsupported multi-project layout is rejected before test-file side effects execute. Other cases cover input mutation during execution, ignored fixtures, environment changes, corrupted receipts, unsupported versions and failure retries.

The real Composer consumer exposed changing XDEBUG_HANDLER_SETTINGS restart bookkeeping. That exact internal field is excluded from frontend input identity; a regression verifies that its per-invocation change does not turn a warm run into a full frontend run. This does not enable an Xdebug coverage path.

These wall times describe small local fixtures and ordinary validation runs, with other work potentially running on the development host. They are not controlled cross-version benchmarks or forecasts for another application. The PHP/Inertia Vite graph still rebuilds; this release does not claim to cache that graph. Frontend support is intentionally limited to one Vitest 5.1.x project with an isolatable cache.

## v0.2.1: local directory symlinks

Project-local directory symlinks are recursively fingerprinted. Changed link targets and nested file additions/deletions require full frontend regression. External and cyclic directory links fail closed. The receipt schema is bumped to invalidate older frontend receipts. macOS validation: 63 PHP tests / 164 assertions, 33 Node tests (11 resolver, 22 Vitest adapter), Pint passed.
