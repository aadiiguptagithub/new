import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css', 'resources/css/workspace-panel.css', 'resources/css/platform-reference.css',
                'resources/css/quotation-print.css',
                'resources/js/app.js', 'resources/css/website.css', 'resources/js/website.js',
                'resources/css/widget.css', 'resources/js/widget.js',
            ],
            refresh: true,
        }),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
