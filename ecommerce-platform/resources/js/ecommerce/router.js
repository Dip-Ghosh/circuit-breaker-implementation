import { createRouter, createWebHistory } from 'vue-router';
import StoreLayout from './layouts/StoreLayout.vue';
import AdminLayout from './layouts/AdminLayout.vue';
import HomeView from './views/store/HomeView.vue';
import { useAuthStore } from './stores/auth';

const ADMIN_ROLES = ['Super Admin', 'Catalog Manager', 'Order/Warehouse Manager', 'Finance/Analytics Viewer', 'Support Agent'];

const routes = [
    {
        path: '/store',
        component: StoreLayout,
        children: [
            { path: '', name: 'store.home', component: HomeView, meta: { title: 'Groceries delivered' } },
            { path: 'c/:slug', name: 'store.category', component: () => import('./views/store/ProductListView.vue') },
            { path: 'search', name: 'store.search', component: () => import('./views/store/ProductListView.vue'), meta: { title: 'Search' } },
            { path: 'deals', name: 'store.deals', component: () => import('./views/store/ProductListView.vue'), meta: { title: 'Flash deals' } },
            { path: 'p/:slug', name: 'store.product', component: () => import('./views/store/ProductView.vue') },
            { path: 'cart', name: 'store.cart', component: () => import('./views/store/CartView.vue'), meta: { title: 'Your cart' } },
            { path: 'checkout', name: 'store.checkout', component: () => import('./views/store/CheckoutView.vue'), meta: { requiresAuth: true, title: 'Checkout' } },
            { path: 'orders', name: 'store.orders', component: () => import('./views/store/OrdersView.vue'), meta: { requiresAuth: true, title: 'Your orders' } },
            { path: 'pay/:reference', name: 'store.pay', component: () => import('./views/store/PaymentView.vue'), meta: { requiresAuth: true, title: 'Payment' } },
            { path: 'orders/:orderNumber', name: 'store.order', component: () => import('./views/store/OrderView.vue'), meta: { requiresAuth: true, title: 'Order' } },
            { path: 'login', name: 'store.login', component: () => import('./views/store/LoginView.vue'), meta: { guestOnly: true, title: 'Sign in' } },
            { path: 'register', name: 'store.register', component: () => import('./views/store/RegisterView.vue'), meta: { guestOnly: true, title: 'Create account' } },
            { path: ':pathMatch(.*)*', name: 'store.not-found', component: () => import('./views/store/NotFoundView.vue'), meta: { title: 'Not found' } },
        ],
    },
    {
        path: '/admin',
        component: AdminLayout,
        meta: { requiresAuth: true, roles: ADMIN_ROLES },
        children: [
            { path: '', name: 'admin.dashboard', component: () => import('./views/AdminAnalyticsView.vue') },
        ],
    },
];

const router = createRouter({
    history: createWebHistory(),
    routes,
    scrollBehavior: (to, from, saved) => saved ?? (to.path !== from.path ? { top: 0 } : undefined),
});

router.beforeEach(async (to) => {
    const auth = useAuthStore();
    await auth.bootstrap();

    if (to.meta.requiresAuth && !auth.isAuthenticated) {
        return { name: 'store.login', query: { redirect: to.fullPath } };
    }
    if (to.meta.guestOnly && auth.isAuthenticated) {
        return { name: 'store.home' };
    }
    if (to.meta.roles && !auth.hasAnyRole(to.meta.roles)) {
        return { name: 'store.home' };
    }
    return true;
});

router.afterEach((to) => {
    if (to.meta.title) document.title = `${to.meta.title} · haat.`;
});

export default router;
