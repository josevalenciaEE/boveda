import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/shell.js',
                'resources/js/pages/login.js',
                'resources/js/pages/activar.js',
                'resources/js/pages/recuperar.js',
                'resources/js/pages/boveda.js',
                'resources/js/pages/admin.js',
                'resources/js/pages/perfil.js',
                'resources/js/pages/listas.js',
                'resources/js/pages/calendario.js',
                'resources/js/pages/mercado.js',
                'resources/js/pages/ventas.js',
                'resources/js/pages/chatbot.js',
                'resources/js/pages/formulario.js',
            ],
            refresh: true,
        }),
    ],
    build: {
        // sin código en línea ni eval: compatible con la CSP estricta
        modulePreload: { polyfill: false },
    },
});
