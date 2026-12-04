import {
    existsSync,
    readFileSync,
    readdirSync,
    realpathSync,
    statSync,
} from 'node:fs';
import { mkdtemp, rm } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { isAbsolute, join, relative, resolve, sep } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const scriptExtension = /\.(?:[cm]?[jt]sx?|vue)$/i;
const slash = (path) => path.split(sep).join('/');
const compareStrings = (left, right) =>
    left === right ? 0 : left < right ? -1 : 1;

function physicalFile(id, root) {
    if (!id || id.includes('\0')) return null;
    let file = id.replace(/[?#].*$/, '');
    if (file.startsWith('file:')) file = fileURLToPath(file);
    if (file.startsWith('/@fs/')) file = file.slice(4);
    if (!isAbsolute(file) || /\.php$/i.test(file)) return null;
    const path = relative(root, file);
    if (path === '..' || path.startsWith(`..${sep}`) || isAbsolute(path))
        return null;
    if (slash(path).split('/').includes('node_modules')) return null;
    return existsSync(file) && statSync(file).isFile() ? file : null;
}

function findPages(root) {
    const source = join(root, 'resources/js');
    const entry = readdirSync(source, { withFileTypes: true }).find(
        (entry) =>
            entry.isDirectory() && ['pages', 'Pages'].includes(entry.name),
    );
    if (!entry) throw new Error('Cannot find the Inertia Vue page directory.');
    const directory = join(source, entry.name);
    const pages = new Map();
    const visit = (path) => {
        for (const entry of readdirSync(path, { withFileTypes: true })) {
            const file = join(path, entry.name);
            if (entry.isDirectory()) visit(file);
            else if (entry.isFile() && entry.name.endsWith('.vue')) {
                pages.set(
                    slash(file),
                    slash(relative(directory, file)).slice(0, -4),
                );
            }
        }
    };
    visit(directory);
    if (!pages.size) throw new Error('No Inertia Vue pages were found.');
    return pages;
}

function parseScript(ts, code, file, kind) {
    const source = ts.createSourceFile(
        file,
        code,
        ts.ScriptTarget.Latest,
        true,
        kind,
    );
    if (source.parseDiagnostics.length) {
        throw new Error(
            `Cannot parse ${file}: ${ts.flattenDiagnosticMessageText(source.parseDiagnostics[0].messageText, ' ')}`,
        );
    }
    return source;
}

function visitNodes(ts, node, visitor) {
    visitor(node);
    ts.forEachChild(node, (child) => visitNodes(ts, child, visitor));
}

function literal(ts, node) {
    return node &&
        (ts.isStringLiteral(node) || ts.isNoSubstitutionTemplateLiteral(node))
        ? node.text
        : null;
}

function references(ts, source) {
    const imports = new Set();
    visitNodes(ts, source, (node) => {
        if (ts.isImportDeclaration(node) || ts.isExportDeclaration(node)) {
            const specifier = literal(ts, node.moduleSpecifier);
            if (specifier) imports.add(specifier);
        } else if (
            ts.isImportTypeNode(node) &&
            ts.isLiteralTypeNode(node.argument)
        ) {
            const specifier = literal(ts, node.argument.literal);
            if (specifier) imports.add(specifier);
        } else if (
            ts.isCallExpression(node) &&
            node.expression.kind === ts.SyntaxKind.ImportKeyword
        ) {
            const specifier = literal(ts, node.arguments[0]);
            if (specifier) imports.add(specifier);
        } else if (
            ts.isNewExpression(node) &&
            node.expression.getText(source) === 'URL' &&
            node.arguments?.[1]?.getText(source) === 'import.meta.url'
        ) {
            const specifier = literal(ts, node.arguments[0]);
            if (specifier?.startsWith('.')) imports.add(specifier);
        }
    });
    for (const reference of source.referencedFiles)
        imports.add(reference.fileName);
    return imports;
}

function rejectUnknownDynamicImports(ts, code, file) {
    const source = ts.createSourceFile(
        file,
        code,
        ts.ScriptTarget.Latest,
        true,
        ts.ScriptKind.JS,
    );
    visitNodes(ts, source, (node) => {
        if (
            ts.isCallExpression(node) &&
            node.expression.kind === ts.SyntaxKind.ImportKeyword &&
            literal(ts, node.arguments[0]) === null
        ) {
            throw new Error(
                `Cannot safely resolve a dynamic import in ${file}. Use a literal import or import.meta.glob.`,
            );
        }
    });
}

function originalScripts(ts, compiler, file) {
    const content = readFileSync(file, 'utf8');
    if (!file.endsWith('.vue')) {
        return [
            parseScript(
                ts,
                content,
                file,
                /\.[cm]?tsx$/i.test(file)
                    ? ts.ScriptKind.TSX
                    : /\.[cm]?ts$/i.test(file)
                      ? ts.ScriptKind.TS
                      : /\.[cm]?jsx$/i.test(file)
                        ? ts.ScriptKind.JSX
                        : ts.ScriptKind.JS,
            ),
        ];
    }
    const { descriptor, errors } = compiler.parse(content, { filename: file });
    if (errors.length)
        throw new Error(`Cannot parse Vue component ${file}: ${errors[0]}`);
    return [descriptor.script, descriptor.scriptSetup]
        .filter(Boolean)
        .map((script) => {
            if (script.src) {
                return parseScript(
                    ts,
                    `import ${JSON.stringify(script.src)};`,
                    file,
                    ts.ScriptKind.TS,
                );
            }
            if (
                script.lang &&
                !['ts', 'tsx', 'js', 'jsx'].includes(script.lang)
            ) {
                throw new Error(
                    `Unsupported Vue script language in ${file}: ${script.lang}`,
                );
            }
            return parseScript(
                ts,
                script.content,
                file,
                script.lang === 'tsx'
                    ? ts.ScriptKind.TSX
                    : script.lang === 'ts'
                      ? ts.ScriptKind.TS
                      : script.lang === 'jsx'
                        ? ts.ScriptKind.JSX
                        : ts.ScriptKind.JS,
            );
        });
}

async function supplementSourceImports(context, graph, ts, compiler, root) {
    const pending = [...graph.keys()];
    const visited = new Set();
    const scripts = new Map();
    while (pending.length) {
        const id = pending.pop();
        if (visited.has(id)) continue;
        visited.add(id);
        const file = physicalFile(id, root);
        if (
            !file ||
            !scriptExtension.test(file) ||
            /[?&](?:raw|url)(?:[=&]|$)/.test(id)
        )
            continue;
        if (!scripts.has(file))
            scripts.set(file, originalScripts(ts, compiler, file));
        for (const script of scripts.get(file)) {
            if (!context.getModuleInfo(id))
                rejectUnknownDynamicImports(ts, script.text, file);
            for (const specifier of references(ts, script)) {
                const dependency = await context.resolve(specifier, file);
                if (!dependency)
                    throw new Error(
                        `Cannot resolve ${specifier} imported by ${file}.`,
                    );
                const local = physicalFile(dependency.id, root);
                if (dependency.external && (local || /^[./]/.test(specifier))) {
                    throw new Error(
                        `Local dependency was externalized: ${specifier} in ${file}.`,
                    );
                }
                if (dependency.external) continue;
                if (!graph.has(dependency.id)) {
                    if (!local) {
                        if (dependency.id.includes('\0'))
                            throw new Error(
                                `Cannot inspect type dependency ${specifier} in ${file}.`,
                            );
                        continue;
                    }
                    graph.set(dependency.id, new Set());
                }
                graph.get(id).add(dependency.id);
                if (local) pending.push(dependency.id);
            }
        }
    }
}

function frontendAssets(root) {
    const assets = [];
    const extensions =
        /\.(?:css|scss|sass|less|styl|stylus|pcss|postcss|json|svg|png|jpe?g|gif|webp|avif|ico|bmp|woff2?|ttf|otf|eot)$/i;
    const visit = (directory) => {
        if (!existsSync(directory)) return;
        for (const entry of readdirSync(directory, { withFileTypes: true })) {
            const file = join(directory, entry.name);
            if (entry.isDirectory()) visit(file);
            else if (entry.isFile() && extensions.test(entry.name))
                assets.push(file);
        }
    };
    for (const directory of ['js', 'css', 'assets', 'images', 'fonts']) {
        visit(join(root, 'resources', directory));
    }
    return assets;
}

function componentMap(graph, pages, globalEntries, root) {
    const affected = new Map();
    const walk = (entries, components, global = false) => {
        const pending = [...entries];
        const visited = new Set();
        while (pending.length) {
            const id = pending.pop();
            if (visited.has(id)) continue;
            visited.add(id);
            const file = physicalFile(id, root);
            // The application's page glob is a boundary, not a dependency of every page.
            if (global && file && pages.has(file)) continue;
            if (file) {
                const path = slash(relative(root, file));
                if (!affected.has(path)) affected.set(path, new Set());
                for (const component of components)
                    affected.get(path).add(component);
            }
            for (const dependency of graph.get(id) ?? [])
                pending.push(dependency);
        }
    };
    for (const [page, component] of pages) walk([page], [component]);
    walk(globalEntries, [...pages.values()], true);
    return Object.fromEntries(
        [...affected]
            .sort(([left], [right]) => left.localeCompare(right))
            .map(([path, components]) => [
                path,
                [...components].sort(compareStrings),
            ]),
    );
}

async function associateFrontendTests(
    context,
    dependencies,
    ts,
    compiler,
    root,
) {
    const tests = [];
    const find = (directory) => {
        for (const entry of readdirSync(directory, { withFileTypes: true })) {
            const file = join(directory, entry.name);
            if (entry.isDirectory()) find(file);
            else if (/\.(?:test|spec)\.[cm]?[jt]sx?$/.test(entry.name))
                tests.push(file);
        }
    };
    find(join(root, 'resources/js'));
    if (existsSync(join(root, 'tests/frontend')))
        find(join(root, 'tests/frontend'));
    for (const test of tests) {
        const components = new Set();
        const visited = new Set();
        const pending = [test];
        let complete = true;
        try {
            while (pending.length) {
                const file = pending.pop();
                if (visited.has(file)) continue;
                visited.add(file);
                const consumers = dependencies[slash(relative(root, file))];
                if (consumers) {
                    for (const component of consumers)
                        components.add(component);
                    continue;
                }
                if (!scriptExtension.test(file)) continue;
                for (const script of originalScripts(ts, compiler, file)) {
                    rejectUnknownDynamicImports(ts, script.text, file);
                    for (const specifier of references(ts, script)) {
                        const resolved = await context.resolve(specifier, file);
                        if (!resolved)
                            throw new Error('Unresolved frontend test import.');
                        const local = physicalFile(resolved.id, root);
                        if (local && !resolved.external) pending.push(local);
                        else if (
                            resolved.id.includes('\0') ||
                            /^[./]/.test(specifier)
                        ) {
                            throw new Error(
                                'Uninspectable frontend test import.',
                            );
                        }
                    }
                }
            }
        } catch {
            // An unknown test stays unmapped so changing it retains Pest's full-run fallback.
            complete = false;
        }
        if (complete && components.size)
            dependencies[slash(relative(root, test))] = [...components].sort(
                compareStrings,
            );
    }
}

/** Build with the project's real plugins; a failure must trigger the PHP caller's safe fallback. */
export async function collectViteDependencies(directory) {
    const root = realpathSync(directory);
    const pages = findPages(root);
    const require = createRequire(join(root, 'package.json'));
    const vite = await import(pathToFileURL(require.resolve('vite')).href);
    const ts = require('typescript');
    const compiler = require('vue/compiler-sfc');
    const temporary = await mkdtemp(join(tmpdir(), 'tia-performance-vite-'));
    const previousMode = process.env.TIA_PERFORMANCE_GRAPH;
    process.env.TIA_PERFORMANCE_GRAPH = '1';
    let result = null;
    let originalEntries = [];
    const collector = {
        name: 'tia-performance-dependencies',
        enforce: 'post',
        config(config) {
            const build = config.build ?? {};
            const options = build.rolldownOptions ?? build.rollupOptions ?? {};
            const input = options.input;
            if (!input)
                throw new Error(
                    'The Vite config must declare its application entry points.',
                );
            originalEntries =
                typeof input === 'string'
                    ? [input]
                    : Array.isArray(input)
                      ? input
                      : Object.values(input);
            const inputs =
                typeof input === 'object' && !Array.isArray(input)
                    ? { ...input }
                    : Object.fromEntries(
                          originalEntries.map((entry, index) => [
                              `tia_app_${index}`,
                              entry,
                          ]),
                      );
            let index = 0;
            for (const page of pages.keys())
                inputs[`__tia_performance_page_${index++}`] = page;
            config.build = {
                ...build,
                rollupOptions: undefined,
                write: false,
                emptyOutDir: false,
                copyPublicDir: false,
                outDir: join(temporary, 'output'),
                watch: null,
                minify: false,
                cssMinify: false,
                sourcemap: false,
                manifest: false,
                ssrManifest: false,
                reportCompressedSize: false,
                rolldownOptions: {
                    ...options,
                    input: inputs,
                    treeshake: false,
                    onwarn(warning, handler) {
                        if (
                            ['UNRESOLVED_IMPORT', 'UNRESOLVED_ENTRY'].includes(
                                warning.code,
                            )
                        ) {
                            throw new Error(warning.message);
                        }
                        if (options.onwarn) options.onwarn(warning, handler);
                        else handler(warning);
                    },
                },
            };
        },
        async generateBundle() {
            if (result !== null) return;
            const graph = new Map();
            for (const id of this.getModuleIds()) {
                const info = this.getModuleInfo(id);
                graph.set(
                    id,
                    new Set([
                        ...info.importedIds,
                        ...info.dynamicallyImportedIds,
                    ]),
                );
                const file = physicalFile(id, root);
                if (
                    info.code &&
                    ((file && scriptExtension.test(file)) || id.includes('\0'))
                ) {
                    rejectUnknownDynamicImports(ts, info.code, id);
                }
            }
            for (const page of pages.keys()) {
                if (!graph.has(page))
                    throw new Error(
                        `Vue page is absent from the Vite graph: ${page}`,
                    );
            }
            await supplementSourceImports(this, graph, ts, compiler, root);
            const globalEntries = [];
            for (const entry of originalEntries) {
                const candidate = existsSync(resolve(root, entry))
                    ? resolve(root, entry)
                    : entry;
                const resolved = await this.resolve(candidate, undefined, {
                    isEntry: true,
                });
                if (!resolved || !graph.has(resolved.id))
                    throw new Error(
                        `Cannot inspect Vite application entry: ${entry}`,
                    );
                globalEntries.push(resolved.id);
            }
            // CSS preprocessors inline imports/assets without exposing module edges.
            // Limit the conservative supplement to frontend assets, never backend files.
            globalEntries.push(...frontendAssets(root));
            result = componentMap(graph, pages, globalEntries, root);
            await associateFrontendTests(this, result, ts, compiler, root);
        },
    };
    try {
        await vite.build({
            root,
            configLoader: 'runner',
            cacheDir: join(temporary, 'cache'),
            logLevel: 'silent',
            plugins: [collector],
        });
        if (result === null || !Object.keys(result).length)
            throw new Error('Vite produced no dependency graph.');
        return Object.fromEntries(
            Object.entries(result).sort(([left], [right]) =>
                left.localeCompare(right),
            ),
        );
    } finally {
        if (previousMode === undefined) delete process.env.TIA_PERFORMANCE_GRAPH;
        else process.env.TIA_PERFORMANCE_GRAPH = previousMode;
        await rm(temporary, { recursive: true, force: true });
    }
}

if (
    process.argv[1] &&
    import.meta.url === pathToFileURL(resolve(process.argv[1])).href
) {
    const write = process.stdout.write.bind(process.stdout);
    // Plugin diagnostics must never corrupt the machine-readable protocol.
    process.stdout.write = process.stderr.write.bind(process.stderr);
    try {
        if (process.argv.length !== 3)
            throw new Error('Usage: node tia-vite-deps.mjs PROJECT_ROOT');
        const dependencies = await collectViteDependencies(process.argv[2]);
        process.stdout.write = write;
        process.stdout.write(`${JSON.stringify(dependencies)}\n`);
    } catch (error) {
        process.stdout.write = write;
        process.stderr.write(
            `TIA Vite dependency resolution failed: ${error.message}\n`,
        );
        process.exitCode = 1;
    }
}
