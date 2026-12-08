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


## Runtime guard and merged-snapshot follow-up (unreleased)

macOS ARM64 / PHP 8.4.28 / PCOV 1.0.12 / Pest 5.3.7 / Vitest 5.1.2. No dependency versions changed.

| Check | Observed result |
| --- | --- |
| PHP unit suite | 114 passed, 380 assertions |
| Node resolver and Vitest adapter suite | 33 passed, 0 failed |
| Pint and Composer validation | Pass; deliberate exact Pest pin warning retained |
| Package true full | 114 passed, 4.86 s wall time |
| Package PCOV baseline | 114 passed, 5.38 s wall time |
| Package warm fast | 114 replayed, 0.51 s wall time |
| Runtime without PCOV | Exit 2; no child tests or copied inputs |
| Default fast without PCOV | Existing full fallback preserved |
| Opt-in strict PCOV | Exit 2 without PCOV; explicit auto retains fallback |
| Invalid arguments, including trailing newline and overflowing worker count | Exit 2 before preparation or child tests |
| Opt-in AI caller normalization | Same snapshot pool for three caller labels; changed AI_BASE_URL still changes the pool |
| Corrupt closer candidate | Older verified reachable snapshot selected |

A temporary synthetic consumer used the actual runner, pinned Pest and Vitest, with the package source and cloned installed PHP dependencies. A simulated Wayfinder generator created all three required output directories. Real Vitest imported the generated route. No production data, application credentials or external services were used.

| Synthetic consumer scenario | PHP actual / replayed | Frontend | Wall time |
| --- | --- | --- | --- |
| Initial develop baseline (cursor label) | 2 / 0 | 1 passed | 1.09 s |
| Fresh linked worktree full (claude label) | 2 / 0 | 1 passed; inherited missing env and generated route files | 0.81 s |
| Committed feature change | 1 / 1 | 1 passed | 1.01 s |
| No-ff merge into develop (codex label), old develop snapshot retained | 0 / 2 | 1 passed | 0.95 s |
| Same content under opencode label | 0 / 2 | unchanged; not run | 0.61 s |

The merged invocation selected the verified feature snapshot without deleting or modifying the old develop snapshot. The tests of ranking, reachability, integrity and dirty-tree behavior remain separate; changed-path count is a selection heuristic, never a substitute for Pest content comparison.

The first integration harness used a regular redirected output file and omitted some parent CLI diagnostics on macOS. Repeated with a pipe to capture the complete output. Direct CLI file redirection remains a diagnostic limitation; use the documented Composer scripts or pipe capture for validation logs. This follow-up does not change child-output transport. Windows/Linux and actual consumer applications with the new package revision are not yet verified. Package fingerprint changes can require one fresh local baseline on upgrade.
