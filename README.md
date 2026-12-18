# TIA Test Performance

Lightweight, local Pest 5 test impact analysis for PHP projects deployed on Linux. Development machines can use macOS, Linux or Windows with the required tooling. PCOV builds the PHP baseline; compatible snapshots can be shared between worktrees on the same machine. Optional adapters connect Inertia Vue pages to PHP tests and execute affected frontend tests with the consumer's Vitest.

The package runs only when a test command is invoked. Install it with `--dev`; production installs with `composer install --no-dev` exclude it. No application provider, background process, watcher, telemetry or remote cache is installed.

## Requirements

- PHP 8.4+, SimpleXML, Git, Composer and Pest 5.3.7 (verified experimental cache contract).
- PCOV is the only supported PHP coverage driver. Without PCOV, `fast` executes a real full PHP suite and cannot build/reuse TIA; `baseline` fails with an installation message. Set `require_pcov: true` to fail fast instead of unexpectedly running the whole suite; explicit `--driver=auto` keeps the fallback. The runner enables PCOV only for its test processes. Keep `pcov.enabled=0` in the normal PHP configuration.
- Vue adapter: Node 22.18+ / 24.11+ / 26+, Vite+ 1.9.0 (core 8.4.0), Vue 3.5, Vue plugin 6, TypeScript 6.0.3. Install these in the consumer project. TypeScript 7 changes the AST API and is not supported yet.
- Optional frontend tests: a consumer-installed Vitest or Vite+ with Vitest 5.1.x and one configured test project. The adapter resolves the local installation; it never installs or downloads Node packages.
- A committed Git HEAD. Worktrees in one clone share the Git common directory.
- Platform support is a target, not a claim that every OS/PHP combination has already passed verification. See [validation](docs/validation.md) for actually tested environments; the deployment target remains Linux.

## Install in another project

MIT-licensed and publicly available on GitHub. The package is not published to Packagist yet:
```sh
composer config repositories.tia-test-performance vcs https://github.com/chang180/tia-test-performance.git
composer require --dev chang180/tia-test-performance:^0.2
```

For local development use a Composer path repository. Add the following once to the existing `tests/Pest.php`, preserving all existing test setup:
```php
\TiaPerformance\PestIntegration::configure();
```
Add `/.pest/` to `.gitignore`. Merge these scripts into the existing composer.json (preserve your lint, static analysis, and CI scripts):
```json
{
  "scripts": {
    "test:runtime": "@php vendor/bin/tia-performance runtime",
    "test:fast": [
      "Composer\\Config::disableProcessTimeout",
      "@php vendor/bin/tia-performance fast"
    ],
    "test:full": [
      "Composer\\Config::disableProcessTimeout",
      "@php vendor/bin/tia-performance full"
    ],
    "test:baseline": [
      "Composer\\Config::disableProcessTimeout",
      "@php vendor/bin/tia-performance baseline"
    ]
  }
}
```
```sh
composer test:runtime
composer test:full
composer test:fast
composer test:fast -- --explain
composer test:fast -- --processes=4
```
Runtime prints the actual PHP executable, version and PCOV status without preparing inputs, executing tests or reading/writing TIA snapshots. It accepts no extra arguments and exits 2 if PCOV is missing. Run it with the same Composer/PHP used for testing. On Herd, use the project-specific `herd composer` where available.

Fast executes all PHP tests to build a baseline when none is valid, then replays unaffected results. Baseline forces a complete local rebuild; full disables PHP TIA and coverage. If Vitest is enabled, baseline/full also execute the full frontend suite. Explain does not execute tests, Node or Vite (it may prepare opted-in worktree inputs).

Every development machine must build its own baseline. There is no CI-baseline import or remote reuse. A random identity kept outside the repository is hashed into local compatibility checks, so copying `.git` alone cannot transfer another machine's passing baseline. It lives under `LOCALAPPDATA/tia-test-performance` on Windows or `XDG_STATE_HOME/tia-test-performance` (otherwise `~/.local/state/tia-test-performance`) on Unix. Use a distinct local state directory for each machine/container if home directories are shared. Never copy the identity together with caches.

## Configuration

Copy `examples/tia-performance.json` to the consumer root as `tia-performance.json`. All keys are optional:

| Key | Default | Purpose |
| --- | --- | --- |
| frontend | auto | Detect Inertia Vue pages under resources/js/pages or Pages; vite-vue explicitly enables; none is for PHP-only projects |
| vitest | false | Opt in to one-shot local frontend tests; disabled adds no Node process |
| wayfinder | null | Auto-detect installed Laravel Wayfinder; override true/false if needed |
| inherit_env | false | Opt in to copying missing .env, .env.testing, .env.local and .env.testing.local from the main checkout; never overwrite |
| serialize_runs | true | Serialize cooperating runners in one clone to protect shared test databases |
| processes | 6 | Fixed generic PHP worker count; an AI agent may measure and choose a local --processes=N override |
| default_branch | main | Pest fallback branch; use develop where appropriate |
| extra_inputs | [] | Explicit project-relative local files whose hashes affect cache compatibility; missing files fail clearly |
| full_only_env | [] | Flags requiring explicit full mode; checked in the process environment and standard local env files |
| require_pcov | false | Fail early on default fast when PCOV is missing; explicit --driver=auto retains full fallback |
| normalize_ai_agent | false | Remove inherited AI_AGENT caller label from the test runner and its children (including Vitest); opt in only if it is not a test input |
| watch | {} | Additional conservative glob-to-test-directory mappings, e.g. src/**/*.php to tests |
| keyed_json | [] | Globs of flat or nested key/value JSON dictionaries (for example seeded translations) whose added keys need not rerun every test that reads the file |

For `full_only_env`, fast and baseline reject any configured flag that is nonempty in the process environment or any of `.env`, `.env.testing`, `.env.local` and `.env.testing.local`. Checks run after opted-in worktree inheritance and before fingerprints, caches or child tests, including `--explain` and fast without PCOV. Only explicit full mode bypasses this guard. Values such as `0`, `false` and interpolation expressions are conservatively nonempty; a later blank assignment does not override an earlier nonempty one for this check. The guard parses assignments without expanding or exporting their values or bootstrapping Laravel. Empty flag lists add no environment-file reads. Flags supplied through other sources, such as custom dotenv paths, PHPUnit configuration or test bootstrap code, require explicit full mode; the guard does not inspect those sources.

The opt-in `keyed_json` setting is for key/value dictionaries that most tests read only incidentally, such as translations loaded by a global seeder. When the tested content and the current content both parse as JSON and every existing key keeps its value, the change only adds keys. No existing test can have read a value that did not exist, so for that run the dictionary dependency is kept only for tests whose source names a new key, the file path or its basename; code that uses the new keys is selected through its own changes. Any changed or removed value, unparseable content or unverifiable tested content keeps every recorded dependency and any configured watch. Narrowed dependencies are restored before the snapshot is published. Tests that observe the dictionary as a whole, such as listing, searching, sorting, counting, exporting or comparing all keys, can change when a key is added; name the dictionary file paths in their source (a comment is enough) so they keep the dependency. Code that builds keys dynamically and depends on a key being absent is not covered: use explicit full mode for such changes.

The opt-in `normalize_ai_agent` setting is for projects that have verified `AI_AGENT` is only development-tool metadata, not a functional test input. It removes that one inherited variable from the test runner and child environment; it does not ignore or remove other AI variables, edit dotenv files, or change the parent shell or the agent's normal tooling. It cannot be combined with `AI_AGENT` in `full_only_env`. By default all environment fingerprint rules remain conservative.

Real full runs also prepare opted-in missing worktree environment files, never overwrite existing files, and do not apply the replay-only flag guard. Explain-full is read-only.

The default watch list covers Laravel routes, config, bootstrap, migrations, seeders, factories and test infrastructure. Add project-specific shared code and unusual inputs. Do not rely on replay for mutable external services.

## Vue / Vite+

The adapter uses the consumer's real Vite plugins and Vue transforms. It follows aliases, dynamic/glob imports, virtual modules, SFCs, types and assets; combines previous and current edges for selection; and associates resolvable JS tests. PHP replay does not assert frontend behavior; enable the separate Vitest step below to execute JS tests.

Use the graph-mode flag to disable side-effecting plugins (font downloads, TLS setup, route generation) while preserving Vue/Inertia transforms:
```ts
const buildingTiaGraph = process.env.TIA_PERFORMANCE_GRAPH === '1';
// Example: !buildingTiaGraph && wayfinder({ formVariants: true })
```
See `examples/vite.config.ts` for an illustrative config. The adapter disables asset writes, manifests and dev server startup; third-party plugin side effects require explicit guards. Wayfinder generates only when all three generated directories are absent, for Vue dependency resolution or any actual run with Vitest enabled (including full mode). Partial inputs are never overwritten: repair with `php artisan wayfinder:generate --with-form --no-interaction`. An untrustworthy frontend graph falls back to real full regression without publishing a PHP snapshot; when Vitest is enabled, incomplete required Wayfinder inputs fail the command clearly before testing instead of running against missing inputs.

## Optional Vitest

For a project that already uses Vitest or Vite+, enable one setting:
```json
{
  "vitest": true
}
```
Keep the existing Vite/Vitest configuration and test scripts. Use `frontend: "none"` for a project without the supported Inertia Vue layout; Vitest execution is independent of that PHP page mapping.

The same `test:full`, `test:baseline` and `test:fast` commands then run the optional frontend step after PHP tests. The first run on this machine/worktree is a complete frontend run. A small local success receipt compares file contents against the last successful execution, including committed edits and ignored environment/explicit input files. Unchanged inputs skip Vitest with an explicit message. Supported source-only edits use one Vitest process with `related ... --run` selection and recorded dependencies. Dependency records are isolated beside the per-worktree receipt, including when worktrees share `node_modules`. The initial integration accepts a single Vitest project and rejects unsupported project/cache layouts before tests begin. The adapter starts no watcher or list-before-run pass, and does not enable JavaScript coverage reporting.

Configuration/environment/dependency changes, added or removed files, unknown inputs, a missing receipt, a previous failure or an interrupted run require full frontend tests. Frontend failure makes the combined command fail, even when PHP passed. Inputs changing during execution cannot advance the successful receipt. PHP snapshots and frontend results remain distinct.

Vitest records modules actually loaded by tests; it cannot infer every arbitrary file read or external service. Put ignored fixture files and ignored files in a custom `envDir` in `extra_inputs`, and use full mode for mutable external state. Automatic ignored input discovery covers root `.env*` and common source/fixture directories. Keep generated reports and test caches in `.gitignore`; unknown repository changes conservatively request a full frontend run. Project-local directory symlinks are hashed recursively; a changed link or target requires full frontend regression. External or cyclic directory links and links into excluded dependency/cache directories fail explicitly. A shared `node_modules` symlink is supported. The adapter deliberately does not rely on `--since-last-run` timestamps or only the current Git diff. See [the integration decisions](docs/comparison-and-roadmap.md).

The PHP/Inertia resolver still rebuilds the real Vite graph when needed by PHP TIA. Vitest integration does not eliminate that cost. Persistent reuse of that graph requires a complete input identity and is deferred.

## Laravel test performance

Use explicit, dedicated test database credentials in phpunit.xml and Laravel parallel worker databases. Never use production or development data. The repository-wide lock covers cooperating runners in one clone, not direct Pest invocations or separate clones. For feature tests not asserting asset delivery, use `$this->withoutVite()` and disable SSR through test-specific Inertia config. Retain frontend checks, types, builds and browser tests.

## Reliability and limits

- Snapshots live under the Git common directory, scoped to PCOV and hashed machine/local inputs. Reuse only reachable, structurally compatible completed graphs. Candidates without estimated configured full-suite watch hits rank first, followed by the number of changed paths relative to the tested tree (including hashes of previously tested uncommitted changes); the current branch wins ties. This avoids choosing an older or less suitable snapshot solely because its commit is closer. Both real runs and `--explain` show the estimated path delta and configured full-suite watch candidates; this is not a count of affected tests and may include paths Pest filters out or omit other framework-specific watches. Pest still compares the actual baseline tree and file contents before replaying anything. Failed tests remain eligible for rerun; interrupted runs do not publish.
- Full regression remains required for releases, shared infrastructure, security and other high-risk changes. Report affected and replayed separately. TIA is not guaranteed to be faster for every change.
- Package implementation changes are fingerprinted, so an upgrade may require one new local baseline. Never manually copy or alter older snapshots to bypass compatibility checks.
- Pest internal APIs are deliberately pinned; upgrades require regression tests. Other frontend frameworks, untested platform versions, custom loaders and unusual dynamic inputs are not guaranteed. Use explicit watch/input settings or full mode.
- No application credentials, database files, dependency graphs or private environment files belong in Git.

## Develop this package
```sh
composer install
npm ci
composer test
composer lint
npm test
```
Test the CLI using `composer test:full`, `composer test:fast`, and `composer test:fast -- --explain`. Unit tests create synthetic Git repositories and Vue fixtures.

## 繁體中文摘要

本套件專注部署到 Linux 的 PHP 專案，開發機可使用 macOS、Linux 或 Windows，PHP TIA 只採用 PCOV。每臺開發機必須自行執行完整基準；同機 worktree 可重用相容的 PHP 快取。套件只在執行測試指令時運作，不加入常駐服務、跨機器基準或自動調參。日常使用 test:fast，重大變更、外部服務與 release 使用真全測。設定 vitest: true 可接上專案既有 Vitest，實際執行前端測試並傳遞失敗。預設仍維持 6 個 PHP workers，由 AI agent 評估開發機後才能另訂覆寫值。

See [initial validation](docs/validation.md) for measured results and limitations.

See [comparison and roadmap](docs/comparison-and-roadmap.md) for related tools and planned improvements.

## License

[MIT](LICENSE). Copyright (c) 2026 chang180. The license permits reuse and redistribution with the copyright and permission notice, and includes the standard warranty disclaimer and limitation of liability.
