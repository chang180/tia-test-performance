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

This is a companion to Pest, not a replacement engine. Pest provides coverage-backed selection, replay and watch rules. Its native CI-baseline facilities are outside this package's scope. This package adds a local runner, validated isolated snapshots, reachable-ancestor selection, configurable local inputs, worktree coordination, and a Vite/Vue adapter that explicitly executes the consumer's build transforms. We do not claim that no other tool can perform these operations.

## Scope decisions (2026-12-04)

The maintainer chose a narrow product boundary after the comparison:

- Target PHP projects deployed on Linux; support development on macOS, Linux and Windows where the required dependencies are available. PCOV is the only PHP TIA coverage driver. No Xdebug support matrix or fallback.
- Stay lightweight and run only before/during/after an explicit test command. No daemon, watcher, telemetry, dashboard, extra machine-readable planning subsystem, automatic benchmarking or remote infrastructure.
- Require a complete baseline on every development machine. No remote or CI-baseline import, even when another machine appears to have the same versions. Compatible worktrees on one machine may share PHP snapshots.
- Add optional Vitest execution using the consumer's existing installation. Do not require a frontend dependency for PHP-only consumers.
- Keep the current generic six PHP workers. An AI agent can assess the developer's actual machine and test workload, then choose an explicit `--processes=N` override. Never propagate one machine's optimum as the universal default.

## Implemented after this review

### PCOV and local provenance

The runner accepts `auto` or `pcov` and no longer selects Xdebug. Missing PCOV permits a real full run, but cannot create or reuse a TIA baseline. A random local identity, persisted outside the repository and included only as a digest, separates machine baselines even when someone copies the Git directory. Copying or sharing the identity file itself defeats that boundary; shared-home/container setups must supply distinct local state directories. No hardware identifiers are read or uploaded.

The package fingerprint includes all implementation files, including the CLI, settings, Pest integration and optional frontend adapter. Package changes therefore require a compatible fresh baseline rather than silently retaining an old contract.

### Frontend execution

The PHP/Inertia bridge maps Vue dependencies to PHP tests that assert pages. That graph cannot establish whether JavaScript assertions pass. The optional Vitest adapter supplies that missing execution step and propagates frontend failure independently of PHP replay.

The adapter starts one short-lived Vitest child using the consumer's public `vitest/node` API. It supplies a private Vite cache directory so worktrees sharing `node_modules` cannot overwrite each other's runtime dependency records. It resolves the consumer's local Vitest/Vite+ installation, runs a complete frontend baseline locally, and compares content with the last successful run. Supported source edits use Vitest's recorded-dependency selection; ambiguous changes use full frontend tests. It starts neither a watcher nor a separate `list` process. Related source paths are absolute so a custom Vitest root cannot silently select the wrong paths. An unchanged successful state can skip frontend test execution with an explicit message.

Why not only `--changed`? A committed edit may no longer appear as changed even if this machine has never tested it. Why not only `--since-last-run`? Its timestamp comparisons can miss restored mtimes, and files never previously loaded need special treatment. Content comparison plus conservative full runs fits agent workflows more closely.

Vitest 5.1 introduced experimental runtime dependency recording. It can account for modules loaded through executed dynamic imports, but cannot infer arbitrary external file reads, services, or unexecuted behavior. Explicit ignored input files still need `extra_inputs`; mutable services and high-risk changes still need full tests. The first integration supports Vitest 5.1.x with one configured project; unsupported project/cache layouts fail explicitly. The support surface is intentionally limited to versions and layouts exercised in validation.

### Licensing

The repository is now MIT-licensed. The MIT notice, Composer metadata and repository package metadata agree. The initial unlicensed tag is retained as history; new installations should use the documented current release.

## Remaining work within those boundaries

1. Verify clean Laravel consumers on Linux and other supported development hosts with PCOV. Keep differential checks that expose missed tests: additions/deletions, failures, changed input during execution, shared page dependencies and schema/fixture changes. A developer-machine pass is separate from a Linux deployment check.
2. Reduce the PHP/Vue graph builder's repeated Vite work only after defining a complete input identity. Pest's current size/mtime fingerprint omits some sources, config imports and environment inputs, so it must not be used alone for persistent reuse. Vitest integration does not itself eliminate this build cost.
3. Broaden Vitest fixture coverage and supported versions when real use cases require it. Keep frontend testing optional and preserve explicit fallback behavior.
4. Improve install documentation and package distribution without growing the runtime. Human/agent-guided measurements may suggest local worker overrides; no automatic profiling is added to normal commands.

No cross-machine baseline, custom cloud service, daemon, new reporting platform or automatic resource tuner is planned.

Sources: [Pest TIA](https://pestphp.com/docs/tia), [Jest CLI](https://jestjs.io/docs/cli), [Nx affected](https://nx.dev/docs/features/ci-features/affected), [Turborepo caching](https://turborepo.dev/docs/crafting-your-repository/caching), [Vitest affected tests](https://vitest.dev/guide/recipes/affected-tests), [Vitest CLI](https://vitest.dev/guide/cli.html), [Vitest recorded dependencies](https://vitest.dev/config/experimental.html), [Vite+ test resolution](https://viteplus.dev/guide/test), [PCOV](https://github.com/krakjoe/pcov), [MIT license](https://opensource.org/license/mit), [Testmon](https://www.testmon.org/), [phpunit-tia](https://github.com/gosuperscript/phpunit-tia).
