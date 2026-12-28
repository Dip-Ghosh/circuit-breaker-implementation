import { createRouter, createWebHistory } from 'vue-router';
import StoreLayout from './layouts/StoreLayout.vue';
import AdminLayout from './layouts/AdminLayout.vue';
import StorefrontView from './views/StorefrontView.vue';
import CartView from './views/CartView.vue';
import LoginView from './views/LoginView.vue';
import AdminAnalyticsView from './views/AdminAnalyticsView.vue';
import { useAuthStore } from './stores/auth';

const routes = [
    {
        path: '/store',
        component: StoreLayout,
        children: [
            { path: '', name: 'store.home', component: StorefrontView },
            { path: 'cart', name: 'store.cart', component: CartView },
            { path: 'login', name: 'store.login', component: LoginView },
        ],
    },
    {
        path: '/admin',
        component: AdminLayout,
        meta: {
            requiresAuth: true,
            roles: [
                'Super Admin',
                'Catalog Manager',
                'Order/Warehouse Manager',
                'Finance/Analytics Viewer',
                'Support Agent',
            ],
        },
        children: [
            { path: '', name: 'admin.dashboard', component: AdminAnalyticsView },
        ],
    },
];

const router = createRouter({
    history: createWebHistory(),
    routes,
});

router.beforeEach(async (to) => {
    const auth = useAuthStore();
    await auth.bootstrap();

    if (to.meta.requiresAuth && !auth.isAuthenticated) {
        return { name: 'store.login' };
    }

    if (to.meta.roles && !auth.hasAnyRole(to.meta.roles)) {
        return { name: 'store.home' };
    }

    return true;
});

export default router;
