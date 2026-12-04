import assert from 'node:assert/strict';
import { execFile, spawn } from 'node:child_process';
import { mkdir, mkdtemp, readFile, realpath, rm, stat, symlink, utimes, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import { resolveVitest, runVitest } from '../../src/tia-vitest.mjs';

const execute = promisify(execFile);
const repository = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const adapter = join(repository, 'src/tia-vitest.mjs');

async function write(root, path, content) {
    await mkdir(dirname(join(root, path)), { recursive: true });
    await writeFile(join(root, path), content);
}

async function fixture(t) {
    const root = await realpath(await mkdtemp(join(tmpdir(), 'tia vitest fixture ')));
    t.after(() => rm(root, { recursive: true, force: true }));
    await symlink(join(repository, 'node_modules'), join(root, 'node_modules'), process.platform === 'win32' ? 'junction' : 'dir');
    await write(root, '.gitignore', 'node_modules\n.env*\nignored/\n.vitest-test-cache/\n');
    await write(root, 'package.json', '{"type":"module"}');
    await write(root, 'vitest.config.mjs', 'export default { cacheDir: ".vitest-test-cache", test: { include: ["tests/frontend/*.test.ts"], maxWorkers: 1 } };');
    await write(root, 'src/alpha.ts', 'export const alpha = 1;');
    await write(root, 'src/beta.ts', 'export const beta = 2;');
    await write(root, 'src/loader.ts', 'export async function readAlpha() { const path = "./alpha.ts"; return (await import(/* @vite-ignore */ path)).alpha; }');
    await write(root, 'tests/frontend/alpha.test.ts', 'import { it, expect } from "vitest"; import { readAlpha } from "../../src/loader"; it("dynamic alpha", async () => expect(await readAlpha()).toBe(1));');
    await write(root, 'tests/frontend/beta.test.ts', 'import { it, expect } from "vitest"; import { beta } from "../../src/beta"; it("beta", () => expect(beta).toBe(2));');
    await execute('git', ['init', '--quiet'], { cwd: root });
    await execute('git', ['add', '.'], { cwd: root });
    const commit = () => execute('git', ['-c', 'user.name=TIA Fixture', '-c', 'user.email=tia@example.invalid', 'commit', '--quiet', '-am', 'fixture'], { cwd: root });
    await commit();
    return { root, state: join(root, '.git/tia-vitest.json'), commit };
}

function fakeRunner(root, state, overrides = {}) {
    const calls = [];
    const run = (mode = 'fast', digest = 'machine-a', environment = {}) =>
        runVitest(root, mode, state, digest, {
            report() {},
            environment,
            async launch(call) { calls.push(call); return 0; },
            ...overrides,
        });
    return { run, calls };
}

test('local baseline, warm skip, and committed same-mtime changes use content state', async (t) => {
    const { root, state, commit } = await fixture(t);
    const { run, calls } = fakeRunner(root, state);
    assert.equal(await run(), 0);
    assert.equal(calls[0].args[0], 'run');
    assert.ok(calls[0].args.includes('--experimental.recordDependencies'));
    assert.equal(await run(), 0);
    assert.equal(calls.length, 1, 'unchanged successful inputs do not launch another Vitest');
    await write(root, '.phpunit.result.cache', 'new result cache');
    await run();
    assert.equal(calls.length, 1, 'PHP test result artifacts are not frontend inputs');
    const timestamp = await stat(join(root, 'src/alpha.ts'));
    await write(root, 'src/alpha.ts', 'export const alpha = 1 + 0;');
    await utimes(join(root, 'src/alpha.ts'), timestamp.atime, timestamp.mtime);
    await commit();
    assert.equal(await run(), 0);
    assert.equal(calls[1].args[0], 'related');
    assert.ok(calls[1].args.includes(join(root, 'src/alpha.ts')));
    assert.ok(calls[1].args.includes('--run'));
    assert.equal(await run('full'), 0);
    assert.equal(calls[2].args[0], 'run');
    assert.equal(await run('baseline'), 0);
    assert.equal(calls[3].args[0], 'run');
});

test('additions, deletions, global config, env, unknown inputs and extra inputs require full', async (t) => {
    const scenarios = {
        addition: (root) => write(root, 'src/new.ts', 'export const added = 1;'),
        deletion: (root) => rm(join(root, 'src/alpha.ts')),
        config: (root) => write(root, 'vitest.config.mjs', 'export default { test: { include: ["tests/frontend/*.test.ts"] } };'),
        environmentFile: (root) => write(root, '.env.local', 'SECRET=never-put-this-in-a-receipt'),
        fixture: (root) => write(root, 'tests/fixtures/ignored.json', '{"value":2}'),
        unknown: (root) => write(root, 'resources/views/template.blade.php', '<div>changed</div>'),
        extraInput: (root) => write(root, 'ignored/custom.ts', 'not imported by vitest, read by fs'),
    };
    for (const [name, mutate] of Object.entries(scenarios)) {
        await t.test(name, async (t) => {
            const { root, state } = await fixture(t);
            await write(root, 'ignored/custom.ts', 'initial fixture');
            await write(root, 'tia-performance.json', '{"extra_inputs":["ignored/custom.ts"]}');
            const { run, calls } = fakeRunner(root, state);
            await run();
            await mutate(root);
            assert.equal(await run(), 0);
            assert.equal(calls[1].args[0], 'run');
            const receipt = await readFile(state, 'utf8');
            assert.ok(!receipt.includes('never-put-this-in-a-receipt'));
            assert.ok(!receipt.includes('not imported by vitest'));
        });
    }
});

test('ignored source files, local identity and exported environment invalidate safely', async (t) => {
    const { root, state } = await fixture(t);
    await write(root, 'tests/.gitignore', 'fixtures/\n');
    await write(root, 'tests/fixtures/value.json', '{"value":1}');
    const { run, calls } = fakeRunner(root, state);
    await run();
    await write(root, 'tests/fixtures/value.json', '{"value":2}');
    await run();
    assert.equal(calls[1].args[0], 'run');
    await run('fast', 'machine-b');
    assert.equal(calls[2].args[0], 'run');
    await run('fast', 'machine-b', { VITE_API_KEY: 'environment-secret' });
    assert.equal(calls[3].args[0], 'run');
    assert.ok(!(await readFile(state, 'utf8')).includes('environment-secret'));
    await run('fast', 'machine-b', { VITE_API_KEY: 'environment-secret', PEST_TIA_DIRECTORY: 'a new run directory', PEST_TIA_FALLBACK_BRANCH: 'a new fallback branch', XDEBUG_HANDLER_SETTINGS: 'composer restart one' });
    await run('fast', 'machine-b', { VITE_API_KEY: 'environment-secret', XDEBUG_HANDLER_SETTINGS: 'composer restart two' });
    assert.equal(calls.length, 4);
});

test('failed, interrupted and changed-during-run attempts cannot leave a trusted receipt', async (t) => {
    const { root, state } = await fixture(t);
    const first = fakeRunner(root, state);
    await first.run();
    await write(root, 'src/alpha.ts', 'export const alpha = 2;');
    const failure = fakeRunner(root, state, {
        async launch() {
            assert.equal(JSON.parse(await readFile(state, 'utf8')).status, 'in-progress');
            return 1;
        },
    });
    assert.equal(await failure.run(), 1);
    const afterFailure = fakeRunner(root, state);
    await afterFailure.run();
    assert.equal(afterFailure.calls[0].args[0], 'run');
    const interruption = fakeRunner(root, state, { async launch() { throw new Error('simulated interruption'); } });
    await assert.rejects(interruption.run('full'), /simulated interruption/);
    assert.equal(JSON.parse(await readFile(state, 'utf8')).status, 'in-progress');
    const afterInterruption = fakeRunner(root, state);
    await afterInterruption.run();
    assert.equal(afterInterruption.calls[0].args[0], 'run');
    const changingInput = fakeRunner(root, state, {
        async launch() { await write(root, 'src/beta.ts', 'export const beta = 4;'); return 0; },
    });
    assert.equal(await changingInput.run('full'), 2);
    assert.equal(JSON.parse(await readFile(state, 'utf8')).status, 'in-progress');
    const afterMutation = fakeRunner(root, state);
    await afterMutation.run();
    assert.equal(afterMutation.calls[0].args[0], 'run');
});

test('corrupt/foreign receipt and missing explicit fixture cannot produce a warm success', async (t) => {
    const { root, state } = await fixture(t);
    const { run, calls } = fakeRunner(root, state);
    await writeFile(state, '{"schema":999,"status":"complete"}');
    await run();
    assert.equal(calls[0].args[0], 'run');
    await writeFile(state, 'interrupted write');
    await run();
    assert.equal(calls[1].args[0], 'run');
    await write(root, 'tia-performance.json', '{"extra_inputs":["ignored/missing.json"]}');
    await assert.rejects(run(), /extra_inputs file is missing/);
    assert.equal(calls.length, 2);
    assert.equal(JSON.parse(await readFile(state, 'utf8')).status, 'in-progress');
});

test('tracked directory links hash local target content and use full selection when changed', async (t) => {
    const { root, state } = await fixture(t);
    await write(root, 'ignored/shared/nested/value.txt', 'initial');
    await symlink(join(root, 'ignored/shared'), join(root, 'linked.ts'), process.platform === 'win32' ? 'junction' : 'dir');
    await execute('git', ['add', 'linked.ts'], { cwd: root });
    const { run, calls } = fakeRunner(root, state);
    assert.equal(await run(), 0);
    assert.equal(await run(), 0);
    assert.equal(calls.length, 1);
    await write(root, 'ignored/shared/nested/value.txt', 'changed');
    assert.equal(await run(), 0);
    assert.equal(calls[1].args[0], 'run', 'directory links never use source-only selection');
    assert.equal(await run(), 0);
    assert.equal(calls.length, 2);
    await write(root, 'ignored/shared/nested/new.txt', 'new input');
    await run();
    assert.equal(calls[2].args[0], 'run');
    await rm(join(root, 'ignored/shared/nested/new.txt'));
    await run();
    assert.equal(calls[3].args[0], 'run');
    assert.ok(!(await readFile(state, 'utf8')).includes('new input'));
});

test('external and cyclic directory links fail closed without a reusable receipt', async (t) => {
    const { root, state } = await fixture(t);
    const outside = await realpath(await mkdtemp(join(tmpdir(), 'tia external input ')));
    t.after(() => rm(outside, { recursive: true, force: true }));
    await write(outside, 'unrelated.txt', 'outside project');
    const link = join(root, 'src/linked');
    await symlink(outside, link, process.platform === 'win32' ? 'junction' : 'dir');
    const { run, calls } = fakeRunner(root, state);
    await assert.rejects(run(), /stay inside the project/);
    assert.equal(calls.length, 0);
    assert.equal(JSON.parse(await readFile(state, 'utf8')).status, 'in-progress');
    await rm(link);
    await write(root, 'ignored/loop/inside.txt', 'fixture');
    await symlink(join(root, 'ignored/loop'), join(root, 'ignored/loop/self'), process.platform === 'win32' ? 'junction' : 'dir');
    await symlink(join(root, 'ignored/loop'), link, process.platform === 'win32' ? 'junction' : 'dir');
    await assert.rejects(run(), /Cyclic directory link/);
    assert.equal(calls.length, 0);
});

test('Vitest is resolved from local packages and missing tools are an error', async (t) => {
    const { root } = await fixture(t);
    const tool = await resolveVitest(root);
    assert.match(tool.version, /^5\.1\./);
    await rm(join(root, 'node_modules'));
    await assert.rejects(resolveVitest(root), /no locally installed Vitest/);
});

test('actual Vitest records dynamic imports, selects one test and safely rebuilds missing records', { timeout: 45000 }, async (t) => {
    const { root, state, commit } = await fixture(t);
    const run = async (mode = 'fast') => {
        try {
            const result = await execute(process.execPath, [adapter, root, mode, state, 'actual-local-machine'], {
                cwd: root, timeout: 15000, maxBuffer: 2 * 1024 * 1024,
                env: { ...process.env, NO_COLOR: '1', FORCE_COLOR: '0' },
            });
            return { ...result, code: 0 };
        } catch (error) {
            return { stdout: error.stdout ?? '', stderr: error.stderr ?? '', code: error.code };
        }
    };
    const baseline = await run('baseline');
    assert.equal(baseline.code, 0, baseline.stdout + baseline.stderr);
    assert.match(baseline.stdout, /Test Files\s+2 passed/);
    const warm = await run();
    assert.equal(warm.code, 0, warm.stdout + warm.stderr);
    assert.match(warm.stdout, /tests not run/);
    const timestamp = await stat(join(root, 'src/alpha.ts'));
    await write(root, 'src/alpha.ts', 'export const alpha = 2;');
    await utimes(join(root, 'src/alpha.ts'), timestamp.atime, timestamp.mtime);
    await commit();
    const related = await run();
    assert.equal(related.code, 1, related.stdout + related.stderr);
    assert.match(related.stdout, /Test Files\s+1 failed/);
    assert.match(related.stdout, /related tests/);
    const failureAgain = await run();
    assert.equal(failureAgain.code, 1);
    assert.match(failureAgain.stdout, /full local suite/);
    assert.match(failureAgain.stdout, /1 failed.*1 passed/);
    await write(root, 'src/alpha.ts', 'export const alpha = 1;');
    assert.equal((await run()).code, 0);
    await rm(state + '.cache', { recursive: true, force: true });
    await write(root, 'src/beta.ts', 'export const beta = 1 + 1;');
    const missingRecords = await run();
    assert.equal(missingRecords.code, 0, missingRecords.stdout + missingRecords.stderr);
    assert.match(missingRecords.stdout, /Test Files\s+2 passed/);
});

test('terminating the actual adapter leaves an invalid receipt for the next full run', { timeout: 15000 }, async (t) => {
    const { root, state } = await fixture(t);
    await fakeRunner(root, state).run();
    const outcome = await new Promise((resolveOutcome, reject) => {
        const child = spawn(process.execPath, [adapter, root, 'full', state, 'machine-a'], {
            cwd: root, stdio: ['ignore', 'pipe', 'pipe'],
        });
        const timer = setTimeout(() => { child.kill('SIGKILL'); reject(new Error('Adapter did not start in time.')); }, 10000);
        child.stdout.on('data', (data) => {
            if (String(data).includes('Vitest: full')) child.kill('SIGTERM');
        });
        child.once('error', reject);
        child.once('close', (code, signal) => { clearTimeout(timer); resolveOutcome({ code, signal }); });
    });
    assert.ok(outcome.code !== 0 || outcome.signal);
    assert.equal(JSON.parse(await readFile(state, 'utf8')).status, 'in-progress');
    const next = fakeRunner(root, state);
    await next.run();
    assert.equal(next.calls[0].args[0], 'run');
});


test('actual Vue SFC behavior is selected by Vitest after a component change', { timeout: 20000 }, async (t) => {
    const { root, state } = await fixture(t);
    await write(root, 'vitest.config.mjs', 'import vue from "@vitejs/plugin-vue"; export default { plugins: [vue()], cacheDir: ".vitest-test-cache", test: { include: ["tests/frontend/*.test.ts"], maxWorkers: 1 } };');
    await write(root, 'src/Component.vue', '<script>export default { name: "Original" };</script><template><div>Hello</div></template>');
    await write(root, 'tests/frontend/component.test.ts', 'import { it, expect } from "vitest"; import Component from "../../src/Component.vue"; it("component", () => expect(Component.name).toBe("Original"));');
    const options = { cwd: root, timeout: 15000, env: { ...process.env, NO_COLOR: '1', FORCE_COLOR: '0' } };
    const baseline = await execute(process.execPath, [adapter, root, 'baseline', state, 'vue-machine'], options);
    assert.match(baseline.stdout, /Test Files\s+3 passed/);
    await write(root, 'src/Component.vue', '<script>export default { name: "Changed" };</script><template><div>Hello</div></template>');
    await assert.rejects(
        execute(process.execPath, [adapter, root, 'fast', state, 'vue-machine'], options),
        (error) => error.code === 1 && /Test Files\s+1 failed/.test(error.stdout) && /related tests/.test(error.stdout),
    );
});

test('unsupported Vitest versions stop before selection or execution', async (t) => {
    const { root, state } = await fixture(t);
    await rm(join(root, 'node_modules'));
    await write(root, 'node_modules/vitest/package.json', '{"name":"vitest","version":"5.0.5","bin":{"vitest":"vitest.mjs"}}');
    await write(root, 'node_modules/vitest/vitest.mjs', '// fixture executable');
    const { run, calls } = fakeRunner(root, state);
    await assert.rejects(run(), /requires Vitest 5\.1\.x/);
    assert.equal(calls.length, 0);
    assert.equal(JSON.parse(await readFile(state, 'utf8')).status, 'in-progress');
});


async function realRun(root, state, mode = 'fast') {
    try {
        const result = await execute(process.execPath, [adapter, root, mode, state, 'isolated-machine'], {
            cwd: root, timeout: 15000, maxBuffer: 2 * 1024 * 1024,
            env: { ...process.env, NO_COLOR: '1', FORCE_COLOR: '0' },
        });
        return { ...result, code: 0 };
    } catch (error) {
        return { stdout: error.stdout ?? '', stderr: error.stderr ?? '', code: error.code };
    }
}

test('shared node_modules cannot replace another worktree dynamic-import records', { timeout: 20000 }, async (t) => {
    const a = await fixture(t);
    const b = await fixture(t);
    for (const { root } of [a, b]) {
        await write(root, 'vitest.config.mjs', 'export default { test: { include: ["tests/frontend/*.test.ts"], maxWorkers: 1 } };');
    }
    await write(b.root, 'src/loader.ts', 'export async function readAlpha() { const path = "./beta.ts"; return (await import(/* @vite-ignore */ path)).beta; }');
    await write(b.root, 'tests/frontend/alpha.test.ts', 'import { it, expect } from "vitest"; import { readAlpha } from "../../src/loader"; it("dynamic beta", async () => expect(await readAlpha()).toBe(2));');
    for (const { root, state } of [a, b]) {
        const baseline = await realRun(root, state, 'baseline');
        assert.equal(baseline.code, 0, baseline.stdout + baseline.stderr);
        assert.match(baseline.stdout, /Test Files\s+2 passed/);
        assert.ok((await stat(state + '.cache')).isDirectory());
    }
    await write(a.root, 'src/alpha.ts', 'export const alpha = 2;');
    const related = await realRun(a.root, a.state);
    assert.equal(related.code, 1, related.stdout + related.stderr);
    assert.match(related.stdout, /Test Files\s+1 failed/);
    assert.match(related.stdout, /related tests/);
});

test('related source paths stay correct when Vitest config changes root', { timeout: 15000 }, async (t) => {
    const { root, state } = await fixture(t);
    await write(root, 'vitest.config.mjs', 'export default { root: "src", test: { include: ["../tests/frontend/*.test.ts"], maxWorkers: 1 } };');
    const baseline = await realRun(root, state, 'baseline');
    assert.equal(baseline.code, 0, baseline.stdout + baseline.stderr);
    assert.match(baseline.stdout, /Test Files\s+2 passed/);
    await write(root, 'src/alpha.ts', 'export const alpha = 2;');
    const related = await realRun(root, state);
    assert.equal(related.code, 1, related.stdout + related.stderr);
    assert.match(related.stdout, /Test Files\s+1 failed/);
});

test('multiple Vitest projects are rejected before test files execute', { timeout: 15000 }, async (t) => {
    const { root, state } = await fixture(t);
    await write(root, 'vitest.config.mjs', 'export default { test: { projects: [{ test: { name: "a", include: ["tests/frontend/alpha.test.ts"] } }, { test: { name: "b", include: ["tests/frontend/beta.test.ts"] } }] } };');
    await write(root, 'tests/frontend/alpha.test.ts', 'import { writeFileSync } from "node:fs"; writeFileSync("executed.marker", "bad"); import { it } from "vitest"; it("marker", () => {});');
    const result = await realRun(root, state, 'baseline');
    assert.notEqual(result.code, 0);
    assert.match(result.stderr, /supports one test project with an isolated cache/);
    await assert.rejects(stat(join(root, 'executed.marker')), { code: 'ENOENT' });
    assert.equal(JSON.parse(await readFile(state, 'utf8')).status, 'in-progress');
});
