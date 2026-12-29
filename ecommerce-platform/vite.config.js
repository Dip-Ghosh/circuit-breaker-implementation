import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/ecommerce.js'],
            refresh: true,
            fonts: [
                bunny('Instrument Sans', {
                    weights: [400, 500, 600],
                }),
            ],
        }),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        tailwindcss(),
    ],
    build: {
        // Hidden source maps: uploaded to Sentry, never referenced by the bundle.
        sourcemap: 'hidden',
        rollupOptions: {
            output: {
                manualChunks: (id) => {
                    if (id.includes('node_modules/@sentry')) return 'sentry';
                    if (id.includes('node_modules/vue') || id.includes('node_modules/pinia') || id.includes('node_modules/vue-router')) return 'vue';
                },
            },
        },
    },
    test: {
        environment: 'jsdom',
        include: ['resources/js/**/*.test.js'],
        restoreMocks: true,
    },
    server: {
        // In Docker the server listens on 0.0.0.0; the browser must still use localhost.
        hmr: { host: 'localhost' },
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
