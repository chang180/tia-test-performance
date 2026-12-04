import { createHash, randomBytes } from 'node:crypto';
import { execFile, spawn } from 'node:child_process';
import {
    lstat, mkdir, readFile, readdir, readlink, realpath, rename, rm, writeFile,
} from 'node:fs/promises';
import { createRequire } from 'node:module';
import { dirname, isAbsolute, join, relative, resolve, sep } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { promisify } from 'node:util';

const execute = promisify(execFile);
const schema = 2;
const sourceDirectories = ['src', 'resources', 'tests', 'test', 'fixtures'];
const excludedDirectories = new Set(['.git', 'node_modules', 'vendor', '.vite', '.vitest-cache', 'coverage']);
const volatileEnvironment = new Set(['PWD', 'OLDPWD', 'SHLVL', '_', 'XDEBUG_HANDLER_SETTINGS', 'PEST_TIA_DIRECTORY', 'PEST_TIA_FALLBACK_BRANCH', 'PEST_TIA_FALLBACK_REF']);

const hash = (value) => createHash('sha256').update(value).digest('hex');
const portable = (path) => path.split(sep).join('/');

export async function resolveVitest(root) {
    const projectRequire = createRequire(join(root, 'package.json'));
    let manifestPath;
    try {
        const vitePlus = projectRequire.resolve('vite-plus/package.json');
        manifestPath = createRequire(vitePlus).resolve('vitest/package.json');
    } catch (error) {
        if (error.code !== 'MODULE_NOT_FOUND' && error.code !== 'ERR_PACKAGE_PATH_NOT_EXPORTED') throw error;
        try {
            manifestPath = projectRequire.resolve('vitest/package.json');
        } catch {
            throw new Error('Vitest integration is enabled, but no locally installed Vitest or Vite+ was found.');
        }
    }
    const manifest = JSON.parse(await readFile(manifestPath, 'utf8'));
    const bin = typeof manifest.bin === 'string' ? manifest.bin : manifest.bin?.vitest;
    if (!bin) throw new Error('The installed Vitest package does not expose its CLI.');
    const entry = resolve(dirname(manifestPath), bin);
    await lstat(entry);
    // This experimental contract is intentionally limited to the verified minor.
    if (!/^5\.1\.\d+(?:\+.*)?$/.test(manifest.version)) {
        throw new Error('Vitest integration requires Vitest 5.1.x; installed version: ' + manifest.version);
    }
    return { entry, api: createRequire(manifestPath).resolve('vitest/node'), version: manifest.version };
}

function assertLocalTree(root, path) {
    const local = relative(root, path);
    if (!local || isAbsolute(local) || local === '..' || local.startsWith('..' + sep)
        || local.split(sep).some((part) => excludedDirectories.has(part))) {
        throw new Error('Directory-link inputs must stay inside the project and outside excluded dependency/cache directories.');
    }
}

async function treeDigest(directory, root, ancestors) {
    assertLocalTree(root, directory);
    if (ancestors.has(directory)) throw new Error('Cyclic directory link in frontend inputs.');
    const branch = new Set(ancestors).add(directory);
    const entries = (await readdir(directory)).sort();
    const contents = [];
    for (const name of entries) {
        if (excludedDirectories.has(name)) {
            throw new Error('Directory-link inputs cannot include excluded dependency/cache directories.');
        }
        const digest = await fileDigest(join(directory, name), root, branch);
        if (digest === null) throw new Error('Directory-link contents changed while collecting frontend inputs.');
        contents.push([name, digest]);
    }
    return hash(JSON.stringify(['directory', contents]));
}

async function fileDigest(path, root = null, ancestors = new Set(), onLink = () => {}) {
    try {
        const stat = await lstat(path);
        if (stat.isSymbolicLink()) {
            onLink();
            const target = await readlink(path);
            const resolved = await realpath(path);
            const targetStat = await lstat(resolved);
            if (targetStat.isDirectory()) {
                if (root === null) throw new Error('Directory-link inputs require a project root.');
                return hash(JSON.stringify(['directory-link', target, await treeDigest(resolved, root, ancestors)]));
            }
            if (ancestors.size > 0) assertLocalTree(root, resolved);
            if (!targetStat.isFile()) throw new Error('A linked frontend input is not a regular file.');
            return hash(Buffer.concat([Buffer.from(target + '\0'), await readFile(path)]));
        }
        if (stat.isDirectory() && ancestors.size > 0) return treeDigest(path, root, ancestors);
        if (!stat.isFile()) throw new Error('A frontend input is not a regular file.');
        return hash(await readFile(path));
    } catch (error) {
        if (error.code === 'ENOENT') return null;
        throw error;
    }
}

async function collectDirectory(root, directory, files) {
    let entries;
    try {
        entries = await readdir(join(root, directory), { withFileTypes: true });
    } catch (error) {
        if (error.code === 'ENOENT') return;
        throw error;
    }
    for (const entry of entries) {
        const path = portable(join(directory, entry.name));
        if (entry.isDirectory()) {
            if (!excludedDirectories.has(entry.name)) await collectDirectory(root, path, files);
        } else {
            files.add(path);
        }
    }
}

async function snapshot(root, stateFile, environmentDigest, tool, environment) {
    const { stdout } = await execute('git', ['ls-files', '-z', '--cached', '--others', '--exclude-standard'], {
        cwd: root, encoding: 'utf8', maxBuffer: 32 * 1024 * 1024,
    });
    const paths = new Set(stdout.split('\0').filter((path) => path && !path.split('/').some((part) => excludedDirectories.has(part))));
    for (const directory of sourceDirectories) await collectDirectory(root, directory, paths);
    for (const entry of await readdir(root, { withFileTypes: true })) {
        if (entry.name.startsWith('.env') && !entry.isDirectory()) paths.add(entry.name);
    }
    let extraInputs = [];
    try {
        const settings = JSON.parse(await readFile(join(root, 'tia-performance.json'), 'utf8'));
        extraInputs = settings.extra_inputs ?? [];
    } catch (error) {
        if (error.code !== 'ENOENT') throw error;
    }
    if (!Array.isArray(extraInputs)) throw new Error('extra_inputs must be an array of project-relative files.');
    for (const path of extraInputs) {
        if (typeof path !== 'string' || !path || isAbsolute(path) || /[:\\]/.test(path) || path.split('/').some((part) => part === '.' || part === '..')) {
            throw new Error('extra_inputs must contain project-relative file paths.');
        }
        paths.add(path);
    }
    const files = Object.create(null);
    const linkedInputs = new Set();
    for (const path of [...paths].sort()) {
        // A custom receipt location must never fingerprint itself.
        if (resolve(root, path) === stateFile || resolve(root, path).startsWith(stateFile + '.cache' + sep)) continue;
        if (path === '.phpunit.result.cache') continue;
        files[path] = await fileDigest(join(root, path), root, new Set(), () => linkedInputs.add(path));
    }
    for (const path of extraInputs) {
        if (files[path] === null) throw new Error('A configured extra_inputs file is missing: ' + path);
    }
    const env = Object.fromEntries(Object.entries(environment)
        .filter(([name, value]) => !volatileEnvironment.has(name) && value !== undefined)
        .sort(([left], [right]) => left.localeCompare(right)));
    const context = hash(JSON.stringify({
        root, environmentDigest, node: process.version, platform: process.platform, arch: process.arch,
        vitest: tool.version, entry: tool.entry, adapter: await fileDigest(fileURLToPath(import.meta.url)), env,
    }));
    return { context, files, extraInputs, linkedInputs: [...linkedInputs].sort() };
}

function validReceipt(value) {
    return value?.schema === schema && value.status === 'complete'
        && typeof value.context === 'string' && /^[a-f0-9]{64}$/.test(value.context)
        && Array.isArray(value.linkedInputs) && value.linkedInputs.every((path) => typeof path === 'string')
        && value.files && typeof value.files === 'object' && !Array.isArray(value.files)
        && Object.values(value.files).every((digest) => digest === null || /^[a-f0-9]{64}$/.test(digest));
}

export function chooseRun(mode, previous, current) {
    if (mode !== 'fast' || !validReceipt(previous) || previous.context !== current.context) {
        return { kind: 'full', paths: [] };
    }
    const paths = [...new Set([...Object.keys(previous.files), ...Object.keys(current.files)])]
        .filter((path) => previous.files[path] !== current.files[path]);
    if (paths.length === 0) return { kind: 'unchanged', paths };
    const sourceOnly = paths.every((path) =>
        previous.files[path] && current.files[path]
        && /\.(?:[cm]?[jt]sx?|vue)$/.test(path)
        && !/(?:^|\/)(?:[^/]*config[^/]*|setup[^/]*|global[-_.]?setup[^/]*|__mocks__)(?:\/|$)/i.test(path)
        && !current.extraInputs.includes(path)
        && !current.linkedInputs.includes(path) && !previous.linkedInputs.includes(path));
    return { kind: sourceOnly ? 'related' : 'full', paths };
}

async function saveReceipt(path, value) {
    await mkdir(dirname(path), { recursive: true, mode: 0o700 });
    const temporary = path + '.tmp-' + process.pid + '-' + randomBytes(6).toString('hex');
    try {
        await writeFile(temporary, JSON.stringify(value) + '\n', { mode: 0o600 });
        await rename(temporary, path);
    } finally {
        await rm(temporary, { force: true });
    }
}

function launchVitest({ root, tool, args, environment, cacheDirectory }) {
    return new Promise((resolveResult, reject) => {
        const child = spawn(process.execPath, [fileURLToPath(import.meta.url), '--worker', JSON.stringify({ api: tool.api, args, cacheDirectory })], {
            cwd: root, env: environment, stdio: 'inherit',
        });
        let interrupted = 0;
        const interrupt = () => { interrupted = 130; child.kill('SIGINT'); };
        const terminate = () => { interrupted = 143; child.kill('SIGTERM'); };
        const cleanup = () => {
            process.off('SIGINT', interrupt);
            process.off('SIGTERM', terminate);
        };
        process.on('SIGINT', interrupt);
        process.on('SIGTERM', terminate);
        child.once('error', (error) => { cleanup(); reject(error); });
        child.once('close', (code, signal) => {
            cleanup();
            resolveResult(interrupted || code || (signal ? 1 : 0));
        });
    });
}

/** The parent owns the per-worktree lock; this process owns only its receipt. */
export async function runVitest(root, mode, stateFile, environmentDigest, {
    launch = launchVitest,
    environment = process.env,
    report = (message) => console.log(message),
} = {}) {
    if (!['full', 'baseline', 'fast'].includes(mode) || !environmentDigest) {
        throw new Error('Usage: tia-vitest.mjs <project-root> <full|baseline|fast> <state-file> <local-environment-digest>');
    }
    root = await realpath(root);
    stateFile = resolve(stateFile);
    let previous;
    try {
        previous = JSON.parse(await readFile(stateFile, 'utf8'));
    } catch (error) {
        if (error.code !== 'ENOENT' && !(error instanceof SyntaxError)) throw error;
    }
    // Written before resolving inputs or launching tests: interruption never leaves a trusted receipt.
    await saveReceipt(stateFile, { schema, status: 'in-progress' });
    const tool = await resolveVitest(root);
    const before = await snapshot(root, stateFile, environmentDigest, tool, environment);
    const selection = chooseRun(mode, previous, before);
    if (selection.kind === 'unchanged') {
        await saveReceipt(stateFile, { schema, status: 'complete', ...before });
        report('[tia] Vitest: inputs unchanged since this worktree\'s successful local run; tests not run.');
        return 0;
    }
    const args = selection.kind === 'related'
        ? ['related', ...selection.paths.map((path) => resolve(root, path)), '--run', '--passWithNoTests']
        : ['run', '--no-passWithNoTests'];
    args.push('--no-watch', '--allowOnly=false', '--no-changed', '--no-since-last-run', '--no-last-failed', '--experimental.recordDependencies', '--cache');
    report('[tia] Vitest: ' + (selection.kind === 'related' ? 'related tests' : 'full local suite') + ' (' + tool.version + ').');
    const cacheDirectory = join(stateFile + '.cache', hash(environmentDigest));
    const code = await launch({ root, tool, args, environment, cacheDirectory });
    if (code !== 0) return code;
    const after = await snapshot(root, stateFile, environmentDigest, tool, environment);
    if (JSON.stringify(before) !== JSON.stringify(after)) {
        report('[tia] Vitest inputs changed during execution; baseline not saved. Run again.');
        return 2;
    }
    await saveReceipt(stateFile, { schema, status: 'complete', ...after });
    return 0;
}

// One Vitest startup. The public API supplies a Vite cache override missing from the CLI.
async function runWorker({ api, args, cacheDirectory }) {
    const { createVitest, parseCLI, VitestPackageInstaller } = await import(pathToFileURL(api).href);
    const { filter, options } = parseCLI(['vitest', ...args]);
    process.env.TEST = 'true';
    process.env.VITEST = 'true';
    process.env.NODE_ENV ??= 'test';
    class LocalPackages extends VitestPackageInstaller {
        async ensureInstalled(dependency, root) {
            if (this.isPackageExists(dependency, { paths: [root, dirname(api)] })) return true;
            throw new Error('Install the required Vitest dependency locally before running tests: ' + dependency);
        }
    }
    const vitest = await createVitest(
        { ...options, run: true, watch: false, standalone: false, api: false, ui: false, fsModuleCachePath: join(cacheDirectory, 'modules') },
        { cacheDir: cacheDirectory },
        { packageInstaller: new LocalPackages() },
    );
    try {
        const inside = (path) => typeof path === 'string' && resolve(path).startsWith(resolve(cacheDirectory) + sep);
        if (vitest.projects.length !== 1 || !inside(vitest.viteConfig.cacheDir)
            || !vitest.projects.every((project) => inside(project.viteConfig.cacheDir))) {
            throw new Error('TIA Vitest supports one test project with an isolated cache; multi-project or cache overrides are unsupported.');
        }
        await vitest.start(filter);
        return Number(process.exitCode) || 0;
    } finally {
        await vitest.close();
    }
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    const work = process.argv[2] === '--worker'
        ? runWorker(JSON.parse(process.argv[3]))
        : runVitest(...process.argv.slice(2));
    work.then(
        (code) => { process.exitCode = code; },
        (error) => { console.error('[tia] Vitest: ' + error.message); process.exitCode ||= 2; },
    );
}
