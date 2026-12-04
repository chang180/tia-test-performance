# Comparison and roadmap

Research snapshot: 2026-12-04. Repository star counts reflect GitHub API at that date and cover whole projects, not their TIA features.

| Project | Stars | Relevant capability |
| --- | ---: | --- |
| [Jest](https://github.com/jestjs/jest) | 45,487 | Changed-since, related tests, previous failures |
| [Turborepo](https://github.com/vercel/turborepo) | 31,419 | Declared input/output hashing and task cache |
| [Nx](https://github.com/nrwl/nx) | 29,512 | Affected task graph and remote cache |
| [Vitest](https://github.com/vitest-dev/vitest) | 17,654 | Changed/related test selection, recorded runtime dependencies |
| [Pest](https://github.com/pestphp/pest) | 11,804 | Native coverage-backed TIA, replay, filtered mode, CI baseline fetching |
| [pytest-testmon](https://github.com/tarpas/pytest-testmon) | 1,052 | Runtime dependencies and environment variants |
| [phpunit-tia](https://github.com/gosuperscript/phpunit-tia) | 0 | PHPUnit/Pest 4 selection, dry run, CI baseline sharing |

## Positioning

This is a companion to Pest, not a replacement engine. Pest provides coverage-backed selection, replay, watch rules, and native CI-baseline facilities. This package adds a local runner, validated isolated snapshots, reachable-ancestor selection, configurable local inputs, worktree coordination, and a Vite/Vue adapter that explicitly executes the consumer's build transforms. We do not claim that no other tool can perform these operations.

## Proposed work (not implemented)

1. P0: Verify against clean Laravel fixtures in a PHP/OS/coverage-driver CI matrix (macOS, Linux, Windows where supported; PCOV and Xdebug). Compare selected runs against full regressions, including newly added or deleted files, failed tests, parallel workers, and schema/fixture changes. Add randomized or history-based differential tests for false negatives.
2. P0: Safety boundaries: explicit CI-full default and opt-in exceptions, external-state/input policies, cache-format and upstream version checks. Audit configuration and dependency changes; never publish credentials or raw test data in artifacts.
3. P1: An explain/select-only CLI with machine-readable JSON. Show changed files, affected tests, reasons, replay counts, selected baseline and fallback reason without executing tests; provide explicit base/ref selection and consider an optional filtered mode.
4. P1: Adapt Pest's native CI baseline facilities after verifying compatibility with private snapshots. Keep actual CI regression full; only share a dedicated validated baseline. No custom cloud service needed initially.
5. P1: Frontend test orchestration: optionally delegate to Vitest changed/related or recorded-dependency selection. Keep PHP results and JS results distinct and fall back to full frontend tests when uncertainty remains.
6. P2: Content-addressed frontend graph reuse, cost-aware worker selection, performance statistics and a break-even policy for small suites. Consider test ordering and broader lockfile/environment support; benchmark before adding complexity.
7. P2: Installation tooling, public package distribution, supported version matrix, contribution and security policy, once licensing is resolved.

Sources: [Pest TIA](https://pestphp.com/docs/tia), [Jest CLI](https://jestjs.io/docs/cli), [Nx affected](https://nx.dev/docs/features/ci-features/affected), [Turborepo caching](https://turborepo.dev/docs/crafting-your-repository/caching), [Vitest affected tests](https://vitest.dev/guide/recipes/affected-tests), [Testmon](https://www.testmon.org/), [phpunit-tia](https://github.com/gosuperscript/phpunit-tia).
