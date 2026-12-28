import { createApp } from 'vue';
import { createPinia } from 'pinia';
import * as Sentry from '@sentry/vue';
import App from './ecommerce/App.vue';
import router from './ecommerce/router';
import { bindAuthStoreGetter } from './ecommerce/api';
import { useAuthStore } from './ecommerce/stores/auth';
import { useCartStore } from './ecommerce/stores/cart';

const app = createApp(App);
const pinia = createPinia();

const sentryDsn = import.meta.env.VITE_SENTRY_DSN;
if (sentryDsn) {
    Sentry.init({
        app,
        dsn: sentryDsn,
        integrations: [Sentry.browserTracingIntegration({ router })],
        tracesSampleRate: 0.2,
    });
}

app.use(pinia);
app.use(router);

bindAuthStoreGetter(() => useAuthStore(pinia));

const cartStore = useCartStore(pinia);
cartStore.fetchCart().catch(() => {});

app.mount('#ecommerce-app');
