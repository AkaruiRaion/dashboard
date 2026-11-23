import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import '../css/dashboard.css';

createInertiaApp({
    resolve: name => resolvePageComponent(`./Pages/Dashboard/${name}.vue`, import.meta.glob('./Pages/Dashboard/*.vue')),
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) }).use(plugin).mount(el);
    },
});
