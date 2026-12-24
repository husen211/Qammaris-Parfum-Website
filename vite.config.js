import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import mouseOnlyHover from './tools/frontend/hover-guard.mjs';

export default defineConfig({
    assetsInclude: ['**/*.glb'],
    plugins: [
        react(),
        laravel({
            input: [
                'resources/css/app.css',
                'resources/css/blog-editor.css',
                'resources/css/journal.css',
                'resources/css/about.css',
                'resources/css/virtual-tour.css',
                'resources/js/app.js',
                'resources/js/admin-pwa.js',
                'resources/js/public-pwa.js',
                'resources/js/ga4.js',
                'resources/js/journal.js',
                'resources/js/about.js',
                'resources/js/virtual-tour.js',
                'resources/js/checkout-shipping.js',
                'resources/js/checkout-steps.js',
                'resources/js/checkout-paperbag.js',
                'resources/js/checkout-member.js',
                'resources/js/order-pin.js',
                'resources/js/order-pin-card.js',
                'resources/js/blog-editor.js',
                'resources/js/reactbits/about-lanyard-loader.js',
                'resources/js/reactbits/card-nav.jsx'
            ],
            refresh: true,
        }),
        tailwindcss(),
        mouseOnlyHover(),
    ],
});
