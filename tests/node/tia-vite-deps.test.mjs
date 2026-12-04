import assert from 'node:assert/strict';
import { execFile } from 'node:child_process';
import { existsSync, realpathSync } from 'node:fs';
import {
    mkdir,
    mkdtemp,
    readFile,
    rm,
    symlink,
    writeFile,
} from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import { collectViteDependencies } from '../../src/tia-vite-deps.mjs';

const repository = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const execute = promisify(execFile);

async function write(root, path, content) {
    await mkdir(dirname(join(root, path)), { recursive: true });
    await writeFile(join(root, path), content);
}

async function fixture(t) {
    const root = await mkdtemp(join(tmpdir(), 'tia-performance fixture '));
    t.after(() => rm(root, { recursive: true, force: true }));
    await symlink(
        realpathSync(join(repository, 'node_modules')),
        join(root, 'node_modules'),
        process.platform === 'win32' ? 'junction' : 'dir',
    );
    const files = {
        'package.json': '{"type":"module"}',
        'resources/js/backend.php': '<?php return true;',
        'resources/views/app.blade.php': '<div>Backend template</div>',
        'tsconfig.json': JSON.stringify({
            compilerOptions: {
                baseUrl: '.',
                paths: { '@/*': ['resources/js/*'] },
            },
        }),
        'public/hot': 'http://existing-dev-server.test:5173\n',
        'resources/js/generated-existing.ts': 'existing generated routes',
        'resources/js/app.ts': `import global from '@/lib/global';
            const pages = import.meta.glob('./pages/**/*.vue');
            console.log(global, pages);`,
        'resources/js/lib/global.ts': "export { default } from './globalLeaf';",
        'resources/js/lib/globalLeaf.ts': "export default 'global';",
        'resources/js/pages/alpha/Show.vue': `<script setup lang="ts">
            import Shared from '@/components/Shared.vue';
            import { alpha } from '@/lib/alpha';
            import type { PageProps } from '@/lib/mixed';
            import alias from '~shared';
            import virtual from 'virtual:extra';
            import logo from '@/assets/logo.svg?url';
            import raw from '@/assets/logo.svg?raw';
            import backendText from '@/backend.php?raw';
            defineProps<PageProps>();
            const dynamic = () => import('@/lib/dynamic');
            const features = import.meta.glob('../../features/**/*.ts', { eager: true });
            </script>
            <template><Shared />{{ alpha }}{{ alias }}{{ virtual }}{{ logo }}{{ raw }}{{ backendText }}{{ features }}{{ dynamic }}</template>
            <style src="../../styles/alpha.css"></style>`,
        'resources/js/pages/Beta.vue': `<script setup lang="ts">
            import Shared from '@/components/Shared.vue';
            import { mixedValue } from '@/lib/mixed';
            import { beta } from '@/lib/beta';
            </script><template><Shared />{{ mixedValue }}{{ beta }}</template>`,
        'resources/js/pages/helper.test.ts':
            'This is deliberately not a Vue page and must never become an entry.',
        'resources/js/components/Shared.vue': `<script setup lang="ts">
            import { shared } from '@/lib/shared';
            </script><template>{{ shared }}</template>`,
        'resources/js/lib/shared.ts':
            "import { a } from './cycleA'; export const shared = a;",
        'resources/js/lib/cycleA.ts':
            "import { b } from './cycleB'; export const a = () => b();",
        'resources/js/lib/cycleB.ts':
            "import { a } from './cycleA'; export const b = () => a ? 'cycle' : '';",
        'resources/js/lib/alpha.ts':
            'export const alpha = <T>(value: T) => value;',
        'resources/js/lib/alpha.test.ts':
            "import { expect, it } from 'vitest'; import { alpha } from './alpha'; it('alpha', () => expect(alpha(1)).toBe(1));",
        'resources/js/lib/beta.ts': "export const beta = 'beta';",
        'tests/frontend/beta.test.ts':
            "import { beta } from '../../resources/js/lib/beta'; console.log(beta);",
        'resources/js/lib/dynamic.ts':
            "export { shared as default } from './shared';",
        'resources/js/lib/mixed.ts':
            "import type { Base } from '@/types/base'; export interface PageProps extends Base { label?: string } export const mixedValue = 'runtime';",
        'resources/js/types/base.ts': 'export interface Base { id?: number }',
        'resources/js/lib/virtualDependency.ts': "export default 'virtual';",
        'resources/js/features/one.ts': 'export const one = 1;',
        'resources/js/styles/alpha.css': '.alpha { color: red; }',
        'resources/js/assets/logo.svg':
            '<svg xmlns="http://www.w3.org/2000/svg"/>',
        'resources/shared/alias.ts': "export default 'configured alias';",
    };
    for (const [path, content] of Object.entries(files))
        await write(root, path, content);
    await write(
        root,
        'vite.config.mjs',
        `import vue from '@vitejs/plugin-vue';
        import { writeFileSync } from 'node:fs';
        const root = ${JSON.stringify(root)};
        export default {
            resolve: { alias: { '@': root + '/resources/js', '~shared': root + '/resources/shared/alias.ts' } },
            build: { rolldownOptions: { input: ['resources/js/app.ts'] } },
            plugins: [vue(), {
                name: 'fixture-real-config-plugin',
                resolveId(id) { if (id === 'virtual:extra') return '\\0virtual:extra'; },
                load(id) { if (id === '\\0virtual:extra') return "export { default } from '@/lib/virtualDependency'"; },
                buildStart() {
                    console.info('fixture plugin diagnostic');
                    if (process.env.TIA_PERFORMANCE_GRAPH !== '1') writeFileSync(root + '/generated-by-plugin', 'unexpected');
                },
                configureServer() { writeFileSync(root + '/server-started', 'unexpected'); },
                writeBundle() { writeFileSync(root + '/bundle-written', 'unexpected'); },
            }],
        };`,
    );
    return root;
}

await test('collects actual Vue transforms, aliases, types, dynamic/glob imports, virtual modules, assets and cycles', async (t) => {
    const root = await fixture(t);
    const dependencies = await collectViteDependencies(root);
    const both = ['Beta', 'alpha/Show'];
    for (const path of [
        'resources/js/components/Shared.vue',
        'resources/js/lib/shared.ts',
        'resources/js/lib/cycleA.ts',
        'resources/js/lib/cycleB.ts',
        'resources/js/lib/mixed.ts',
        'resources/js/types/base.ts',
    ]) {
        assert.deepEqual(dependencies[path], both, path);
    }
    for (const path of [
        'resources/js/pages/alpha/Show.vue',
        'resources/js/lib/alpha.ts',
        'resources/js/lib/dynamic.ts',
        'resources/js/features/one.ts',
        'resources/js/lib/virtualDependency.ts',
        'resources/shared/alias.ts',
    ]) {
        assert.deepEqual(dependencies[path], ['alpha/Show'], path);
    }
    assert.deepEqual(dependencies['resources/js/assets/logo.svg'], both);
    assert.deepEqual(dependencies['resources/js/styles/alpha.css'], both);
    assert.deepEqual(dependencies['resources/js/pages/Beta.vue'], ['Beta']);
    assert.deepEqual(dependencies['resources/js/lib/beta.ts'], ['Beta']);
    assert.deepEqual(dependencies['resources/js/lib/alpha.test.ts'], [
        'alpha/Show',
    ]);
    assert.deepEqual(dependencies['tests/frontend/beta.test.ts'], ['Beta']);
    assert.equal(dependencies['resources/js/pages/helper.test.ts'], undefined);
    assert.equal(dependencies['resources/js/backend.php'], undefined);
    assert.equal(dependencies['resources/views/app.blade.php'], undefined);
    assert.ok(
        Object.keys(dependencies).every(
            (path) => !path.includes('?') && !path.includes('\\'),
        ),
    );
});

await test('maps global runtime dependencies to every page without crossing the page glob boundary', async (t) => {
    const root = await fixture(t);
    const dependencies = await collectViteDependencies(root);
    for (const path of [
        'resources/js/app.ts',
        'resources/js/lib/global.ts',
        'resources/js/lib/globalLeaf.ts',
    ]) {
        assert.deepEqual(dependencies[path], ['Beta', 'alpha/Show']);
    }
    assert.deepEqual(dependencies['resources/js/lib/alpha.ts'], ['alpha/Show']);
    assert.deepEqual(dependencies['resources/js/lib/beta.ts'], ['Beta']);
});

await test('rebuilds glob membership after a new matching source file appears', async (t) => {
    const root = await fixture(t);
    const before = await collectViteDependencies(root);
    await write(
        root,
        'resources/js/features/nested/new.ts',
        'export const added = true;',
    );
    const after = await collectViteDependencies(root);
    assert.equal(before['resources/js/features/nested/new.ts'], undefined);
    assert.deepEqual(after['resources/js/features/nested/new.ts'], [
        'alpha/Show',
    ]);
});

await test('keeps plugin diagnostics off JSON stdout and leaves existing dev/build artifacts untouched', async (t) => {
    const root = await fixture(t);
    const { stdout, stderr } = await execute(
        process.execPath,
        [join(repository, 'src/tia-vite-deps.mjs'), root],
        { cwd: root },
    );
    assert.deepEqual(JSON.parse(stdout)['resources/js/lib/alpha.ts'], [
        'alpha/Show',
    ]);
    assert.match(stderr, /fixture plugin diagnostic/);
    assert.equal(
        await readFile(join(root, 'public/hot'), 'utf8'),
        'http://existing-dev-server.test:5173\n',
    );
    assert.equal(
        await readFile(
            join(root, 'resources/js/generated-existing.ts'),
            'utf8',
        ),
        'existing generated routes',
    );
    for (const path of [
        'dist',
        'public/build',
        'generated-by-plugin',
        'server-started',
        'bundle-written',
    ]) {
        assert.equal(existsSync(join(root, path)), false, path);
    }
});

await test('refuses a nonliteral dynamic import which Vite cannot enumerate', async (t) => {
    const root = await fixture(t);
    await write(
        root,
        'resources/js/lib/alpha.ts',
        'export const alpha = (file: string) => import(/* @vite-ignore */ file);',
    );
    await assert.rejects(
        collectViteDependencies(root),
        /Cannot safely resolve a dynamic import/,
    );
});

await test('refuses an unresolved local import instead of returning a partial graph', async (t) => {
    const root = await fixture(t);
    await write(
        root,
        'resources/js/lib/alpha.ts',
        "export { missing as alpha } from '@/missing-local-module';",
    );
    await assert.rejects(collectViteDependencies(root), /missing-local-module/);
});

await test('refuses a malformed Vue source instead of returning a partial graph', async (t) => {
    const root = await fixture(t);
    await write(
        root,
        'resources/js/pages/Beta.vue',
        '<script setup lang="ts">const invalid = </script><template>Broken</template>',
    );
    await assert.rejects(
        collectViteDependencies(root),
        /Beta\.vue|Unexpected token|Expression expected/,
    );
});

await test('refuses missing Vite dependencies and emits no successful JSON', async (t) => {
    const root = await fixture(t);
    await rm(join(root, 'node_modules'));
    await assert.rejects(
        execute(
            process.execPath,
            [join(repository, 'src/tia-vite-deps.mjs'), root],
            { cwd: root },
        ),
        (error) => {
            assert.equal(error.code, 1);
            assert.equal(error.stdout, '');
            assert.match(error.stderr, /dependency resolution failed/);
            return true;
        },
    );
});

await test('accepts Vite-enumerated variable dynamic imports', async (t) => {
    const root = await fixture(t);
    await write(
        root,
        'resources/js/lib/alpha.ts',
        'export const alpha = (name: string) => import(`../features/${name}.ts`);',
    );
    const dependencies = await collectViteDependencies(root);
    assert.deepEqual(dependencies['resources/js/features/one.ts'], [
        'alpha/Show',
    ]);
});

await test('leaves an unresolvable frontend test unmapped for the safe full-run fallback', async (t) => {
    const root = await fixture(t);
    await write(
        root,
        'resources/js/lib/unknown.test.ts',
        "import { alpha } from './alpha'; import { missing } from './missing-test-helper';",
    );
    const dependencies = await collectViteDependencies(root);
    assert.equal(dependencies['resources/js/lib/unknown.test.ts'], undefined);
    assert.deepEqual(dependencies['resources/js/lib/alpha.test.ts'], [
        'alpha/Show',
    ]);
});

await test('includes CSS imports shared by an inlined stylesheet and a direct Vue style', async (t) => {
    const root = await fixture(t);
    await write(
        root,
        'resources/js/styles/alpha.css',
        "@import './leaf.css'; .alpha { color: red; }",
    );
    await write(root, 'resources/js/styles/leaf.css', '.leaf { color: blue; }');
    const beta = await readFile(
        join(root, 'resources/js/pages/Beta.vue'),
        'utf8',
    );
    await write(
        root,
        'resources/js/pages/Beta.vue',
        beta + '<style src="../styles/leaf.css"></style>',
    );
    const dependencies = await collectViteDependencies(root);
    assert.deepEqual(dependencies['resources/js/styles/leaf.css'], [
        'Beta',
        'alpha/Show',
    ]);
});
