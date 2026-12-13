import { createInertiaApp } from '@inertiajs/vue3';
import '../css/app.css';

createInertiaApp({
    resolve: (name) => import.meta.glob('./Pages/**/*.vue', { eager: true })[`./Pages/${name}.vue`],
});
