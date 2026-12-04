// Illustrative consumer config; merge into your existing config.
import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import { defineConfig, lazyPlugins } from 'vite-plus';

const buildingTiaGraph = process.env.TIA_PERFORMANCE_GRAPH === '1';

export default defineConfig({
    plugins: lazyPlugins(() => [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.ts'],
            refresh: !buildingTiaGraph,
            detectTls: buildingTiaGraph ? false : undefined,
        }),
        inertia(),
        vue({
            template: {
                transformAssetUrls: { base: null, includeAbsolute: false },
            },
        }),
        !buildingTiaGraph && wayfinder({ formVariants: true }),
    ]),
});
