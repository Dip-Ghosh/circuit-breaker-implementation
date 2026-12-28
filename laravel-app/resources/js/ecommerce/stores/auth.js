import { defineStore } from 'pinia';
import * as Sentry from '@sentry/vue';
import api from '../api';

export const useAuthStore = defineStore('auth', {
    state: () => ({
        accessToken: localStorage.getItem('ecom_access_token') || null,
        user: null,
        initialized: false,
    }),

    getters: {
        isAuthenticated: (state) => Boolean(state.accessToken && state.user),
        roles: (state) => state.user?.roles || [],
        hasAnyRole: (state) => (allowed) => {
            const userRoles = state.user?.roles || [];
            return allowed.some((r) => userRoles.includes(r));
        },
        canAccessAdmin() {
            return this.hasAnyRole([
                'Super Admin',
                'Catalog Manager',
                'Order/Warehouse Manager',
                'Finance/Analytics Viewer',
                'Support Agent',
            ]);
        },
    },

    actions: {
        setSession(accessToken, user) {
            this.accessToken = accessToken;
            this.user = user;
            if (accessToken) {
                localStorage.setItem('ecom_access_token', accessToken);
            }
            if (user) {
                Sentry.setUser({ id: String(user.id), email: user.email });
                Sentry.setTag('user_roles', (user.roles || []).join(','));
            }
        },

        clearSession() {
            this.accessToken = null;
            this.user = null;
            localStorage.removeItem('ecom_access_token');
            Sentry.setUser(null);
        },

        async bootstrap() {
            if (this.initialized) return;
            this.initialized = true;
            if (!this.accessToken) return;
            try {
                const { data } = await api.get('/auth/me');
                this.user = data.user;
                Sentry.setUser({ id: String(data.user.id), email: data.user.email });
            } catch {
                this.clearSession();
            }
        },

        async login(email, password) {
            const { data } = await api.post('/auth/login', { email, password });
            this.setSession(data.access_token, data.user);
            return data;
        },

        async register(payload) {
            const { data } = await api.post('/auth/register', payload);
            this.setSession(data.access_token, data.user);
            return data;
        },

        async refreshSession() {
            const { data } = await api.post('/auth/refresh');
            this.setSession(data.access_token, data.user);
            return data.access_token;
        },

        async logout() {
            try {
                await api.post('/auth/logout');
            } finally {
                this.clearSession();
            }
        },

        async logoutAll() {
            try {
                await api.post('/auth/logout-all');
            } finally {
                this.clearSession();
            }
        },
    },
});
